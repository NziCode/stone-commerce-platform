<?php

declare(strict_types=1);

namespace App\Modules\Parties\Http;

use App\Models\User;
use App\Modules\Core\Infrastructure\AuditTrail;
use App\Modules\Core\Infrastructure\PostingTransaction;
use App\Modules\Parties\Infrastructure\Party;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final readonly class PartyController
{
    private const ROLES = ['customer', 'supplier', 'driver', 'owner'];

    private const FIELDS = [
        'partyCode' => 'party_code', 'nameFa' => 'name_fa', 'nameEn' => 'name_en',
        'phone' => 'phone', 'address' => 'address', 'notes' => 'notes',
        'ownerId' => 'owner_id', 'siteCustomerId' => 'site_customer_id', 'active' => 'is_active',
    ];

    public function __construct(private PostingTransaction $transaction, private AuditTrail $audit) {}

    public function index(Request $request): JsonResponse
    {
        $this->actor($request, 'view');
        $filters = $request->validate(['q' => 'nullable|string|max:191', 'role' => [Rule::in(self::ROLES)], 'active' => 'boolean', 'limit' => 'integer|min:1|max:100', 'cursor' => 'string|max:512']);
        $query = Party::query()->orderBy('id');
        if (isset($filters['q'])) {
            $like = '%'.strtr((string) $filters['q'], ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(function (Builder $conditions) use ($like): void {
                $conditions->whereRaw("name_fa LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("name_en LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("party_code LIKE ? ESCAPE '!'", [$like]);
            });
        }
        if (isset($filters['role'])) {
            $query->whereIn('id', DB::table('ac_party_roles')->select('party_id')->where('role_code', $filters['role']));
        }
        if (isset($filters['active'])) {
            $query->where('is_active', (bool) $filters['active']);
        }

        $cursor = null;
        if (isset($filters['cursor'])) {
            $decoded = base64_decode(strtr((string) $filters['cursor'], '-_', '+/'), true);
            $payload = $decoded === false ? null : json_decode($decoded, true);
            $id = is_array($payload) ? ($payload['id'] ?? null) : null;
            abort_unless(is_array($payload) && count($payload) === 2
                && (is_int($id) || is_string($id)) && ctype_digit((string) $id)
                && is_bool($payload['_pointsToNextItems'] ?? null), 422);
            $cursor = new Cursor(['id' => $id], $payload['_pointsToNextItems']);
        }
        $page = $query->cursorPaginate((int) ($filters['limit'] ?? 25), ['*'], 'cursor', $cursor);

        return response()->json(['items' => $page->getCollection()->map(fn (Party $party): array => $party->payload())->all()] + ($page->nextCursor() ? ['nextCursor' => $page->nextCursor()->encode()] : []));
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $this->actor($request, 'view');

        return $this->result(Party::query()->findOrFail($id));
    }

    public function store(Request $request): JsonResponse
    {
        $actor = $this->actor($request, 'create');
        $input = $this->input($request, true);

        return $this->transaction->run(function () use ($input, $actor): JsonResponse {
            $party = Party::query()->create($this->attributes($input) + ['version' => 1, 'is_active' => true]);
            $this->syncRoles($party, $input['roles']);
            $this->audit->record($actor, 'party', (int) $party->getKey(), 'created', null, $party->payload());

            return $this->result($party, 201);
        });
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $actor = $this->actor($request, 'edit');
        $input = $this->input($request, false);

        return $this->transaction->run(function () use ($request, $id, $actor, $input): JsonResponse {
            $party = $this->locked($request, $id);
            $before = $party->payload();
            $party->fill($this->attributes($input));
            $party->setAttribute('version', (int) $party->getAttribute('version') + 1);
            $party->save();
            if (isset($input['roles'])) {
                $this->syncRoles($party, $input['roles']);
            }
            $this->audit->record($actor, 'party', (int) $party->getKey(), 'updated', $before, $party->payload());

            return $this->result($party);
        });
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $actor = $this->actor($request, 'delete');

        return $this->transaction->run(function () use ($request, $id, $actor): JsonResponse {
            $party = $this->locked($request, $id);
            $before = $party->payload();
            $party->delete();
            $this->audit->record($actor, 'party', (int) $party->getKey(), 'deleted', $before, null);

            return response()->json(['message' => 'طرف‌حساب بایگانی شد.']);
        });
    }

    private function actor(Request $request, string $action): int
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->permits('parties.'.$action), 403);

        return (int) $user->getKey();
    }

    private function locked(Request $request, string $id): Party
    {
        abort_unless($request->hasHeader('If-Match'), 428);
        $party = Party::query()->lockForUpdate()->findOrFail($id);
        abort_unless($request->header('If-Match') === $party->etag(), 412);

        return $party;
    }

    /** @return array<string, mixed> */
    private function input(Request $request, bool $create): array
    {
        $presence = $create ? 'required' : 'sometimes|required';
        $input = $request->validate([
            'partyCode' => $presence.'|string|max:40', 'nameFa' => $presence.'|string|max:191',
            'nameEn' => 'nullable|string|max:191', 'phone' => 'nullable|string|max:40',
            'address' => 'nullable|string|max:2000', 'notes' => 'nullable|string|max:2000',
            'roles' => $presence.'|array|min:1|max:4', 'roles.*' => ['distinct', Rule::in(self::ROLES)],
            'active' => 'boolean', 'ownerId' => 'nullable|string|regex:/^[1-9][0-9]{0,17}$/D',
            'siteCustomerId' => 'nullable|string|regex:/^[1-9][0-9]{0,17}$/D',
        ]);
        abort_if($input === [] || array_diff(array_keys($request->all()), [...array_keys(self::FIELDS), 'roles']) !== [], 422);

        return $input;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function attributes(array $input): array
    {
        $attributes = [];
        foreach (array_intersect_key(self::FIELDS, $input) as $field => $column) {
            $attributes[$column] = $input[$field];
        }

        return $attributes;
    }

    /** @param list<string> $roles */
    private function syncRoles(Party $party, array $roles): void
    {
        DB::table('ac_party_roles')->where('party_id', $party->getKey())->delete();
        DB::table('ac_party_roles')->insert(array_map(fn (string $role): array => ['party_id' => $party->getKey(), 'role_code' => $role], $roles));
    }

    private function result(Party $party, int $status = 200): JsonResponse
    {
        return response()->json($party->payload(), $status, ['ETag' => $party->etag()]);
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Cheques;

use App\Modules\Core\Domain\JalaliDate;
use App\Modules\Ledger\LedgerController;
use App\Modules\Ledger\Workbook;
use App\Modules\Lookup\SearchController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class ChequeController
{
    private const DIGITS = 'required|string|regex:/\A[0-9]{1,50}\z/';

    private const STATUSES = 'registered,deposited,collected,bounced,returned,cancelled,endorsed';

    public function __construct(private ChequeService $service) {}

    public function books(Request $request)
    {
        $this->allow($request, 'cheques.write');

        return ['rows' => DB::table('ac_chequebooks')->orderBy('id')->get()];
    }

    public function book(Request $request)
    {
        $actor = $this->allow($request, 'cheques.write');
        $data = $request->validate(['cash_account_id' => 'required|integer|exists:ac_cash_accounts,id',
            'label' => 'required|string|max:100', 'first_number' => self::DIGITS, 'last_number' => self::DIGITS]);

        return response()->json(['id' => $this->service->book($actor, $data)], 201);
    }

    public function register(Request $request)
    {
        $actor = $this->allow($request, 'cheques.write');
        $data = $request->validate([
            'direction' => 'required|in:received,issued', 'party_id' => 'required|integer|exists:ac_parties,id',
            'chequebook_id' => 'required_if:direction,issued|prohibited_if:direction,received|integer|exists:ac_chequebooks,id',
            'cheque_number' => self::DIGITS, 'sayad_id' => 'nullable|string|max:32', 'issuer_confirmed' => 'nullable|boolean',
            'bank_name' => 'required|string|max:100', 'branch_name' => 'nullable|string|max:100',
            'issued_on' => 'required|string', 'due_on' => 'required|string', 'date' => 'required|string',
            'notes' => 'nullable|string|max:500', 'currency_code' => 'required|in:IRR,USD,EUR', 'amount_minor' => 'required|integer|min:1',
            'party_account_id' => 'required|integer|exists:ac_accounts,id',
            'clearing_account_id' => 'required|integer|different:party_account_id|exists:ac_accounts,id',
            'deposit_account_id' => 'required_if:direction,received|prohibited_if:direction,issued|integer|different:party_account_id,clearing_account_id|exists:ac_accounts,id',
            'rates' => 'sometimes|array:USD,EUR', 'rates.*' => 'required|string',
        ]);
        foreach (['issued_on', 'due_on', 'date'] as $name) {
            $data[$name] = LedgerController::date($data[$name]);
        }

        return response()->json($this->service->register($actor, $this->key($request), $data), 201);
    }

    public function change(Request $request, int $id)
    {
        $actor = $this->allow($request, 'cheques.write');
        $data = $request->validate([
            'status' => 'required|in:deposited,collected,bounced,returned,cancelled,endorsed', 'date' => 'required|string',
            'cash_account_id' => 'required_if:status,deposited|prohibited_unless:status,deposited,collected|integer|exists:ac_cash_accounts,id',
            'endorsee_party_id' => 'required_if:status,endorsed|prohibited_unless:status,endorsed|integer|exists:ac_parties,id',
            'endorsee_account_id' => 'required_if:status,endorsed|prohibited_unless:status,endorsed|integer|exists:ac_accounts,id',
        ]);
        $data['date'] = LedgerController::date($data['date']);

        return $this->service->change($actor, $this->key($request), $id, $data);
    }

    public function reverseSettlement(Request $request, int $id)
    {
        $actor = $this->allow($request, 'ledger.reverse');
        $data = $request->validate(['date' => 'required|string', 'bank_reference' => 'required|string|max:100']);

        return $this->service->reverseSettlement($actor, $this->key($request), $id,
            LedgerController::date($data['date']), $data['bank_reference']);
    }

    public function index(Request $request)
    {
        $this->allow($request, 'cheques.write');
        $data = $request->validate([
            'from' => 'nullable|string', 'to' => 'nullable|string', 'bank' => 'nullable|string|max:100',
            'party_id' => 'nullable|integer', 'status' => 'nullable|in:'.self::STATUSES,
            'direction' => 'nullable|in:received,issued', 'format' => 'nullable|in:excel',
        ]);
        $query = DB::table('ac_cheques');
        SearchController::filter($query, $request, 'cheques');
        $from = isset($data['from']) ? LedgerController::date($data['from']) : null;
        $to = isset($data['to']) ? LedgerController::date($data['to']) : null;
        abort_if($from && $to && $from > $to, 422);
        if ($from) {
            $query->where('due_on', '>=', $from);
        }
        if ($to) {
            $query->where('due_on', '<=', $to);
        }
        if (isset($data['bank'])) {
            $query->where('bank_name', $data['bank']);
        }
        if (isset($data['party_id'])) {
            $query->where('party_id', $data['party_id']);
        }
        if (isset($data['direction'])) {
            $query->where('direction', $data['direction']);
        }
        if (isset($data['status'])) {
            $query->where('status', $data['status']);
        } elseif (!$request->filled('q') && !$request->filled('id') && !$request->boolean('all')) {
            $query->whereIn('status', ['registered', 'deposited']);
        }
        if ($request->filled('id')) {
            $query->where('id', $request->integer('id'));
        }
        $today = now('Asia/Tehran')->toDateString();
        $rows = $query->orderBy('due_on')->orderBy('id')->get([
            'id', 'direction', 'cheque_number', 'party_id', 'bank_name', 'branch_name', 'issued_on', 'due_on', 'amount_minor', 'currency_code', 'status',
        ])->map(function ($cheque) use ($today): array {
            return array_replace((array) $cheque, [
                'amount_minor' => (string) $cheque->amount_minor,
                'issued_on' => JalaliDate::fromGregorian($cheque->issued_on),
                'due_on' => JalaliDate::fromGregorian($cheque->due_on),
                'overdue' => $cheque->due_on < $today && in_array($cheque->status, ['registered', 'deposited'], true),
            ]);
        })->all();
        if (($data['format'] ?? null) === 'excel') {
            return Workbook::download('cheques', $rows ? [array_keys($rows[0]), ...$rows] : []);
        }

        if ($request->filled('id') && $rows) {
            $row = $rows[0];
            $rows[0]['allowed'] = ChequeService::allowed($row['direction'], $row['status']);
            $fundId = match (true) {
                $row['direction'] === 'issued' => DB::table('ac_cheques')->where('id', $row['id'])->value('issuer_fund_id'),
                $row['status'] === 'deposited' => DB::table('ac_cheque_events')->where('cheque_id', $row['id'])
                    ->orderByDesc('event_no')->value('cash_account_id'),
                default => null,
            };
            $rows[0]['fixed_bank'] = $fundId ? DB::table('ac_cash_accounts')->find($fundId, ['id', 'name']) : null;
        }

        $names = DB::table('ac_parties')->whereIn('id', array_column($rows, 'party_id'))->pluck('name_fa', 'id');

        return ['rows' => array_map(fn ($row) => $row + ['party_name' => $names[$row['party_id']] ?? null], $rows)];
    }

    public function events(Request $request, int $id)
    {
        $this->allow($request, 'cheques.write');
        abort_unless(DB::table('ac_cheques')->where('id', $id)->exists(), 404);

        return ['rows' => DB::table('ac_cheque_events')->where('cheque_id', $id)->orderBy('event_no')->get()];
    }

    private function key(Request $request): string
    {
        $key = $request->header('Idempotency-Key', '');
        abort_unless(preg_match('/\A[a-zA-Z0-9_-]{8,64}\z/', $key), 422);

        return $key;
    }

    private function allow(Request $request, string $permission): int
    {
        abort_unless($request->user()->permits($permission), 403);

        return $request->user()->id;
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Parties\Infrastructure;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;

/** @property int $id @property int $version */
final class Party extends Model
{
    use SoftDeletes;

    protected $table = 'ac_parties';

    protected $fillable = ['party_code', 'name_fa', 'name_en', 'phone', 'address', 'notes', 'owner_id', 'site_customer_id', 'is_active', 'version'];

    /** @return array<string, mixed> */
    public function payload(): array
    {
        return array_filter([
            'id' => (string) $this->getKey(),
            'partyCode' => $this->getAttribute('party_code'),
            'nameFa' => $this->getAttribute('name_fa'),
            'nameEn' => $this->getAttribute('name_en'),
            'phone' => $this->getAttribute('phone'),
            'address' => $this->getAttribute('address'),
            'notes' => $this->getAttribute('notes'),
            'ownerId' => $this->reference('owner_id'),
            'siteCustomerId' => $this->reference('site_customer_id'),
            'active' => (bool) $this->getAttribute('is_active'),
            'roles' => DB::table('ac_party_roles')->where('party_id', $this->getKey())->orderBy('role_code')->pluck('role_code')->all(),
        ], static fn (mixed $value): bool => $value !== null);
    }

    public function etag(): string
    {
        return '"party-'.$this->getKey().'-'.$this->getAttribute('version').'"';
    }

    private function reference(string $column): ?string
    {
        $value = $this->getAttribute($column);

        return $value === null ? null : (string) $value;
    }
}

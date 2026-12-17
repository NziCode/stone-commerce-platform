<?php

declare(strict_types=1);

namespace App\Modules\Core\Infrastructure;

use Illuminate\Support\Facades\DB;
use LogicException;

final class AuditTrail
{
    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    public function record(int $actor, string $type, int $id, string $action, ?array $before, ?array $after): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Audit must share the write transaction.');
        }

        DB::table('ac_posting_audits')->insert([
            'actor_id' => $actor,
            'actor_kind' => 'user',
            'target_type' => $type,
            'target_id' => $id,
            'action' => $action,
            'changes' => json_encode(['old' => $before, 'new' => $after], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'occurred_at' => now('UTC'),
        ]);
    }
}

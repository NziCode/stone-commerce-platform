<?php

declare(strict_types=1);

namespace App\Modules\Sales;

use App\Modules\Ledger\Ledger;
use Illuminate\Support\Facades\DB;

final class SiteReceiptService
{
    public function __construct(private Ledger $ledger) {}

    /** Only callers that already verified the gateway result may invoke this internal command. */
    public function recordVerified(int $actor, string $reference, ?string $reservation, int $buyer, int $amountIrr, string $date): int
    {
        return $this->ledger->write(function () use ($actor, $reference, $reservation, $buyer, $amountIrr, $date) {
            abort_unless($amountIrr > 0 && preg_match('/\A[a-zA-Z0-9._:-]{1,100}\z/', $reference) && mb_strlen($reservation ?? '') <= 100, 422);
            abort_unless(DB::table('ac_party_roles')->where('party_id', $buyer)->where('role_code', 'customer')->exists(), 422);
            $previous = DB::table('ac_gateway_advances')->where('gateway_reference', $reference)->first();
            if ($previous) {
                abort_unless($previous->buyer_id == $buyer && $previous->amount_irr == $amountIrr
                    && $previous->reservation_reference === $reservation && $previous->effective_on === $date, 409);

                return (int) $previous->id;
            }
            $settlement = (int) config('sales.gateway_settlement_account_id');
            $advance = (int) config('sales.customer_advance_account_id');
            abort_unless(DB::table('ac_accounts')->where('id', $settlement)->where('type', 'asset')->exists()
                && DB::table('ac_accounts')->where('id', $advance)->where('type', 'liability')->exists(), 422);
            $id = DB::table('ac_gateway_advances')->insertGetId([
                'gateway_reference' => $reference, 'reservation_reference' => $reservation, 'buyer_id' => $buyer,
                'amount_irr' => $amountIrr, 'effective_on' => $date,
            ]);
            $journal = $this->ledger->post($actor, $date, [
                Ledger::line($settlement, 'IRR', $amountIrr, true),
                Ledger::line($advance, 'IRR', $amountIrr, false, $buyer),
            ], [], 'site_advance', $id);
            DB::table('ac_gateway_advances')->where('id', $id)->update(['journal_id' => $journal]);

            return $id;
        });
    }
}

<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Cheques\ChequeService;
use App\Modules\Core\Domain\JalaliDate;
use App\Modules\Ledger\Ledger;
use App\Modules\Purchases\PurchaseService;
use App\Modules\Sales\SaleService;
use Illuminate\Support\Facades\DB;

function seedTrialPresentation(): void
{
    $ledger = app(Ledger::class);
    $ledger->write(function () use ($ledger): void {
        if (DB::table('ac_journals')->where('memo', 'افتتاحیهٔ نمایش B14')->exists()) {
            seedTrialCashFlow($ledger);
            return;
        }
        if (DB::table('ac_journals')->exists() || DB::table('ac_purchase_invoices')->exists()
            || DB::table('ac_sales_invoices')->exists()) {
            throw new RuntimeException('Use a clean trial database for the optional presentation fixture.');
        }
        $actor = (int) User::where('email', 'accountant@trial.example.test')->value('id');
        $date = JalaliDate::toGregorian('1405-09-20');
        $ledger->post($actor, $date, [
            Ledger::line(9, 'IRR', 845000000, true), Ledger::line(10, 'IRR', 35000000, true),
            Ledger::line(18, 'IRR', 880000000, false),
        ], [], 'opening', memo: 'افتتاحیهٔ نمایش B14');
        $purchases = app(PurchaseService::class);
        $purchase = $purchases->draft($actor, [
            'supplier_id'=>1, 'invoice_date'=>$date, 'currency_code'=>'IRR', 'rial_rate'=>'1',
            'inventory_account_id'=>1, 'payable_account_id'=>2, 'freight_account_id'=>3,
            'lines'=>array_map(fn ($name,$index) => [
                'name_fa'=>$name,'name_en'=>null,'stone_code'=>'demo-'.($index+1),
                'purchase_weight_grams'=>1800000+$index*200000,'price_per_ton_minor'=>42000000+$index*3000000,'freight_irr'=>0,
            ], ['تراورتن کرم آزمایشی','تراورتن موج‌دار آزمایشی','تراورتن روشن آزمایشی','تراورتن عسلی آزمایشی'], range(0,3)),
        ]);
        $purchases->post($actor, 'b14-demo-purchase', $purchase['id'], $purchase['version']);
        $purchase = $purchases->detail($purchase['id']);
        foreach ($purchase['lines'] as $index => $line) {
            $purchases->weigh($actor,$purchase['id'],$line->id,1750000+$index*200000,$purchase['version']+$index);
        }
        $sales = app(SaleService::class);
        foreach ($purchase['lines']->take(3) as $index => $line) {
            $sales->issue($actor,'b14-demo-sale-'.$index,[
                'buyer_id'=>$index===1?4:3,'invoice_date'=>JalaliDate::toGregorian('1405-09-'.(21+$index)),
                'currency_code'=>'IRR','rate_type'=>'fixed','rial_rate'=>'1','discount_minor'=>3500000,
                'receivable_account_id'=>5,'revenue_account_id'=>6,'cost_account_id'=>7,'inventory_account_id'=>1,
                'lines'=>[['product_id'=>$line->product_id,'price_per_ton_minor'=>76000000,'discount_minor'=>0]],
            ], $index===2);
        }
        foreach ([['1405-10-04',3,18000000],['1405-10-12',4,24000000]] as $index => [$due,$party,$amount]) {
            app(ChequeService::class)->register($actor,'b14-demo-cheque-'.$index,[
                'direction'=>'received','party_id'=>$party,'cheque_number'=>(string)(200+$index),
                'bank_name'=>'بانک نمونه','issued_on'=>$date,'due_on'=>JalaliDate::toGregorian($due),
                'date'=>$date,'currency_code'=>'IRR','amount_minor'=>$amount,'party_account_id'=>5,
                'clearing_account_id'=>11,'deposit_account_id'=>12,
            ]);
        }
        seedTrialCashFlow($ledger);
    });
}

function seedTrialCashFlow(Ledger $ledger): void
{
    $marker = 'گردش ساختگی نمایش B15';
    if (DB::table('ac_journals')->where('memo', $marker)->exists()) {
        return;
    }
    $actor = (int) User::where('email', 'accountant@trial.example.test')->value('id');
    foreach ([7 => 18000000, 8 => 34000000, 9 => 26000000] as $month => $amount) {
        $prefix = sprintf('1405-%02d-', $month);
        $ledger->post($actor, JalaliDate::toGregorian($prefix.'10'), [
            Ledger::line(9, 'IRR', $amount, true), Ledger::line(18, 'IRR', $amount, false),
        ], [], 'journal', memo: $marker);
        $ledger->post($actor, JalaliDate::toGregorian($prefix.'11'), [
            Ledger::line(18, 'IRR', $amount, true), Ledger::line(9, 'IRR', $amount, false),
        ], [], 'journal', memo: $marker);
    }
}

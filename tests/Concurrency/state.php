<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

function check(bool $ok, string $message): void
{
    if (! $ok) {
        throw new RuntimeException($message);
    }
}

$connection = DB::connection();
check(app()->environment('testing') && $connection->getDriverName() === 'mariadb'
    && $connection->getConfig('host') === '127.0.0.1' && $connection->getDatabaseName() === 'b06b_test',
    'The suite requires the dedicated local MariaDB test DB');

$mode = $argv[1];
if ($mode === 'verify') {
    $checks = [
        'stone-code-post' => function (): void {
            check(DB::table('products')->count() === 1, 'Duplicate product');
            check(DB::table('products')->where('stone_code', 'block-123')->exists(), 'Canonical code missing');
            check(DB::table('ac_purchase_invoices')->where('status', 'posted')->count() === 1, 'Duplicate posted purchase');
            check(DB::table('ac_purchase_invoices')->where('status', 'draft')->count() === 1, 'Losing draft missing');
            check(DB::table('ac_journals')->where('source_type', 'purchase')->count() === 1, 'Duplicate purchase journal');
        },
        'waybill-post' => function (): void {
            check(DB::table('ac_waybills')->count() === 1, 'Wrong waybill count');
            check(DB::table('products')->count() === 1, 'Wrong stone count');
            check((int) DB::table('ac_journal_lines')->where('account_id', 6)->sum('rial_minor') === 0, 'Uncleared freight');
        },
        'waybill-settle' => function (): void {
            check(DB::table('ac_waybill_settlements')->count() === 1, 'Duplicate waybill settlement');
            check((int) DB::table('ac_waybill_settlements')->sum('amount_minor') === 70, 'Wrong waybill balance');
        },

        'expense-settle' => function (): void {
            check(DB::table('ac_expense_settlements')->count() === 1, 'Duplicate expense settlement');
            check((int) DB::table('ac_expense_settlements')->sum('amount_minor') === 70, 'Wrong settlement');
            check(DB::table('ac_journals')->where('source_type', 'expense')->count() === 1, 'Repeated expense posting');
        },

        'sale-post' => function (): void {
            check(DB::table('ac_sales_invoices')->where('status', 'posted')->count() === 1, 'Duplicate sale');
            check(DB::table('products')->where('status', 'sold')->count() === 1, 'Incorrect product state');
        },
        'sale-allocate' => function (): void {
            check(DB::table('ac_sale_allocations')->count() === 1, 'Duplicate sale allocation');
            check((int) DB::table('ac_sale_allocations')->sum('amount_minor') === 70, 'Wrong sale allocation');
        },
        'sale-gateway' => function (): void {
            check(DB::table('ac_gateway_advances')->count() === 1, 'Duplicate gateway receipt');
            check(DB::table('ac_journals')->where('source_type', 'site_advance')->count() === 1, 'Duplicate advance journal');
        },
        'sale-number' => function (): void {
            foreach (['proforma_number', 'invoice_number'] as $column) {
                $values = DB::table('ac_sales_invoices')->whereNotNull($column)->orderBy($column)->pluck($column)->map(fn ($n) => (int) $n)->all();
                check($values === [1, 2], 'Incorrect '.$column);
            }
        },

        'purchase-post' => function (): void {
            check(DB::table('products')->count() === 2, 'Duplicate product creation');
            check(DB::table('ac_journals')->where('source_type', 'purchase')->count() === 1, 'Duplicate purchase posting');
            check(DB::table('ac_posting_audits')->where('target_type', 'purchase')->where('action', 'post')->count() === 1, 'Duplicate purchase audit');
        },
        'purchase-allocate' => function (): void {
            check(DB::table('ac_purchase_allocations')->count() === 1, 'Concurrent allocation succeeded twice');
            check((int) DB::table('ac_purchase_allocations')->sum('amount_minor') === 70, 'Incorrect allocation balance');
        },
        'journals' => function (): void {
            $numbers = DB::table('ac_journals')->where('sequence', 'journal')->orderBy('number')->pluck('number')->map(fn ($n) => (int) $n)->all();
            check($numbers === range(1, 20), 'Incorrect sequence');
        },
        'bank' => function (): void {
            check((int) DB::table('ac_journal_lines')->where('account_id', 1)->sum('rial_minor') === 40, 'Incorrect bank total');
            check((int) DB::table('ac_journal_lines')->where('account_id', 2)->sum('rial_minor') === 20, 'Incorrect destination total');
            check(DB::table('ac_fund_documents')->count() === 12, 'Bank rows missing');
        },
        'cheque' => function (): void {
            check(DB::table('ac_cheque_events')->count() === 2, 'Wrong event count');
            check(DB::table('ac_journals')->count() === 2, 'Wrong cheque journal count');
            check(DB::table('ac_posting_audits')->where('target_type', 'cheque')->count() === 2, 'Wrong cheque audit count');
        },
        'deadlock' => function (): void {
            check(DB::table('b06b_deadlock')->orderBy('id')->pluck('value')->map(fn ($v) => (int) $v)->all() === [2, 2], 'Partial deadlock effects');
        },
        'close' => function (): void {
            check(DB::table('ac_fiscal_periods')->whereNotNull('closed_at')->count() === 1, 'Period not closed');
            check(DB::table('ac_journals')->count() === (int) $GLOBALS['argv'][3], 'Wrong journal count after close');
        },
        'rollback' => function (): void {
            foreach (['ac_cheques', 'ac_cheque_events', 'ac_cheque_commands', 'ac_journals', 'ac_journal_lines', 'ac_posting_audits'] as $table) {
                check(DB::table($table)->count() === 0, "Partial rollback in $table");
            }
        },
        'unique' => function (): void {
            check(DB::table('ac_cheques')->count() === 1 && DB::table('ac_journals')->count() === 1, 'Duplicate cheque effects');
            $journal = (array) DB::table('ac_journals')->first();
            unset($journal['id']);
            try {
                DB::table('ac_journals')->insert($journal);
                throw new LogicException('Duplicate sequence accepted');
            } catch (UniqueConstraintViolationException $expected) {
            }
        },
    ];
    $checks[$argv[2]]();
    check(DB::table('ac_journal_lines')->select('journal_id', 'currency')->groupBy('journal_id', 'currency')
        ->havingRaw('SUM(debit_minor) <> SUM(credit_minor) OR SUM(rial_minor) <> 0')->get()->isEmpty(), 'Unbalanced journal');
    if ($argv[2] === 'journals') {
        check((int) DB::table('ac_journal_lines')->where('currency', 'USD')->sum('debit_minor') === 40, 'Incorrect USD minor totals');
        check((int) DB::table('ac_journal_lines')->where('currency', 'EUR')->sum('debit_minor') === 60, 'Incorrect EUR minor totals');
        check((int) DB::table('ac_journal_lines')->where('currency', 'IRR')->sum('debit_minor') === 100, 'Incorrect IRR totals');
        check((int) DB::table('ac_journal_lines')->where('currency', 'USD')->where('debit_minor', '>', 0)->sum('rial_minor') === 20, 'Incorrect rounded USD totals');
        check((int) DB::table('ac_journal_lines')->where('currency', 'EUR')->where('debit_minor', '>', 0)->sum('rial_minor') === 40, 'Incorrect rounded EUR totals');
    }
    echo 'OK';
    exit;
}
check($mode === 'seed', 'Unknown mode');
DB::unprepared('DROP TRIGGER IF EXISTS b06b_abort_event');
foreach (['ac_waybill_commands', 'ac_waybill_settlements', 'ac_waybill_lines', 'ac_waybills', 'ac_expense_commands', 'ac_expense_settlements', 'ac_expenses', 'ac_sale_commands', 'ac_sale_allocations', 'ac_gateway_advances', 'ac_sale_lines', 'ac_sales_invoices', 'ac_purchase_commands', 'ac_purchase_allocations', 'ac_purchase_lines', 'products', 'ac_purchase_invoices', 'ac_party_roles', 'ac_cheque_commands', 'ac_cheque_events', 'ac_cheques', 'ac_chequebooks', 'ac_ledger_openings', 'ac_fund_documents',
    'ac_journal_lines', 'ac_journals', 'ac_cash_accounts', 'ac_accounts', 'ac_fiscal_periods', 'ac_posting_audits', 'ac_parties', 'users'] as $table) {
    DB::table($table)->delete();
}
DB::table('ac_finance_sequences')->where('name', '!=', 'write_lock')->delete();
DB::table('users')->insert(['id' => 1, 'name' => 'Fixture', 'email' => 'fixture@example.test', 'password' => 'unused', 'role' => 'accountant', 'accountant_slot' => 1]);
DB::table('ac_parties')->insert(['id' => 1, 'party_code' => 'FAKE', 'name_fa' => 'fixture', 'name_en' => 'fixture']);
DB::table('ac_fiscal_periods')->insert(['id' => 1, 'jalali_year' => 1405, 'starts_on' => '2026-03-21', 'ends_on' => '2027-03-20']);
foreach (range(1, 7) as $id) {
    DB::table('ac_accounts')->insert(['id' => $id, 'code' => (string) $id, 'name_fa' => 'fixture', 'name_en' => 'fixture', 'type' => $id <= 4 || $id === 7 ? 'asset' : 'liability']);
}
foreach ([1, 2] as $id) {
    DB::table('ac_cash_accounts')->insert(['id' => $id, 'ledger_account_id' => $id, 'name' => 'fixture', 'kind' => 'bank', 'currency' => 'IRR']);
}
DB::table('ac_chequebooks')->insert(['id' => 1, 'cash_account_id' => 1, 'label' => 'fixture', 'first_number' => '1', 'last_number' => '999']);
DB::table('ac_party_roles')->insert(['party_id' => 1, 'role_code' => 'supplier']);
DB::table('ac_party_roles')->insert(['party_id' => 1, 'role_code' => 'customer']);
if (str_starts_with($argv[2], 'sale-')) {
    DB::table('ac_accounts')->insert([
        ['id' => 8, 'code' => '8', 'name_fa' => 'fixture', 'name_en' => 'fixture', 'type' => 'revenue'],
        ['id' => 9, 'code' => '9', 'name_fa' => 'fixture', 'name_en' => 'fixture', 'type' => 'expense'],
    ]);
    DB::table('ac_purchase_invoices')->insert(['id' => 1, 'supplier_id' => 1, 'invoice_date' => '2026-03-21',
        'currency_code' => 'IRR', 'rial_rate' => '1', 'inventory_account_id' => 4, 'payable_account_id' => 5,
        'freight_account_id' => 6, 'status' => 'posted', 'total_minor' => 80]);
    foreach ([1, 2] as $stone) {
        DB::table('products')->insert(['id' => $stone, 'status' => 'unpublished', 'name_fa' => 'fixture',
            'purchase_weight_grams' => 1000000, 'weighbridge_weight_grams' => 1000000]);
        DB::table('ac_purchase_lines')->insert(['invoice_id' => 1, 'product_id' => $stone, 'name_fa' => 'fixture',
            'purchase_weight_grams' => 1000000, 'price_per_ton_minor' => 40, 'freight_irr' => 0, 'landed_irr' => 40]);
    }
}
if ($argv[2] === 'expense-settle') {
    DB::table('ac_accounts')->insert(['id' => 9, 'code' => '9', 'name_fa' => 'fixture', 'name_en' => 'fixture', 'type' => 'expense']);
    DB::table('ac_expense_categories')->updateOrInsert(['id' => 1], ['label' => 'fixture', 'is_active' => true]);
}
DB::table('ac_party_roles')->insert(['party_id' => 1, 'role_code' => 'driver']);
Schema::dropIfExists('b06b_deadlock');
Schema::create('b06b_deadlock', function (Blueprint $table): void {
    $table->engine = 'InnoDB';
    $table->id();
    $table->integer('value');
});
DB::table('b06b_deadlock')->insert([['id' => 1, 'value' => 0], ['id' => 2, 'value' => 0]]);
if ($argv[2] === 'rollback') {
    DB::unprepared("CREATE TRIGGER b06b_abort_event BEFORE INSERT ON ac_cheque_events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='B06b injected event failure'");
}
$engine = DB::select("SELECT DISTINCT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE 'ac\\_%'");
check(count($engine) === 1 && $engine[0]->ENGINE === 'InnoDB', 'Unexpected financial storage engine');
echo json_encode(DB::selectOne('SELECT VERSION() AS version, @@tx_isolation AS isolation'));

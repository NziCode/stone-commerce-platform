<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ac_sales_invoices', function (Blueprint $t): void {
            $t->engine = 'InnoDB';
            $t->id();
            $t->foreignId('buyer_id')->constrained('ac_parties')->restrictOnDelete();
            $t->date('invoice_date');
            $t->string('status', 16);
            $t->unsignedBigInteger('proforma_number')->nullable()->unique();
            $t->unsignedBigInteger('invoice_number')->nullable()->unique();
            $t->string('rate_type', 8);
            $t->char('currency_code', 3);
            $t->string('rial_rate', 26);
            $t->bigInteger('discount_minor');
            $t->bigInteger('net_minor');
            foreach (['receivable_account_id', 'revenue_account_id', 'cost_account_id', 'inventory_account_id'] as $name) {
                $t->foreignId($name)->constrained('ac_accounts')->restrictOnDelete();
            }
            $t->foreignId('journal_id')->nullable()->unique()->constrained('ac_journals')->restrictOnDelete();
            $t->foreignId('reversal_id')->nullable()->unique()->constrained('ac_journals')->restrictOnDelete();
        });
        Schema::create('ac_sale_lines', function (Blueprint $t): void {
            $t->engine = 'InnoDB';
            $t->id();
            $t->foreignId('invoice_id')->constrained('ac_sales_invoices')->restrictOnDelete();
            $t->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $t->foreignId('active_product_id')->nullable()->unique()->constrained('products')->restrictOnDelete();
            foreach (['weight_grams', 'price_per_ton_minor', 'discount_minor', 'invoice_share_minor', 'net_minor', 'landed_irr', 'profit_irr'] as $name) {
                $t->bigInteger($name);
            }
            $t->unique(['invoice_id', 'product_id']);
        });
        Schema::create('ac_sale_allocations', function (Blueprint $t): void {
            $t->engine = 'InnoDB';
            $t->id();
            $t->foreignId('invoice_id')->constrained('ac_sales_invoices')->restrictOnDelete();
            $t->foreignId('fund_document_id')->nullable()->constrained('ac_fund_documents')->restrictOnDelete();
            $t->foreignId('cheque_id')->nullable()->constrained('ac_cheques')->restrictOnDelete();
            $t->bigInteger('amount_minor');
            $t->foreignId('adjustment_journal_id')->nullable()->unique()->constrained('ac_journals')->restrictOnDelete();
            $t->bigInteger('book_irr');
            $t->bigInteger('receipt_irr')->nullable();
            $t->timestamp('removed_at')->nullable();
        });
        Schema::create('ac_gateway_advances', function (Blueprint $t): void {
            $t->engine = 'InnoDB';
            $t->id();
            $t->string('gateway_reference', 100)->unique();
            $t->string('reservation_reference', 100)->nullable();
            $t->foreignId('buyer_id')->constrained('ac_parties')->restrictOnDelete();
            $t->bigInteger('amount_irr');
            $t->date('effective_on');
            $t->foreignId('journal_id')->nullable()->unique()->constrained('ac_journals')->restrictOnDelete();
        });
        Schema::table('ac_sale_allocations', function (Blueprint $t): void {
            $t->foreignId('gateway_advance_id')->nullable()->constrained('ac_gateway_advances')->restrictOnDelete();
            $t->bigInteger('advance_irr')->nullable();
        });
        Schema::create('ac_sale_commands', function (Blueprint $t): void {
            $t->engine = 'InnoDB';
            $t->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $t->string('request_key', 64);
            $t->char('fingerprint', 64);
            $t->json('result');
            $t->primary(['actor_id', 'request_key']);
        });
    }

    public function down(): void
    {
        foreach (['ac_sale_commands', 'ac_sale_allocations', 'ac_gateway_advances', 'ac_sale_lines', 'ac_sales_invoices'] as $name) {
            Schema::dropIfExists($name);
        }
    }
};

<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ac_purchase_invoices', function (Blueprint $t): void {
            $t->engine = 'InnoDB';
            $t->id();
            $t->foreignId('supplier_id')->constrained('ac_parties')->restrictOnDelete();
            $t->date('invoice_date');
            $t->char('currency_code', 3);
            $t->string('rial_rate', 26);
            foreach (['inventory_account_id', 'payable_account_id', 'freight_account_id'] as $name) {
                $t->foreignId($name)->constrained('ac_accounts')->restrictOnDelete();
            }
            $t->string('status', 12)->default('draft');
            $t->unsignedInteger('version')->default(1);
            $t->bigInteger('total_minor')->nullable();
            $t->foreignId('journal_id')->nullable()->unique()->constrained('ac_journals')->restrictOnDelete();
            $t->foreignId('reversal_id')->nullable()->unique()->constrained('ac_journals')->restrictOnDelete();
            $t->timestamps();
        });
        Schema::create('products', function (Blueprint $t): void {
            $t->engine = 'InnoDB';
            $t->id();
            $t->string('name_fa');
            $t->string('name_en')->nullable();
            $t->string('status', 16)->default('unpublished');
            $t->unsignedBigInteger('purchase_weight_grams');
            $t->unsignedBigInteger('weighbridge_weight_grams')->nullable();
        });
        Schema::create('ac_purchase_lines', function (Blueprint $t): void {
            $t->engine = 'InnoDB';
            $t->id();
            $t->foreignId('invoice_id')->constrained('ac_purchase_invoices')->restrictOnDelete();
            $t->foreignId('product_id')->nullable()->unique()->constrained('products')->restrictOnDelete();
            $t->string('name_fa');
            $t->string('name_en')->nullable();
            $t->unsignedBigInteger('purchase_weight_grams');
            $t->unsignedBigInteger('price_per_ton_minor');
            $t->unsignedBigInteger('freight_irr');
            $t->bigInteger('supplier_minor')->nullable();
            $t->bigInteger('landed_irr')->nullable();
            $t->unsignedBigInteger('weighbridge_weight_grams')->nullable();
            $t->foreignId('weighed_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->timestamp('weighed_at')->nullable();
        });
        Schema::create('ac_purchase_allocations', function (Blueprint $t): void {
            $t->engine = 'InnoDB';
            $t->id();
            $t->foreignId('invoice_id')->constrained('ac_purchase_invoices')->restrictOnDelete();
            $t->foreignId('fund_document_id')->nullable()->constrained('ac_fund_documents')->restrictOnDelete();
            $t->foreignId('cheque_id')->nullable()->constrained('ac_cheques')->restrictOnDelete();
            $t->bigInteger('amount_minor');
            $t->timestamp('created_at');
        });
        Schema::create('ac_purchase_commands', function (Blueprint $t): void {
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
        foreach (['ac_purchase_commands', 'ac_purchase_allocations', 'ac_purchase_lines', 'products', 'ac_purchase_invoices'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};

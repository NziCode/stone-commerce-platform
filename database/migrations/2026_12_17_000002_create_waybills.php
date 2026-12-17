<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ac_waybills', function (Blueprint $t): void {
            $t->engine = 'InnoDB';
            $t->id();
            $t->string('number', 50)->unique();
            $t->date('transport_on');
            $t->foreignId('driver_id')->constrained('ac_parties')->restrictOnDelete();
            $t->string('plate', 32);
            $t->string('origin', 150);
            $t->string('destination', 150);
            $t->string('notes', 500)->nullable();
            $t->foreignId('payable_account_id')->constrained('ac_accounts')->restrictOnDelete();
            $t->foreignId('advance_fund_id')->nullable()->constrained('ac_cash_accounts')->restrictOnDelete();
            $t->bigInteger('freight_irr');
            $t->bigInteger('advance_irr');
            foreach (['journal_id', 'reversal_id', 'correction_journal_id'] as $name) {
                $t->foreignId($name)->nullable()->unique()->constrained('ac_journals')->restrictOnDelete();
            }
        });
        Schema::create('ac_waybill_lines', function (Blueprint $t): void {
            $t->engine = 'InnoDB';
            $t->id();
            $t->foreignId('waybill_id')->constrained('ac_waybills')->restrictOnDelete();
            $t->foreignId('purchase_line_id')->constrained('ac_purchase_lines')->restrictOnDelete();
            $t->foreignId('active_purchase_line_id')->nullable()->unique()->constrained('ac_purchase_lines')->restrictOnDelete();
            $t->bigInteger('weight_grams');
            $t->bigInteger('freight_irr');
            $t->bigInteger('freight_per_ton_irr')->nullable();
            $t->bigInteger('cost_adjustment_irr')->default(0);
        });
        Schema::create('ac_waybill_settlements', function (Blueprint $t): void {
            $t->engine = 'InnoDB';
            $t->id();
            $t->foreignId('waybill_id')->constrained('ac_waybills')->restrictOnDelete();
            $t->foreignId('fund_document_id')->nullable()->constrained('ac_fund_documents')->restrictOnDelete();
            $t->foreignId('cheque_id')->nullable()->constrained('ac_cheques')->restrictOnDelete();
            $t->bigInteger('amount_minor');
        });
        Schema::create('ac_waybill_commands', function (Blueprint $t): void {
            $t->engine = 'InnoDB';
            $t->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $t->string('request_key', 64);
            $t->char('fingerprint', 64);
            $t->unsignedBigInteger('result_id');
            $t->primary(['actor_id', 'request_key']);
        });
    }

    public function down(): void
    {
        foreach (['ac_waybill_commands', 'ac_waybill_settlements', 'ac_waybill_lines', 'ac_waybills'] as $name) {
            Schema::dropIfExists($name);
        }
    }
};

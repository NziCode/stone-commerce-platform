<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ac_expense_categories', function (Blueprint $t): void {
            $t->engine = 'InnoDB';
            $t->id();
            $t->foreignId('parent_id')->nullable()->constrained('ac_expense_categories')->restrictOnDelete();
            $t->string('label', 150);
            $t->boolean('is_active')->default(true);
        });
        foreach (['حقوق و دستمزد', 'اجاره', 'حمل', 'قبوض', 'تبلیغات', 'تعمیرات', 'برش'] as $label) {
            DB::table('ac_expense_categories')->insert(['label' => $label]);
        }
        Schema::create('ac_expenses', function (Blueprint $t): void {
            $t->engine = 'InnoDB';
            $t->id();
            $t->foreignId('category_id')->constrained('ac_expense_categories')->restrictOnDelete();
            $t->foreignId('product_id')->nullable()->constrained('products')->restrictOnDelete();
            $t->foreignId('party_id')->nullable()->constrained('ac_parties')->restrictOnDelete();
            $t->foreignId('expense_account_id')->constrained('ac_accounts')->restrictOnDelete();
            $t->foreignId('payable_account_id')->nullable()->constrained('ac_accounts')->restrictOnDelete();
            $t->foreignId('fund_id')->nullable()->constrained('ac_cash_accounts')->restrictOnDelete();
            $t->foreignId('journal_id')->nullable()->unique()->constrained('ac_journals')->restrictOnDelete();
            $t->foreignId('reversal_id')->nullable()->unique()->constrained('ac_journals')->restrictOnDelete();
            $t->string('warehouse_reference', 100)->nullable();
            $t->date('document_date')->index();
            $t->char('currency_code', 3);
            $t->bigInteger('amount_minor');
            $t->string('rial_rate', 26);
            $t->string('description', 500);
            $t->string('funding', 12);
        });
        Schema::create('ac_expense_settlements', function (Blueprint $t): void {
            $t->engine = 'InnoDB';
            $t->id();
            $t->foreignId('expense_id')->constrained('ac_expenses')->restrictOnDelete();
            $t->foreignId('fund_document_id')->nullable()->constrained('ac_fund_documents')->restrictOnDelete();
            $t->foreignId('cheque_id')->nullable()->constrained('ac_cheques')->restrictOnDelete();
            $t->bigInteger('amount_minor');
        });
        Schema::create('ac_expense_commands', function (Blueprint $t): void {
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
        foreach (['ac_expense_commands', 'ac_expense_settlements', 'ac_expenses', 'ac_expense_categories'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};

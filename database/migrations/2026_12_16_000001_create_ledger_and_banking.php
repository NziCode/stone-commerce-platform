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
        Schema::create('ac_accounts', function (Blueprint $t): void {
            $t->engine = 'InnoDB';
            $t->id();
            $t->string('code', 32)->unique();
            $t->string('name_fa');
            $t->string('name_en');
            $t->string('type', 16);
            $t->foreignId('parent_id')->nullable()->constrained('ac_accounts')->restrictOnDelete();
            $t->boolean('active')->default(true);
        });
        Schema::create('ac_fiscal_periods', function (Blueprint $t): void {
            $t->engine = 'InnoDB';
            $t->id();
            $t->unsignedSmallInteger('jalali_year')->unique();
            $t->date('starts_on')->unique();
            $t->date('ends_on');
            $t->timestamp('closed_at')->nullable();
            $t->foreignId('closed_by')->nullable()->constrained('users')->restrictOnDelete();
        });
        Schema::create('ac_finance_sequences', function (Blueprint $t): void {
            $t->engine = 'InnoDB';
            $t->string('name', 48)->primary();
            $t->unsignedBigInteger('value');
        });
        DB::table('ac_finance_sequences')->insert(['name' => 'write_lock', 'value' => 0]);
        Schema::create('ac_journals', function (Blueprint $t): void {
            $t->engine = 'InnoDB';
            $t->id();
            $t->foreignId('period_id')->constrained('ac_fiscal_periods')->restrictOnDelete();
            $t->string('sequence', 48);
            $t->unsignedBigInteger('number');
            $t->date('effective_on')->index();
            $t->string('source_type', 32);
            $t->unsignedBigInteger('source_id')->nullable();
            $t->foreignId('reverse_of_id')->nullable()->unique()->constrained('ac_journals')->restrictOnDelete();
            $t->foreignId('posted_by')->constrained('users')->restrictOnDelete();
            $t->string('memo', 500)->nullable();
            $t->timestamp('posted_at');
            $t->unique(['sequence', 'number']);
        });
        Schema::create('ac_journal_lines', function (Blueprint $t): void {
            $t->engine = 'InnoDB';
            $t->id();
            $t->foreignId('journal_id')->constrained('ac_journals')->restrictOnDelete();
            $t->foreignId('account_id')->constrained('ac_accounts')->restrictOnDelete();
            $t->foreignId('party_id')->nullable()->constrained('ac_parties')->restrictOnDelete();
            $t->char('currency', 3);
            $t->bigInteger('debit_minor');
            $t->bigInteger('credit_minor');
            $t->bigInteger('rial_minor');
            $t->string('rial_rate', 26);
            $t->bigInteger('usd_minor')->nullable();
        });
        Schema::create('ac_cash_accounts', function (Blueprint $t): void {
            $t->engine = 'InnoDB';
            $t->id();
            $t->foreignId('ledger_account_id')->unique()->constrained('ac_accounts')->restrictOnDelete();
            $t->string('name');
            $t->string('kind', 8);
            $t->char('currency', 3);
        });
        Schema::create('ac_fund_documents', function (Blueprint $t): void {
            $t->engine = 'InnoDB';
            $t->id();
            $t->string('kind', 10);
            $t->foreignId('journal_id')->unique()->constrained('ac_journals')->restrictOnDelete();
        });
        Schema::create('ac_ledger_openings', function (Blueprint $t): void {
            $t->engine = 'InnoDB';
            $t->string('identity', 120)->primary();
            $t->foreignId('journal_id')->unique()->constrained('ac_journals')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        foreach (['ac_ledger_openings', 'ac_fund_documents', 'ac_cash_accounts', 'ac_journal_lines', 'ac_journals', 'ac_finance_sequences', 'ac_fiscal_periods', 'ac_accounts'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};

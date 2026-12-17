<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ac_chequebooks', function (Blueprint $t): void {
            $t->engine = 'InnoDB';
            $t->id();
            $t->foreignId('cash_account_id')->constrained('ac_cash_accounts')->restrictOnDelete();
            $t->string('label', 100);
            $t->string('first_number', 50);
            $t->string('last_number', 50);
            $t->unique(['cash_account_id', 'label']);
        });
        Schema::create('ac_cheques', function (Blueprint $t): void {
            $t->engine = 'InnoDB';
            $t->id();
            $t->foreignId('party_id')->constrained('ac_parties')->restrictOnDelete();
            $t->foreignId('chequebook_id')->nullable()->constrained('ac_chequebooks')->restrictOnDelete();
            $t->foreignId('issuer_fund_id')->nullable()->constrained('ac_cash_accounts')->restrictOnDelete();
            $t->string('direction', 12);
            $t->string('cheque_number', 50);
            $t->string('sayad_id', 32)->nullable();
            $t->boolean('issuer_confirmed')->nullable();
            $t->string('bank_name', 100);
            $t->string('branch_name', 100)->nullable();
            $t->date('issued_on');
            $t->date('due_on');
            $t->string('notes', 500)->nullable();
            $t->string('status', 20);
            $t->char('currency_code', 3);
            $t->bigInteger('amount_minor');
            foreach (['party_account_id', 'clearing_account_id', 'deposit_account_id'] as $name) {
                $t->foreignId($name)->nullable()->constrained('ac_accounts')->restrictOnDelete();
            }
            $t->json('rates');
            $t->unique(['issuer_fund_id', 'cheque_number']);
            $t->unique('sayad_id');
            $t->index(['status', 'due_on', 'direction', 'id']);
        });
        Schema::create('ac_cheque_events', function (Blueprint $t): void {
            $t->engine = 'InnoDB';
            $t->id();
            $t->foreignId('cheque_id')->constrained('ac_cheques')->restrictOnDelete();
            $t->unsignedInteger('event_no');
            $t->string('from_status', 20)->nullable();
            $t->string('to_status', 20);
            $t->foreignId('cash_account_id')->nullable()->constrained('ac_cash_accounts')->restrictOnDelete();
            $t->foreignId('endorsee_party_id')->nullable()->constrained('ac_parties')->restrictOnDelete();
            $t->foreignId('journal_id')->unique()->constrained('ac_journals')->restrictOnDelete();
            $t->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $t->date('effective_on');
            $t->timestamp('occurred_at');
            $t->unique(['cheque_id', 'event_no']);
        });
        Schema::create('ac_cheque_commands', function (Blueprint $t): void {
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
        foreach (['ac_cheque_commands', 'ac_cheque_events', 'ac_cheques', 'ac_chequebooks'] as $name) {
            Schema::dropIfExists($name);
        }
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ac_purchase_allocations', function (Blueprint $t): void {
            $t->bigInteger('source_minor')->nullable();
            $t->bigInteger('book_irr')->nullable();
            $t->string('payment_rate', 26)->nullable();
            $t->foreignId('fx_journal_id')->nullable()->unique()->constrained('ac_journals')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        $isSqlite = Schema::getConnection()->getDriverName() === 'sqlite';
        if (! $isSqlite) {
            Schema::table('ac_purchase_allocations', function (Blueprint $t): void {
                $t->dropForeign(['fx_journal_id']);
            });
        }
        Schema::table('ac_purchase_allocations', function (Blueprint $t): void {
            $t->dropUnique(['fx_journal_id']);
        });
        Schema::table('ac_purchase_allocations', function (Blueprint $t) use ($isSqlite): void {
            if ($isSqlite) {
                $t->dropForeign(['fx_journal_id']);
            }
            $t->dropColumn(['fx_journal_id', 'source_minor', 'book_irr', 'payment_rate']);
        });
    }
};

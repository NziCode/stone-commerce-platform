<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $collation = Schema::getConnection()->getDriverName() === 'sqlite' ? 'BINARY' : 'utf8mb4_bin';
        Schema::table('products', function (Blueprint $table) use ($collation): void {
            $table->string('stone_code', 100)->collation($collation)->nullable()->unique('products_stone_code_unique');
        });
        Schema::table('ac_purchase_lines', function (Blueprint $table) use ($collation): void {
            $table->string('stone_code', 100)->collation($collation)->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('ac_purchase_lines', function (Blueprint $table): void {
            $table->dropIndex(['stone_code']);
        });
        Schema::table('ac_purchase_lines', function (Blueprint $table): void {
            $table->dropColumn('stone_code');
        });
        Schema::table('products', function (Blueprint $table): void {
            $table->dropUnique('products_stone_code_unique');
        });
        Schema::table('products', function (Blueprint $table): void {
            $table->dropColumn('stone_code');
        });
    }
};

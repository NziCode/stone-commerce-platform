<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('public_home_pages', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->string('locale', 2)->primary();
            $table->json('content');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('public_home_pages');
    }
};

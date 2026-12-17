<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ac_parties', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->id();
            $table->string('party_code', 40)->unique();
            $table->string('name_fa', 191);
            $table->string('name_en', 191)->nullable();
            $table->string('phone', 40)->nullable();
            $table->text('address')->nullable();
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('owner_id')->nullable()->unique();
            $table->unsignedBigInteger('site_customer_id')->nullable()->unique();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
            $table->softDeletes();
            $table->index(['is_active', 'id']);
        });

        Schema::create('ac_party_roles', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('party_id')->constrained('ac_parties')->restrictOnDelete();
            $table->string('role_code', 20);
            $table->unique(['party_id', 'role_code']);
            $table->index(['role_code', 'party_id']);
        });

        Schema::create('ac_posting_audits', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('actor_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('actor_kind', 16);
            $table->string('target_type', 40);
            $table->unsignedBigInteger('target_id');
            $table->string('action', 32);
            $table->json('changes');
            $table->dateTime('occurred_at', 6);
            $table->index(['target_type', 'target_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ac_posting_audits');
        Schema::dropIfExists('ac_party_roles');
        Schema::dropIfExists('ac_parties');
    }
};

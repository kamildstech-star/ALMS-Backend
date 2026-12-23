<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('report_exports', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('report', 40);
            $table->string('format', 8);
            $table->json('filters');
            $table->json('totals');
            $table->string('snapshot_hash', 64);
            $table->unsignedBigInteger('row_count');
            $table->timestamp('created_at');
            $table->timestamp('expires_at')->index();
            $table->index(['company_id', 'actor_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('report_exports');
    }
};

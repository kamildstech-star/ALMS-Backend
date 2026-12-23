<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table): void {
            $table->string('method', 24)->nullable();
            $table->string('notes', 500)->nullable();
            $table->string('issued_party_name', 180)->nullable();
            $table->json('issued_identity')->nullable();
            $table->longText('issued_logo')->nullable();
            $table->index(['company_id', 'party_id', 'direction'], 'ledger_payment_party_idx');
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table): void {
            $table->dropIndex('ledger_payment_party_idx');
            $table->dropColumn(['method', 'notes', 'issued_party_name', 'issued_identity', 'issued_logo']);
        });
    }
};

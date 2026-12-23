<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('obligations', function (Blueprint $table): void {
            $table->string('reference', 120)->nullable();
            $table->unsignedInteger('revision')->default(1);
            $table->string('issued_party_name', 180)->nullable();
            $table->json('issued_identity')->nullable();
            $table->longText('issued_logo')->nullable();
            $table->index(['company_id', 'kind', 'direction', 'business_date'], 'ledger_document_search_idx');
        });
        Schema::create('document_requests', function (Blueprint $table): void {
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('request_key', 96);
            $table->char('request_hash', 64);
            $table->unsignedBigInteger('obligation_id');
            $table->primary(['company_id', 'actor_id', 'request_key']);
            $table->foreign(['company_id', 'obligation_id'])->references(['company_id', 'id'])->on('obligations')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('document_requests');
        Schema::table('obligations', function (Blueprint $table): void {
            $table->dropIndex('ledger_document_search_idx');
            $table->dropColumn(['reference', 'revision', 'issued_party_name', 'issued_identity', 'issued_logo']);
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('parties', function (Blueprint $table): void {
            $table->string('email', 254)->nullable();
            $table->string('phone', 40)->nullable();
            $table->string('address', 1200)->nullable();
            $table->text('notes')->nullable();
            $table->unsignedSmallInteger('due_terms_days')->default(0);
        });
        Schema::table('accounts', function (Blueprint $table): void {
            $table->text('notes')->nullable();
        });
        Schema::create('directory_requests', function (Blueprint $table): void {
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('request_key', 96);
            $table->char('request_hash', 64);
            $table->string('entity', 12);
            $table->unsignedBigInteger('result_id');
            $table->primary(['company_id', 'actor_id', 'request_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('directory_requests');
        Schema::table('accounts', fn (Blueprint $table) => $table->dropColumn('notes'));
        Schema::table('parties', fn (Blueprint $table) => $table->dropColumn(['email', 'phone', 'address', 'notes', 'due_terms_days']));
    }
};

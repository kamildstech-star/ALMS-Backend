<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('parties', function (Blueprint $t): void {
            $this->scope($t);
            $t->string('name', 180);
            $t->boolean('customer')->default(false);
            $t->boolean('supplier')->default(false);
            $t->timestamp('archived_at')->nullable();
            $t->timestamps();
            $t->index(['company_id', 'name']);
        });
        Schema::create('accounts', function (Blueprint $t): void {
            $this->scope($t);
            $t->string('code', 40);
            $t->string('name', 180);
            $t->enum('kind', ['cash', 'bank', 'ar', 'ap', 'revenue', 'expense', 'equity', 'customer_advance', 'supplier_advance']);
            $t->timestamp('archived_at')->nullable();
            $t->timestamps();
            $t->unique(['company_id', 'code']);
        });
        Schema::create('ledger_sequences', function (Blueprint $t): void {
            $t->foreignId('company_id')->constrained()->restrictOnDelete();
            $t->string('stream', 24);
            $t->unsignedBigInteger('value');
            $t->primary(['company_id', 'stream']);
        });
        Schema::create('journal_entries', function (Blueprint $t): void {
            $this->scope($t);
            $t->date('business_date');
            $t->unsignedBigInteger('sequence');
            $t->string('number', 48);
            $t->string('operation', 32);
            $t->string('source_type', 24)->nullable();
            $t->unsignedBigInteger('source_id')->nullable();
            $t->unsignedBigInteger('reverses_id')->nullable();
            $t->string('reason', 500)->nullable();
            $t->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $t->timestamp('created_at')->useCurrent();
            $t->unique(['company_id', 'sequence']);
            $t->unique(['company_id', 'number']);
            $t->unique(['company_id', 'reverses_id']);
            $t->unique(['company_id', 'source_type', 'source_id', 'operation'], 'ledger_source_op_unique');
            $t->index(['company_id', 'business_date', 'sequence']);
            $this->link($t, 'reverses_id', 'journal_entries');
        });
        Schema::create('journal_entry_lines', function (Blueprint $t): void {
            $this->scope($t);
            $t->unsignedBigInteger('journal_entry_id');
            $t->unsignedBigInteger('account_id');
            $t->unsignedBigInteger('party_id')->nullable();
            $t->enum('side', ['debit', 'credit']);
            $t->decimal('amount', 18, 2);
            $this->link($t, 'journal_entry_id', 'journal_entries');
            $this->link($t, 'account_id', 'accounts');
            $this->link($t, 'party_id', 'parties');
            $t->index(['company_id', 'account_id', 'party_id'], 'ledger_line_account_party_idx');
        });
        Schema::create('obligations', function (Blueprint $t): void {
            $this->scope($t);
            $t->unsignedBigInteger('party_id');
            $t->enum('direction', ['ar', 'ap']);
            $t->enum('kind', ['invoice', 'bill', 'manual', 'opening']);
            $t->enum('status', ['draft', 'posted', 'void'])->default('draft');
            $t->date('business_date');
            $t->date('due_date');
            $t->decimal('amount', 18, 2)->default(0);
            $t->string('description', 500)->nullable();
            $t->unsignedBigInteger('journal_entry_id')->nullable();
            $t->timestamps();
            $this->link($t, 'party_id', 'parties');
            $this->link($t, 'journal_entry_id', 'journal_entries');
            $t->unique(['company_id', 'journal_entry_id']);
            $t->index(['company_id', 'party_id', 'direction', 'due_date'], 'ledger_obligation_aging_idx');
        });
        Schema::create('obligation_items', function (Blueprint $t): void {
            $this->scope($t);
            $t->unsignedBigInteger('obligation_id');
            $t->string('description', 255);
            $t->decimal('quantity', 18, 4);
            $t->decimal('unit_price', 18, 4);
            $t->decimal('discount', 18, 4)->default(0);
            $t->decimal('amount', 18, 2);
            $this->link($t, 'obligation_id', 'obligations');
        });
        Schema::create('payments', function (Blueprint $t): void {
            $this->scope($t);
            $t->unsignedBigInteger('party_id');
            $t->unsignedBigInteger('cash_account_id');
            $t->unsignedBigInteger('journal_entry_id');
            $t->unsignedBigInteger('refund_of_id')->nullable();
            $t->enum('direction', ['ar', 'ap']);
            $t->decimal('amount', 18, 2);
            $t->decimal('initial_advance', 18, 2);
            $t->string('reference', 120)->nullable();
            $this->link($t, 'party_id', 'parties');
            $this->link($t, 'cash_account_id', 'accounts');
            $this->link($t, 'journal_entry_id', 'journal_entries');
            $this->link($t, 'refund_of_id', 'payments');
            $t->unique(['company_id', 'journal_entry_id']);
        });
        Schema::create('payment_allocations', function (Blueprint $t): void {
            $this->scope($t);
            $t->unsignedBigInteger('payment_id');
            $t->unsignedBigInteger('obligation_id');
            $t->unsignedBigInteger('journal_entry_id');
            $t->decimal('amount', 18, 2);
            $this->link($t, 'payment_id', 'payments');
            $this->link($t, 'obligation_id', 'obligations');
            $this->link($t, 'journal_entry_id', 'journal_entries');
            $t->unique(['company_id', 'journal_entry_id', 'obligation_id'], 'ledger_alloc_once_per_post_idx');
        });
        Schema::create('credit_notes', function (Blueprint $t): void {
            $this->scope($t);
            $t->unsignedBigInteger('obligation_id');
            $t->unsignedBigInteger('journal_entry_id');
            $t->decimal('amount', 18, 2);
            $this->link($t, 'obligation_id', 'obligations');
            $this->link($t, 'journal_entry_id', 'journal_entries');
            $t->unique(['company_id', 'journal_entry_id']);
        });
        Schema::create('ledger_idempotency', function (Blueprint $t): void {
            $t->foreignId('company_id')->constrained()->restrictOnDelete();
            $t->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $t->string('request_key', 96);
            $t->char('request_hash', 64);
            $t->string('operation', 32);
            $t->unsignedBigInteger('result_id');
            $t->primary(['company_id', 'actor_id', 'request_key']);
            $this->link($t, 'result_id', 'journal_entries');
        });
        if (DB::getDriverName() === 'mysql') {
            foreach (['journal_entry_lines', 'payments', 'payment_allocations', 'credit_notes'] as $name) {
                DB::statement("ALTER TABLE {$name} ADD CONSTRAINT {$name}_amount_positive CHECK (amount > 0)");
            }
            DB::statement('ALTER TABLE obligations ADD CONSTRAINT obligation_amount_valid CHECK (amount >= 0 AND (status <> \'posted\' OR amount > 0))');
            DB::statement('ALTER TABLE payments ADD CONSTRAINT payment_advance_range CHECK (initial_advance >= 0 AND initial_advance <= amount)');
        }
    }

    public function down(): void
    {
        foreach (['ledger_idempotency', 'credit_notes', 'payment_allocations', 'payments', 'obligation_items', 'obligations', 'journal_entry_lines', 'journal_entries', 'ledger_sequences', 'accounts', 'parties'] as $name) {
            Schema::dropIfExists($name);
        }
    }

    private function scope(Blueprint $table): void
    {
        $table->id();
        $table->foreignId('company_id')->constrained()->restrictOnDelete();
        $table->unique(['company_id', 'id']);
    }

    private function link(Blueprint $table, string $field, string $parent): void
    {
        $table->foreign(['company_id', $field])->references(['company_id', 'id'])->on($parent)->restrictOnDelete();
    }
};

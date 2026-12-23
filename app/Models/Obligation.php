<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** Canonical read model for invoices, bills, manual entries and openings. */
final class Obligation extends Model
{
    protected $hidden = ['issued_logo', 'issued_identity'];

    protected static function booted(): void
    {
        self::saving(static fn () => throw new LogicException('Use the ledger obligation service.'));
        self::deleting(static fn () => throw new LogicException('Void or reverse the obligation.'));
    }

    protected function casts(): array
    {
        return ['business_date' => 'immutable_date:Y-m-d', 'due_date' => 'immutable_date:Y-m-d', 'amount' => 'decimal:2'];
    }

    public function journal(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'journal_entry_id');
    }
}

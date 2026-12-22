<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/** Read projection. Ledger writes line sets and their journal atomically. */
final class JournalEntryLine extends Model
{
    public $timestamps = false;

    protected static function booted(): void
    {
        self::saving(static fn () => throw new LogicException('Use the ledger posting service.'));
        self::deleting(static fn () => throw new LogicException('Reverse the journal instead of deleting its lines.'));
    }

    protected function casts(): array
    {
        return ['amount' => 'decimal:2'];
    }
}

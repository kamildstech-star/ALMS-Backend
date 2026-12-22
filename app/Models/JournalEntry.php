<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/** Read projection. Post and correct journals through the Ledger service. */
final class JournalEntry extends Model
{
    public const UPDATED_AT = null;

    protected static function booted(): void
    {
        self::saving(static fn () => throw new LogicException('Use the ledger posting service.'));
        self::deleting(static fn () => throw new LogicException('Reverse the journal instead of deleting it.'));
    }

    protected function casts(): array
    {
        return ['business_date' => 'immutable_date:Y-m-d'];
    }

    public function lines(): HasMany
    {
        return $this->hasMany(JournalEntryLine::class);
    }
}

<?php

namespace App\Models;

use App\Casts\MoneyCast;
use Database\Factories\StatementFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

class Statement extends Model
{
    /** @use HasFactory<StatementFactory> */
    use HasFactory;

    protected $fillable = [
        'user_id',
        'account_id',
        'closing_date',
        'closing_balance',
        'reference',
    ];

    protected $casts = [
        'closing_date' => 'date',
        'closing_balance' => MoneyCast::class,
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /**
     * Delete the statement and unreconcile its entries so they can be corrected
     * and reconciled again.
     */
    public function undo(): bool
    {
        return DB::transaction(function (): bool {
            $this->transactions()->update(['is_reconciled' => false, 'statement_id' => null]);

            return (bool) $this->delete();
        });
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }
}

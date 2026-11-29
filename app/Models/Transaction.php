<?php

namespace App\Models;

use App\Casts\MoneyCast;
use App\Enums\TransactionType;
use App\Exceptions\ReconciledTransactionLocked;
use App\Traits\HasUserScopedTags;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\Tags\HasTags;

class Transaction extends Model implements HasMedia
{
    use HasFactory, HasTags, HasUserScopedTags, InteractsWithMedia;

    protected $fillable = [
        'user_id',
        'type',
        'amount',
        'original_amount',
        'original_currency',
        'description',
        'date',
        'posting_date',
        'account_id',
        'category_id',
        'payee_id',
        'recurring_transaction_id',
        'applied_rule_id',
        'from_account_id',
        'to_account_id',
        'reference',
        'notes',
        'is_reconciled',
        'statement_id',
        'refund_of_id',
    ];

    protected $casts = [
        'amount' => MoneyCast::class,
        'original_amount' => MoneyCast::class,
        'date' => 'date',
        'posting_date' => 'date',
        'is_reconciled' => 'boolean',
        'type' => TransactionType::class,
    ];

    /**
     * Fields that move money or change which statement an entry belongs to.
     *
     * @var array<int, string>
     */
    public const LOCKED_WHEN_RECONCILED = [
        'type', 'amount', 'date', 'posting_date', 'account_id', 'from_account_id', 'to_account_id',
    ];

    private bool $reconciliationLockBypassed = false;

    /**
     * Allow the next save or delete to touch a reconciled transaction.
     */
    public function withoutReconciliationLock(): static
    {
        $this->reconciliationLockBypassed = true;

        return $this;
    }

    protected static function booted(): void
    {
        static::saving(function (Transaction $transaction) {
            if (! $transaction->is_reconciled) {
                $transaction->statement_id = null;
            }
        });

        static::updating(function (Transaction $transaction) {
            if ($transaction->reconciliationLockBypassed || ! $transaction->getOriginal('is_reconciled')) {
                return;
            }

            $lockedChanges = array_values(array_filter(
                self::LOCKED_WHEN_RECONCILED,
                fn (string $field): bool => $transaction->isDirty($field),
            ));

            if ($lockedChanges !== []) {
                throw ReconciledTransactionLocked::forUpdate($transaction, $lockedChanges);
            }
        });

        static::deleting(function (Transaction $transaction) {
            if (! $transaction->reconciliationLockBypassed && $transaction->getOriginal('is_reconciled')) {
                throw ReconciledTransactionLocked::forDelete($transaction);
            }
        });

        static::created(function (Transaction $transaction) {
            $transaction->updateAccountBalances();
            $transaction->payee?->recalculateTotalAmount();

            // Apply rules to new transactions (but not those from recurring transactions)
            if (! $transaction->recurring_transaction_id) {
                TransactionRule::applyRules($transaction);
            }
        });

        static::updated(function (Transaction $transaction) {
            $transaction->forgetStaleRelations();
            $transaction->updateAccountBalances();
            $transaction->updateReplacedAccountBalances();
            $transaction->payee?->recalculateTotalAmount();

            // If payee changed, update old payee's total too
            if ($transaction->wasChanged('payee_id') && $transaction->getOriginal('payee_id')) {
                Payee::find($transaction->getOriginal('payee_id'))?->recalculateTotalAmount();
            }
        });

        static::deleted(function (Transaction $transaction) {
            $transaction->updateAccountBalances();
            $transaction->payee?->recalculateTotalAmount();
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function payee(): BelongsTo
    {
        return $this->belongsTo(Payee::class);
    }

    public function fromAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'from_account_id');
    }

    public function toAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'to_account_id');
    }

    public function statement(): BelongsTo
    {
        return $this->belongsTo(Statement::class);
    }

    public function refundOf(): BelongsTo
    {
        return $this->belongsTo(Transaction::class, 'refund_of_id');
    }

    public function refunds(): HasMany
    {
        return $this->hasMany(Transaction::class, 'refund_of_id');
    }

    public function recurringTransaction(): BelongsTo
    {
        return $this->belongsTo(RecurringTransaction::class);
    }

    public function appliedRule(): BelongsTo
    {
        return $this->belongsTo(TransactionRule::class, 'applied_rule_id');
    }

    /**
     * Drop loaded relations whose foreign key just changed, so balance and
     * payee recalculations read the new records instead of the old ones.
     */
    protected function forgetStaleRelations(): void
    {
        $relations = [
            'account_id' => 'account',
            'from_account_id' => 'fromAccount',
            'to_account_id' => 'toAccount',
            'payee_id' => 'payee',
        ];

        foreach ($relations as $column => $relation) {
            if ($this->wasChanged($column)) {
                $this->unsetRelation($relation);
            }
        }
    }

    /**
     * Recalculate accounts this transaction was moved away from.
     */
    public function updateReplacedAccountBalances(): void
    {
        $currentIds = array_filter([$this->account_id, $this->from_account_id, $this->to_account_id]);

        collect(['account_id', 'from_account_id', 'to_account_id'])
            ->filter(fn (string $column): bool => $this->wasChanged($column))
            ->map(fn (string $column): ?int => $this->getOriginal($column))
            ->filter()
            ->reject(fn (int $id): bool => in_array($id, $currentIds, true))
            ->unique()
            ->each(fn (int $id) => Account::find($id)?->updateBalance());
    }

    public function updateAccountBalances(): void
    {
        if ($this->type === TransactionType::Transfer) {
            if ($this->fromAccount) {
                $this->fromAccount->updateBalance();
            }
            if ($this->toAccount) {
                $this->toAccount->updateBalance();
            }
        } else {
            if ($this->account) {
                $this->account->updateBalance();
            }
        }
    }

    protected function typeColor(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->type->getColor()
        );
    }

    protected function typeIcon(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->type->getIcon()
        );
    }

    protected function formattedAmount(): Attribute
    {
        return Attribute::make(
            get: function () {
                $prefix = $this->type->getAmountPrefix();

                $currency = $this->account?->currency ?? 'USD';

                return $prefix.$currency.' '.number_format($this->amount, 2);
            }
        );
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('receipts')
            ->acceptsMimeTypes([
                'image/jpeg',
                'image/png',
                'image/gif',
                'image/webp',
                'application/pdf',
            ]);
    }
}

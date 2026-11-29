<?php

namespace App\Models;

use App\Casts\MoneyCast;
use App\Enums\AccountType;
use App\Enums\StatementDateBasis;
use App\Enums\TransactionType;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use InvalidArgumentException;

class Account extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'parent_id',
        'name',
        'type',
        'icon',
        'color',
        'balance',
        'initial_balance',
        'currency',
        'statement_date_basis',
        'account_number',
        'notes',
        'is_active',
        'exclude_from_net_worth',
        'sort_order',
    ];

    protected $casts = [
        'type' => AccountType::class,
        'statement_date_basis' => StatementDateBasis::class,
        'balance' => MoneyCast::class,
        'initial_balance' => MoneyCast::class,
        'is_active' => 'boolean',
        'exclude_from_net_worth' => 'boolean',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(Account::class, 'parent_id');
    }

    /**
     * The account's own balance plus its sub-accounts' balances.
     */
    public function groupBalance(): float
    {
        return round($this->balance + $this->children->sum('balance'), 2);
    }

    /**
     * Check that $parentId can be this account's parent: owned by the same user,
     * one level deep only, and on the same asset/liability side.
     *
     * @throws InvalidArgumentException
     */
    public function assertValidParent(?int $parentId): void
    {
        if ($parentId === null) {
            return;
        }

        if ($this->exists && $parentId === $this->id) {
            throw new InvalidArgumentException('An account cannot be its own parent.');
        }

        $parent = Account::where('user_id', $this->user_id)->find($parentId);

        if (! $parent) {
            throw new InvalidArgumentException('Parent account not found or access denied.');
        }

        if ($parent->parent_id !== null || ($this->exists && $this->children()->exists())) {
            throw new InvalidArgumentException('Sub-accounts can only be one level deep.');
        }

        if ($parent->isLiability() !== $this->isLiability()) {
            throw new InvalidArgumentException('A sub-account must be on the same side (asset or liability) as its parent.');
        }
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }

    public function transfersFrom(): HasMany
    {
        return $this->hasMany(Transaction::class, 'from_account_id');
    }

    public function transfersTo(): HasMany
    {
        return $this->hasMany(Transaction::class, 'to_account_id');
    }

    public function statements(): HasMany
    {
        return $this->hasMany(Statement::class);
    }

    /**
     * How a transaction moves this account's stored balance, in cents.
     */
    public function effectInCents(Transaction $transaction): int
    {
        $amount = (int) $transaction->getRawOriginal('amount');

        $effect = match (true) {
            $transaction->type === TransactionType::Transfer && $transaction->to_account_id === $this->id => $amount,
            $transaction->type === TransactionType::Transfer && $transaction->from_account_id === $this->id => -$amount,
            $transaction->type === TransactionType::Income && $transaction->account_id === $this->id => $amount,
            $transaction->type === TransactionType::Expense && $transaction->account_id === $this->id => -$amount,
            default => 0,
        };

        return $this->isLiability() ? -$effect : $effect;
    }

    public function hasReconciledTransactions(): bool
    {
        return $this->allTransactions()->where('is_reconciled', true)->exists();
    }

    public function allTransactions()
    {
        return Transaction::query()
            ->where(function ($query) {
                $query->where('account_id', $this->id)
                    ->orWhere('from_account_id', $this->id)
                    ->orWhere('to_account_id', $this->id);
            });
    }

    public function updateBalance(): void
    {
        $this->balance = $this->balanceAsOf();
        $this->save();
    }

    /**
     * Replay the account's transactions on top of initial_balance, optionally only
     * those dated on or before $date. Liabilities store a positive outstanding
     * amount, so payments in reduce it and charges increase it.
     *
     * The date basis defaults to the account's statement_date_basis; under the
     * posting basis an entry without a posting_date counts on its transaction date.
     */
    public function balanceAsOf(?CarbonInterface $date = null, ?StatementDateBasis $basis = null): float
    {
        $basis ??= $this->statement_date_basis ?? StatementDateBasis::TransactionDate;

        $upTo = fn (HasMany $relation): HasMany => $date
            ? $relation->whereRaw($basis->column().' <= ?', [$date->toDateString()])
            : $relation;

        $income = $upTo($this->transactions())->where('type', TransactionType::Income)->sum('amount');
        $expenses = $upTo($this->transactions())->where('type', TransactionType::Expense)->sum('amount');
        $transfersOut = $upTo($this->transfersFrom())->where('type', TransactionType::Transfer)->sum('amount');
        $transfersIn = $upTo($this->transfersTo())->where('type', TransactionType::Transfer)->sum('amount');

        $netChange = $income - $expenses - $transfersOut + $transfersIn;

        if ($this->isLiability()) {
            $netChange = -$netChange;
        }

        return ($this->getRawOriginal('initial_balance') + $netChange) / 100;
    }

    protected function formattedBalance(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->currency.' '.number_format($this->balance, 2)
        );
    }

    public function isLoan(): bool
    {
        return $this->type === AccountType::Loan;
    }

    public function isLiability(): bool
    {
        return $this->type?->isLiability() ?? false;
    }

    protected function balanceLabel(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->isLiability() ? 'Outstanding' : 'Balance'
        );
    }

    public function hasSufficientBalance(float $amount): bool
    {
        // For loan accounts, spending increases the outstanding amount (more negative)
        // For regular accounts, check if balance is sufficient
        if ($this->type === AccountType::Loan) {
            // Loans can always go more negative (no credit limit check for now)
            return true;
        }

        return $this->balance >= $amount;
    }

    public function getBalanceWarningMessage(float $amount, TransactionType $transactionType): ?string
    {
        if ($transactionType === TransactionType::Income) {
            return null; // No warning needed for income
        }

        $currentBalance = $this->balance;
        $afterBalance = $currentBalance - $amount;

        if ($this->type === AccountType::Loan) {
            $currentOutstanding = abs($currentBalance);
            $newOutstanding = abs($afterBalance);

            return "Current outstanding: {$this->currency} ".number_format($currentOutstanding, 2).
                   " → New outstanding: {$this->currency} ".number_format($newOutstanding, 2);
        }

        $balanceText = "Current balance: {$this->currency} ".number_format($currentBalance, 2);

        if (! $this->hasSufficientBalance($amount)) {
            $shortage = $amount - $currentBalance;

            return "⚠️ Insufficient funds! {$balanceText} (Short by {$this->currency} ".number_format($shortage, 2).')';
        }

        return $balanceText." → After transaction: {$this->currency} ".number_format($afterBalance, 2);
    }
}

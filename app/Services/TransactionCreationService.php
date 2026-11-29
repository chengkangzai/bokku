<?php

namespace App\Services;

use App\Enums\TransactionType;
use App\Models\Account;
use App\Models\Category;
use App\Models\Payee;
use App\Models\Transaction;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

class TransactionCreationService
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public static function rules(string $prefix = ''): array
    {
        return [
            "{$prefix}type" => ['required', 'string', Rule::enum(TransactionType::class)],
            "{$prefix}amount" => ['required', 'numeric', 'min:0.01'],
            "{$prefix}description" => ['required', 'string', 'max:255'],
            "{$prefix}date" => ['required', 'date'],
            "{$prefix}posting_date" => ['nullable', 'date'],
            "{$prefix}original_amount" => ['nullable', 'numeric', 'min:0'],
            "{$prefix}original_currency" => ['nullable', 'string', 'size:3'],
            "{$prefix}account_id" => ['nullable', 'integer'],
            "{$prefix}from_account_id" => ['nullable', 'integer'],
            "{$prefix}to_account_id" => ['nullable', 'integer'],
            "{$prefix}category_id" => ['nullable', 'integer'],
            "{$prefix}payee_id" => ['nullable', 'integer'],
            "{$prefix}reference" => ['nullable', 'string', 'max:255'],
            "{$prefix}notes" => ['nullable', 'string'],
            "{$prefix}is_reconciled" => ['nullable', 'boolean'],
            "{$prefix}tags" => ['nullable', 'array'],
            "{$prefix}tags.*" => ['string', 'max:255'],
            "{$prefix}allow_duplicate" => ['nullable', 'boolean'],
            "{$prefix}refund_of_id" => ['nullable', 'integer'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws InvalidArgumentException
     */
    public function create(User $user, array $data): Transaction
    {
        $type = TransactionType::from($data['type']);

        $accountIds = $type === TransactionType::Transfer
            ? $this->resolveTransferAccounts($user, $data)
            : $this->resolveSingleAccount($user, $data);

        $this->assertOwnsCategory($user, $data['category_id'] ?? null);
        $this->assertOwnsPayee($user, $data['payee_id'] ?? null);
        $this->assertValidRefundTarget($user, $data['refund_of_id'] ?? null);

        $transaction = Transaction::create([
            'user_id' => $user->id,
            'type' => $type,
            'amount' => $data['amount'],
            'description' => $data['description'],
            'date' => $data['date'],
            'posting_date' => $data['posting_date'] ?? null,
            'original_amount' => $data['original_amount'] ?? null,
            'original_currency' => isset($data['original_currency']) ? strtoupper($data['original_currency']) : null,
            'category_id' => $data['category_id'] ?? null,
            'payee_id' => $data['payee_id'] ?? null,
            'reference' => $data['reference'] ?? null,
            'notes' => $data['notes'] ?? null,
            'is_reconciled' => $data['is_reconciled'] ?? false,
            'refund_of_id' => $data['refund_of_id'] ?? null,
            ...$accountIds,
        ]);

        if (isset($data['tags'])) {
            $transaction->syncUserTags($data['tags']);
        }

        return $transaction;
    }

    /**
     * Existing transactions that look like the same entry: same amount on the same
     * account (or the same pair of accounts for a transfer) within 3 days. A refund
     * is never a duplicate of the charge it reverses.
     *
     * @param  array<string, mixed>  $data
     * @return Collection<int, Transaction>
     */
    public function possibleDuplicates(User $user, array $data): Collection
    {
        $accountIds = array_values(array_filter(
            ($data['type'] ?? null) === TransactionType::Transfer->value
                ? [$data['from_account_id'] ?? null, $data['to_account_id'] ?? null]
                : [$data['account_id'] ?? null]
        ));

        if ($accountIds === [] || ! isset($data['amount'], $data['date'])) {
            return new Collection;
        }

        $date = Carbon::parse($data['date']);

        return Transaction::where('user_id', $user->id)
            ->where('amount', (int) round($data['amount'] * 100))
            ->whereBetween('date', [$date->copy()->subDays(3)->startOfDay(), $date->copy()->addDays(3)->endOfDay()])
            ->where(function ($query) use ($accountIds) {
                foreach ($accountIds as $accountId) {
                    $query->where(fn ($match) => $match->where('account_id', $accountId)
                        ->orWhere('from_account_id', $accountId)
                        ->orWhere('to_account_id', $accountId));
                }
            })
            ->when($data['refund_of_id'] ?? null, fn ($query, int $refundOfId) => $query->whereKeyNot($refundOfId))
            ->orderBy('date')
            ->get();
    }

    /**
     * @param  Collection<int, Transaction>  $duplicates
     */
    public function describeDuplicates(Collection $duplicates): string
    {
        return $duplicates
            ->map(fn (Transaction $transaction): string => sprintf(
                '#%d %s %s "%s"',
                $transaction->id,
                $transaction->date->toDateString(),
                number_format($transaction->amount, 2),
                $transaction->description,
            ))
            ->implode('; ');
    }

    /**
     * @return array<string, mixed>
     */
    public function summarize(Transaction $transaction): array
    {
        return [
            'id' => $transaction->id,
            'type' => $transaction->type->value,
            'amount' => $transaction->amount,
            'formatted_amount' => $transaction->formatted_amount,
            'description' => $transaction->description,
            'date' => $transaction->date->toDateString(),
            'posting_date' => $transaction->posting_date?->toDateString(),
            'original_amount' => $transaction->original_amount,
            'original_currency' => $transaction->original_currency,
            'is_reconciled' => $transaction->is_reconciled,
            'tags' => $transaction->getUserTags()->pluck('name')->toArray(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{account_id: int, from_account_id: int, to_account_id: int}
     */
    private function resolveTransferAccounts(User $user, array $data): array
    {
        if (! isset($data['from_account_id']) || ! isset($data['to_account_id'])) {
            throw new InvalidArgumentException('Transfer transactions require both from_account_id and to_account_id.');
        }

        $fromAccount = Account::where('user_id', $user->id)->find($data['from_account_id']);
        $toAccount = Account::where('user_id', $user->id)->find($data['to_account_id']);

        if (! $fromAccount || ! $toAccount) {
            throw new InvalidArgumentException('One or both accounts not found or access denied.');
        }

        if ($fromAccount->id === $toAccount->id) {
            throw new InvalidArgumentException('Cannot transfer to the same account.');
        }

        return [
            'account_id' => $fromAccount->id,
            'from_account_id' => $fromAccount->id,
            'to_account_id' => $toAccount->id,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{account_id: int, from_account_id: null, to_account_id: null}
     */
    private function resolveSingleAccount(User $user, array $data): array
    {
        if (! isset($data['account_id'])) {
            throw new InvalidArgumentException('Income and expense transactions require an account_id.');
        }

        $account = Account::where('user_id', $user->id)->find($data['account_id']);

        if (! $account) {
            throw new InvalidArgumentException('Account not found or access denied.');
        }

        return [
            'account_id' => $account->id,
            'from_account_id' => null,
            'to_account_id' => null,
        ];
    }

    public function assertOwnsCategory(User $user, ?int $categoryId): void
    {
        if ($categoryId === null) {
            return;
        }

        if (! Category::where('user_id', $user->id)->whereKey($categoryId)->exists()) {
            throw new InvalidArgumentException('Category not found or access denied.');
        }
    }

    /**
     * @throws InvalidArgumentException
     */
    public function assertValidRefundTarget(User $user, ?int $refundOfId, ?int $transactionId = null): void
    {
        if ($refundOfId === null) {
            return;
        }

        if ($refundOfId === $transactionId) {
            throw new InvalidArgumentException('A transaction cannot be a refund of itself.');
        }

        if (! Transaction::where('user_id', $user->id)->whereKey($refundOfId)->exists()) {
            throw new InvalidArgumentException('The original transaction (refund_of_id) was not found or access denied.');
        }
    }

    public function assertOwnsPayee(User $user, ?int $payeeId): void
    {
        if ($payeeId === null) {
            return;
        }

        if (! Payee::where('user_id', $user->id)->whereKey($payeeId)->exists()) {
            throw new InvalidArgumentException('Payee not found or access denied.');
        }
    }
}

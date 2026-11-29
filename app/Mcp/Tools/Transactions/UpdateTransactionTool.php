<?php

namespace App\Mcp\Tools\Transactions;

use App\Enums\TransactionType;
use App\Exceptions\ReconciledTransactionLocked;
use App\Models\Account;
use App\Models\Transaction;
use App\Services\TransactionCreationService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;

class UpdateTransactionTool extends Tool
{
    protected string $description = 'Update an existing transaction.';

    public function __construct(private TransactionCreationService $creationService) {}

    public function handle(Request $request): Response|ResponseFactory
    {
        $validated = $request->validate([
            'id' => ['required', 'integer'],
            'type' => ['nullable', 'string', Rule::enum(TransactionType::class)],
            'account_id' => ['nullable', 'integer'],
            'from_account_id' => ['nullable', 'integer'],
            'to_account_id' => ['nullable', 'integer'],
            'amount' => ['nullable', 'numeric', 'min:0.01'],
            'description' => ['nullable', 'string', 'max:255'],
            'date' => ['nullable', 'date'],
            'posting_date' => ['nullable', 'date'],
            'original_amount' => ['nullable', 'numeric', 'min:0'],
            'original_currency' => ['nullable', 'string', 'size:3'],
            'category_id' => ['nullable', 'integer'],
            'payee_id' => ['nullable', 'integer'],
            'reference' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string'],
            'is_reconciled' => ['nullable', 'boolean'],
            'tags' => ['nullable', 'array'],
            'tags.*' => ['string', 'max:255'],
            'force' => ['nullable', 'boolean'],
            'refund_of_id' => ['nullable', 'integer'],
        ], [
            'id.required' => 'Please specify the transaction ID to update.',
        ]);

        $transaction = Transaction::where('user_id', $request->user()->id)
            ->find($validated['id']);

        if (! $transaction) {
            return Response::error('Transaction not found or access denied.');
        }

        $updates = [];

        if (isset($validated['type'])) {
            $updates['type'] = $validated['type'];
        }

        try {
            $updates = [...$updates, ...$this->resolveAccounts($request, $transaction, $validated)];

            if (array_key_exists('refund_of_id', $validated)) {
                $this->creationService->assertValidRefundTarget($request->user(), $validated['refund_of_id'], $transaction->id);
                $updates['refund_of_id'] = $validated['refund_of_id'];
            }
        } catch (InvalidArgumentException $exception) {
            return Response::error($exception->getMessage());
        }

        if (isset($validated['amount'])) {
            $updates['amount'] = $validated['amount'];
        }

        if (isset($validated['description'])) {
            $updates['description'] = $validated['description'];
        }

        if (isset($validated['date'])) {
            $updates['date'] = $validated['date'];
        }

        foreach (['posting_date', 'original_amount'] as $field) {
            if (array_key_exists($field, $validated)) {
                $updates[$field] = $validated[$field];
            }
        }

        if (array_key_exists('original_currency', $validated)) {
            $updates['original_currency'] = $validated['original_currency'] ? strtoupper($validated['original_currency']) : null;
        }

        if (array_key_exists('category_id', $validated)) {
            $updates['category_id'] = $validated['category_id'];
        }

        if (array_key_exists('payee_id', $validated)) {
            $updates['payee_id'] = $validated['payee_id'];
        }

        if (array_key_exists('reference', $validated)) {
            $updates['reference'] = $validated['reference'];
        }

        if (array_key_exists('notes', $validated)) {
            $updates['notes'] = $validated['notes'];
        }

        if (isset($validated['is_reconciled'])) {
            $updates['is_reconciled'] = $validated['is_reconciled'];
        }

        if ($validated['force'] ?? false) {
            $transaction->withoutReconciliationLock();
        }

        try {
            $transaction->update($updates);
        } catch (ReconciledTransactionLocked $exception) {
            return Response::error($exception->getMessage());
        }

        if (isset($validated['tags'])) {
            $transaction->syncUserTags($validated['tags']);
        }

        return Response::structured([
            'message' => 'Transaction updated successfully.',
            'transaction' => [
                'id' => $transaction->id,
                'type' => $transaction->type->value,
                'amount' => $transaction->amount,
                'formatted_amount' => $transaction->formatted_amount,
                'description' => $transaction->description,
                'date' => $transaction->date->toDateString(),
                'is_reconciled' => $transaction->is_reconciled,
                'tags' => $transaction->getUserTags()->pluck('name')->toArray(),
            ],
        ]);
    }

    /**
     * Work out the account columns after the update, keeping account_id equal to
     * from_account_id for transfers and clearing the transfer columns otherwise.
     *
     * @param  array<string, mixed>  $validated
     * @return array{account_id?: int, from_account_id?: ?int, to_account_id?: ?int}
     */
    private function resolveAccounts(Request $request, Transaction $transaction, array $validated): array
    {
        $touchesAccounts = collect(['type', 'account_id', 'from_account_id', 'to_account_id'])
            ->contains(fn (string $key): bool => isset($validated[$key]));

        if (! $touchesAccounts) {
            return [];
        }

        $type = isset($validated['type']) ? TransactionType::from($validated['type']) : $transaction->type;

        if ($type === TransactionType::Transfer) {
            $fromId = $validated['from_account_id'] ?? $validated['account_id'] ?? $transaction->from_account_id ?? $transaction->account_id;
            $toId = $validated['to_account_id'] ?? $transaction->to_account_id;

            if (! $fromId || ! $toId) {
                throw new InvalidArgumentException('Transfer transactions require both from_account_id and to_account_id.');
            }

            if ($fromId === $toId) {
                throw new InvalidArgumentException('A transfer needs two different accounts.');
            }

            $this->assertOwnsAccounts($request, [$fromId, $toId]);

            return ['account_id' => $fromId, 'from_account_id' => $fromId, 'to_account_id' => $toId];
        }

        $accountId = $validated['account_id'] ?? $transaction->account_id;

        $this->assertOwnsAccounts($request, [$accountId]);

        return ['account_id' => $accountId, 'from_account_id' => null, 'to_account_id' => null];
    }

    /**
     * @param  array<int, int>  $accountIds
     */
    private function assertOwnsAccounts(Request $request, array $accountIds): void
    {
        $owned = Account::where('user_id', $request->user()->id)
            ->whereIn('id', $accountIds)
            ->count();

        if ($owned !== count(array_unique($accountIds))) {
            throw new InvalidArgumentException('Account not found or access denied.');
        }
    }

    /**
     * @return array<string, JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()
                ->description('The transaction ID to update')
                ->required(),
            'type' => $schema->string()
                ->enum(['income', 'expense', 'transfer'])
                ->description('The new transaction type'),
            'account_id' => $schema->integer()
                ->description('Move an income or expense to this account'),
            'from_account_id' => $schema->integer()
                ->description('For transfers: the new source account'),
            'to_account_id' => $schema->integer()
                ->description('For transfers: the new destination account'),
            'amount' => $schema->number()
                ->description('The new amount in decimal format'),
            'description' => $schema->string()
                ->description('The new description'),
            'date' => $schema->string()
                ->description('The new date (YYYY-MM-DD)'),
            'posting_date' => $schema->string()
                ->description('The date the bank posted it (YYYY-MM-DD), if different from the transaction date'),
            'original_amount' => $schema->number()
                ->description('The amount in the original foreign currency'),
            'original_currency' => $schema->string()
                ->description('ISO 4217 code of the original currency (e.g., USD, CNY)'),
            'category_id' => $schema->integer()
                ->description('The new category ID'),
            'payee_id' => $schema->integer()
                ->description('The new payee ID'),
            'reference' => $schema->string()
                ->description('The new reference number'),
            'notes' => $schema->string()
                ->description('New notes'),
            'is_reconciled' => $schema->boolean()
                ->description('Whether the transaction is reconciled'),
            'tags' => $schema->array()
                ->description('Optional array of tag names to sync with the transaction (replaces existing tags)'),
            'refund_of_id' => $schema->integer()
                ->description('Mark this as a refund of another transaction (null to unlink)'),
            'force' => $schema->boolean()
                ->description('Required to change type, amount, dates or accounts of a reconciled transaction'),
        ];
    }
}

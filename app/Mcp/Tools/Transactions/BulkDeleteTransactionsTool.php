<?php

namespace App\Mcp\Tools\Transactions;

use App\Models\Transaction;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive]
class BulkDeleteTransactionsTool extends Tool
{
    public const int MAX_BATCH_SIZE = 200;

    protected string $description = 'Delete many transactions at once, rebalancing their accounts. All-or-nothing: if any ID is not yours, or any entry is reconciled and force is not set, nothing is deleted. Returns every deleted entry so it can be recreated if needed.';

    public function handle(Request $request): Response|ResponseFactory
    {
        $validated = $request->validate([
            'transaction_ids' => ['required', 'array', 'min:1', 'max:'.self::MAX_BATCH_SIZE],
            'transaction_ids.*' => ['integer'],
            'force' => ['nullable', 'boolean'],
        ]);

        $ids = array_values(array_unique($validated['transaction_ids']));
        $transactions = Transaction::where('user_id', $request->user()->id)
            ->whereKey($ids)
            ->with(['account', 'fromAccount', 'toAccount', 'category', 'payee', 'tags'])
            ->orderBy('id')
            ->get();

        $missing = array_diff($ids, $transactions->modelKeys());

        if ($missing !== []) {
            return Response::error('Transactions not found or access denied: '.implode(', ', $missing).'. Nothing was deleted.');
        }

        $force = $validated['force'] ?? false;
        $reconciled = $transactions->where('is_reconciled', true)->modelKeys();

        if ($reconciled !== [] && ! $force) {
            return Response::error('These transactions are reconciled: '.implode(', ', $reconciled).'. Nothing was deleted. Unreconcile them first, or pass force: true.');
        }

        $deleted = $transactions->map(fn (Transaction $transaction): array => [
            'id' => $transaction->id,
            'type' => $transaction->type->value,
            'amount' => $transaction->amount,
            'description' => $transaction->description,
            'date' => $transaction->date->toDateString(),
            'posting_date' => $transaction->posting_date?->toDateString(),
            'account_id' => $transaction->account_id,
            'from_account_id' => $transaction->from_account_id,
            'to_account_id' => $transaction->to_account_id,
            'category_id' => $transaction->category_id,
            'payee_id' => $transaction->payee_id,
            'reference' => $transaction->reference,
            'notes' => $transaction->notes,
            'is_reconciled' => $transaction->is_reconciled,
            'tags' => $transaction->getUserTags()->pluck('name')->all(),
        ])->all();

        DB::transaction(function () use ($transactions, $force) {
            $transactions->each(function (Transaction $transaction) use ($force) {
                if ($force) {
                    $transaction->withoutReconciliationLock();
                }

                $transaction->delete();
            });
        });

        return Response::structured([
            'message' => count($deleted).' transaction(s) deleted.',
            'count' => count($deleted),
            'deleted' => $deleted,
        ]);
    }

    /**
     * @return array<string, JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'transaction_ids' => $schema->array($schema->integer())
                ->description('IDs of the transactions to delete (max '.self::MAX_BATCH_SIZE.')')
                ->required(),
            'force' => $schema->boolean()
                ->description('Required when any of them is reconciled')
                ->default(false),
        ];
    }
}

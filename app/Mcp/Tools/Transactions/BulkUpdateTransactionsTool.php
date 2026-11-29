<?php

namespace App\Mcp\Tools\Transactions;

use App\Models\Transaction;
use App\Services\TransactionCreationService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;

class BulkUpdateTransactionsTool extends Tool
{
    public const int MAX_BATCH_SIZE = 200;

    protected string $description = 'Update the category, payee, notes or tags of many transactions at once. All-or-nothing: if any ID is not yours, nothing changes. Amounts, dates and accounts are changed one at a time with update-transaction-tool.';

    public function __construct(private TransactionCreationService $creationService) {}

    public function handle(Request $request): Response|ResponseFactory
    {
        $validated = $request->validate([
            'transaction_ids' => ['required', 'array', 'min:1', 'max:'.self::MAX_BATCH_SIZE],
            'transaction_ids.*' => ['integer'],
            'category_id' => ['nullable', 'integer'],
            'payee_id' => ['nullable', 'integer'],
            'notes' => ['nullable', 'string'],
            'add_tags' => ['nullable', 'array'],
            'add_tags.*' => ['string', 'max:255'],
            'remove_tags' => ['nullable', 'array'],
            'remove_tags.*' => ['string', 'max:255'],
        ]);

        $user = $request->user();
        $ids = array_values(array_unique($validated['transaction_ids']));
        $transactions = Transaction::where('user_id', $user->id)->whereKey($ids)->get();

        $missing = array_diff($ids, $transactions->modelKeys());

        if ($missing !== []) {
            return Response::error('Transactions not found or access denied: '.implode(', ', $missing).'. Nothing was changed.');
        }

        try {
            $this->creationService->assertOwnsCategory($user, $validated['category_id'] ?? null);
            $this->creationService->assertOwnsPayee($user, $validated['payee_id'] ?? null);
        } catch (InvalidArgumentException $exception) {
            return Response::error($exception->getMessage());
        }

        $updates = collect($validated)->only(['category_id', 'payee_id', 'notes'])->all();

        DB::transaction(function () use ($transactions, $updates, $validated) {
            $transactions->each(function (Transaction $transaction) use ($updates, $validated) {
                if ($updates !== []) {
                    $transaction->update($updates);
                }

                if (! empty($validated['add_tags'])) {
                    $transaction->attachUserTag($validated['add_tags']);
                }

                if (! empty($validated['remove_tags'])) {
                    $transaction->detachUserTag($validated['remove_tags']);
                }
            });
        });

        return Response::structured([
            'message' => "{$transactions->count()} transaction(s) updated.",
            'count' => $transactions->count(),
            'transaction_ids' => $transactions->modelKeys(),
        ]);
    }

    /**
     * @return array<string, JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'transaction_ids' => $schema->array($schema->integer())
                ->description('IDs of the transactions to update (max '.self::MAX_BATCH_SIZE.')')
                ->required(),
            'category_id' => $schema->integer()
                ->description('Set this category on every transaction (null clears it)'),
            'payee_id' => $schema->integer()
                ->description('Set this payee on every transaction (null clears it)'),
            'notes' => $schema->string()
                ->description('Replace the notes on every transaction'),
            'add_tags' => $schema->array($schema->string())
                ->description('Tag names to add'),
            'remove_tags' => $schema->array($schema->string())
                ->description('Tag names to remove'),
        ];
    }
}

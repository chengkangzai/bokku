<?php

namespace App\Mcp\Tools\Transactions;

use App\Services\TransactionCreationService;
use Carbon\Carbon;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;

class BulkCreateTransactionsTool extends Tool
{
    public const int MAX_BATCH_SIZE = 100;

    protected string $description = 'Create multiple transactions in one call (income, expense, or transfer). All-or-nothing: if any item is invalid, nothing is created and the error names the failing item index. Max 100 items per call.';

    public function __construct(private TransactionCreationService $creationService) {}

    public function handle(Request $request): Response|ResponseFactory
    {
        $validated = $request->validate([
            'transactions' => ['required', 'array', 'min:1', 'max:'.self::MAX_BATCH_SIZE],
            ...TransactionCreationService::rules('transactions.*.'),
        ], [
            'transactions.required' => 'Please provide an array of transactions to create.',
            'transactions.min' => 'Please provide at least one transaction.',
            'transactions.max' => 'You can create at most '.self::MAX_BATCH_SIZE.' transactions per call.',
        ]);

        $user = $request->user();

        $duplicates = collect($validated['transactions'])
            ->reject(fn (array $item): bool => $item['allow_duplicate'] ?? false)
            ->map(fn (array $item): Collection => $this->creationService->possibleDuplicates($user, $item))
            ->filter(fn (Collection $matches): bool => $matches->isNotEmpty());

        if ($duplicates->isNotEmpty()) {
            $details = $duplicates
                ->map(fn (Collection $matches, int $index): string => "Item {$index} may duplicate {$this->creationService->describeDuplicates($matches)}")
                ->implode('. ');

            return Response::error("{$details}. No transactions were created. Set allow_duplicate: true on items that really are separate.");
        }

        try {
            $created = DB::transaction(function () use ($user, $validated): array {
                $results = [];

                foreach ($validated['transactions'] as $index => $item) {
                    try {
                        $transaction = $this->creationService->create($user, $item);
                    } catch (InvalidArgumentException $exception) {
                        throw new InvalidArgumentException("Item {$index}: {$exception->getMessage()}", previous: $exception);
                    }

                    $results[] = ['index' => $index, ...$this->creationService->summarize($transaction)];
                }

                return $results;
            });
        } catch (InvalidArgumentException $exception) {
            return Response::error("{$exception->getMessage()} No transactions were created.");
        }

        $count = count($created);
        $warnings = $this->batchTwins($validated['transactions']);

        return Response::structured([
            'message' => "{$count} transaction(s) created successfully.".($warnings === [] ? '' : ' Some items in this batch look identical; see warnings.'),
            'count' => $count,
            'transactions' => $created,
            'warnings' => $warnings,
        ]);
    }

    /**
     * Groups of items in the batch with the same type, accounts, amount and date.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array{indexes: array<int, int>, message: string}>
     */
    private function batchTwins(array $items): array
    {
        return collect($items)
            ->map(fn (array $item, int $index): array => ['index' => $index, 'key' => implode('|', [
                $item['type'], $item['account_id'] ?? '', $item['from_account_id'] ?? '', $item['to_account_id'] ?? '',
                (int) round($item['amount'] * 100), Carbon::parse($item['date'])->toDateString(),
            ])])
            ->groupBy('key')
            ->filter(fn ($group): bool => $group->count() > 1)
            ->map(fn ($group): array => [
                'indexes' => $group->pluck('index')->all(),
                'message' => 'Items '.$group->pluck('index')->implode(', ').' have the same account, amount and date. Created anyway; check they are separate transactions.',
            ])
            ->values()
            ->all();
    }

    /**
     * @return array<string, JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'transactions' => $schema->array(
                $schema->object(CreateTransactionTool::transactionSchema($schema))
            )
                ->description('Array of transactions to create. Each item accepts the same fields as create-transaction-tool.')
                ->min(1)
                ->max(self::MAX_BATCH_SIZE)
                ->required(),
        ];
    }
}

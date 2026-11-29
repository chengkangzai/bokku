<?php

namespace App\Mcp\Tools\Transactions;

use App\Enums\TransactionType;
use App\Models\Transaction;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class ListTransactionsTool extends Tool
{
    protected string $description = 'List transactions with optional filtering by account, date range, type, and pagination.';

    public function handle(Request $request): Response|ResponseFactory
    {
        $validated = $request->validate([
            'account_id' => ['nullable', 'integer'],
            'category_id' => ['nullable', 'integer'],
            'type' => ['nullable', 'string', Rule::enum(TransactionType::class)],
            'from_date' => ['nullable', 'date'],
            'to_date' => ['nullable', 'date'],
            'is_reconciled' => ['nullable', 'boolean'],
            'search' => ['nullable', 'string', 'max:100'],
            'amount' => ['nullable', 'numeric', 'min:0'],
            'amount_tolerance' => ['nullable', 'numeric', 'min:0'],
            'tags' => ['nullable', 'array'],
            'tags.*' => ['string'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $query = Transaction::where('user_id', $request->user()->id)
            ->with(['account', 'fromAccount', 'toAccount', 'category', 'payee', 'tags'])
            ->orderByDesc('date')
            ->orderByDesc('id');

        if (isset($validated['account_id'])) {
            $accountId = $validated['account_id'];
            $query->where(fn ($q) => $q->where('account_id', $accountId)
                ->orWhere('from_account_id', $accountId)
                ->orWhere('to_account_id', $accountId));
        }

        if (isset($validated['category_id'])) {
            $query->where('category_id', $validated['category_id']);
        }

        if (isset($validated['type'])) {
            $query->where('type', $validated['type']);
        }

        if (isset($validated['from_date'])) {
            $query->whereDate('date', '>=', $validated['from_date']);
        }

        if (isset($validated['to_date'])) {
            $query->whereDate('date', '<=', $validated['to_date']);
        }

        if (isset($validated['is_reconciled'])) {
            $query->where('is_reconciled', $validated['is_reconciled']);
        }

        if (isset($validated['search'])) {
            $search = $validated['search'];
            $query->where(function ($q) use ($search) {
                $q->where('description', 'like', "%{$search}%")
                    ->orWhere('notes', 'like', "%{$search}%")
                    ->orWhere('reference', 'like', "%{$search}%");
            });
        }

        if (isset($validated['amount'])) {
            $cents = (int) round($validated['amount'] * 100);
            $toleranceCents = (int) round(($validated['amount_tolerance'] ?? 0) * 100);
            $query->whereBetween('amount', [$cents - $toleranceCents, $cents + $toleranceCents]);
        }

        if (isset($validated['tags'])) {
            $query->withAnyUserTags($validated['tags'], $request->user()->id);
        }

        $perPage = $validated['per_page'] ?? 20;
        $page = $validated['page'] ?? 1;

        $transactions = $query->paginate($perPage, ['*'], 'page', $page);

        return Response::structured([
            'transactions' => collect($transactions->items())->map(fn (Transaction $transaction) => [
                'id' => $transaction->id,
                'type' => $transaction->type->value,
                'amount' => $transaction->amount,
                'formatted_amount' => $transaction->formatted_amount,
                'description' => $transaction->description,
                'date' => $transaction->date->toDateString(),
                'posting_date' => $transaction->posting_date?->toDateString(),
                'account' => $transaction->account?->name,
                'from_account' => $transaction->fromAccount?->name,
                'to_account' => $transaction->toAccount?->name,
                'category' => $transaction->category?->name,
                'payee' => $transaction->payee?->name,
                'notes' => $transaction->notes,
                'is_reconciled' => $transaction->is_reconciled,
                'tags' => $transaction->getUserTags()->pluck('name')->toArray(),
            ])->toArray(),
            'pagination' => [
                'current_page' => $transactions->currentPage(),
                'per_page' => $transactions->perPage(),
                'total' => $transactions->total(),
                'last_page' => $transactions->lastPage(),
            ],
        ]);
    }

    /**
     * @return array<string, JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'account_id' => $schema->integer()
                ->description('Filter by account ID (matches the account, or the source or destination of a transfer)'),
            'category_id' => $schema->integer()
                ->description('Filter by category ID'),
            'type' => $schema->string()
                ->enum(['income', 'expense', 'transfer'])
                ->description('Filter by transaction type'),
            'from_date' => $schema->string()
                ->description('Filter transactions from this date (YYYY-MM-DD)'),
            'to_date' => $schema->string()
                ->description('Filter transactions until this date (YYYY-MM-DD)'),
            'is_reconciled' => $schema->boolean()
                ->description('Filter by reconciliation status'),
            'search' => $schema->string()
                ->description('Search in description, notes, and reference'),
            'amount' => $schema->number()
                ->description('Filter by amount in decimal format (e.g., 2342 or 23.42)'),
            'amount_tolerance' => $schema->number()
                ->description('Match amounts within ± this value of amount (e.g., 0.50)'),
            'tags' => $schema->array()
                ->description('Filter by any of these tag names (OR logic)'),
            'per_page' => $schema->integer()
                ->description('Number of transactions per page (default: 20, max: 100)')
                ->default(20),
            'page' => $schema->integer()
                ->description('Page number for pagination')
                ->default(1),
        ];
    }
}

<?php

namespace App\Mcp\Tools\Transactions;

use App\Models\Account;
use App\Models\Transaction;
use App\Services\StatementReconciliationService;
use Carbon\Carbon;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use InvalidArgumentException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;

class ReconcileStatementTool extends Tool
{
    protected string $description = 'Reconcile an account against a bank or card statement. Checks that Bokku\'s balance at the closing date equals the statement closing balance and, when an earlier statement exists, that its closing balance plus the listed entries equals it too. Only when every check passes does it record the statement and mark the entries reconciled, which locks their amounts, dates and accounts. On a mismatch it reports the gap and the unreconciled entries up to the closing date. Use dry_run to check without saving.';

    public function __construct(private StatementReconciliationService $service) {}

    public function handle(Request $request): Response|ResponseFactory
    {
        $validated = $request->validate([
            'account_id' => ['required', 'integer'],
            'closing_date' => ['required', 'date_format:Y-m-d'],
            'closing_balance' => ['required', 'numeric'],
            'transaction_ids' => ['nullable', 'array'],
            'transaction_ids.*' => ['integer'],
            'reference' => ['nullable', 'string', 'max:255'],
            'dry_run' => ['nullable', 'boolean'],
        ]);

        $account = Account::where('user_id', $request->user()->id)->find($validated['account_id']);

        if (! $account) {
            return Response::error('Account not found or access denied.');
        }

        try {
            $result = $this->service->reconcile(
                $account,
                Carbon::parse($validated['closing_date']),
                (float) $validated['closing_balance'],
                $validated['transaction_ids'] ?? null,
                $validated['reference'] ?? null,
                $validated['dry_run'] ?? false,
            );
        } catch (InvalidArgumentException $exception) {
            return Response::error($exception->getMessage());
        }

        $summarize = fn (Transaction $transaction): array => [
            'id' => $transaction->id,
            'date' => $transaction->date->toDateString(),
            'posting_date' => $transaction->posting_date?->toDateString(),
            'type' => $transaction->type->value,
            'description' => $transaction->description,
            'amount' => $transaction->amount,
            'effect' => $account->effectInCents($transaction) / 100,
        ];

        return Response::structured([
            'message' => match (true) {
                $result['reconciled'] => "Statement recorded and {$result['transactions']->count()} transaction(s) reconciled.",
                $result['would_reconcile'] => 'Dry run: every check passed. Run again without dry_run to save.',
                default => 'Not reconciled: the statement does not match. See checks and unlisted_unreconciled.',
            },
            'reconciled' => $result['reconciled'],
            'would_reconcile' => $result['would_reconcile'],
            'statement_id' => $result['statement']?->id,
            'reconciled_count' => $result['reconciled'] ? $result['transactions']->count() : 0,
            'checks' => $result['checks'],
            'transactions' => $result['transactions']->map($summarize)->values()->all(),
            'unlisted_unreconciled' => $result['unlisted_unreconciled']->map($summarize)->values()->all(),
        ]);
    }

    /**
     * @return array<string, JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'account_id' => $schema->integer()
                ->description('The account the statement is for')
                ->required(),
            'closing_date' => $schema->string()
                ->description('Statement closing date (YYYY-MM-DD). Uses the account\'s statement_date_basis.')
                ->required(),
            'closing_balance' => $schema->number()
                ->description('Closing balance on the statement (for cards and loans, the amount outstanding)')
                ->required(),
            'transaction_ids' => $schema->array($schema->integer())
                ->description('Entries on this statement. Defaults to every unreconciled entry up to the closing date.'),
            'reference' => $schema->string()
                ->description('Statement reference, e.g. "HLB Sep 2026"'),
            'dry_run' => $schema->boolean()
                ->description('Only run the checks; save nothing')
                ->default(false),
        ];
    }
}

<?php

namespace App\Mcp\Tools\Accounts;

use App\Enums\StatementDateBasis;
use App\Models\Account;
use Carbon\Carbon;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class GetAccountTool extends Tool
{
    protected string $description = 'Get details of a specific account by ID.';

    public function handle(Request $request): Response|ResponseFactory
    {
        $validated = $request->validate([
            'id' => ['required', 'integer'],
            'as_of' => ['nullable', 'date_format:Y-m-d'],
            'date_basis' => ['nullable', 'string', Rule::enum(StatementDateBasis::class)],
        ], [
            'id.required' => 'Please specify the account ID.',
        ]);

        $account = Account::where('user_id', $request->user()->id)
            ->find($validated['id']);

        if (! $account) {
            return Response::error('Account not found or access denied.');
        }

        $balanceAsOf = isset($validated['as_of'])
            ? ['balance_as_of' => [
                'date' => $validated['as_of'],
                'balance' => $account->balanceAsOf(
                    Carbon::parse($validated['as_of']),
                    isset($validated['date_basis']) ? StatementDateBasis::from($validated['date_basis']) : null,
                ),
            ]]
            : [];

        return Response::structured([
            'account' => [
                'id' => $account->id,
                'name' => $account->name,
                'type' => $account->type->value,
                'balance' => $account->balance,
                'formatted_balance' => $account->formatted_balance,
                'initial_balance' => $account->initial_balance,
                'currency' => $account->currency,
                'statement_date_basis' => $account->statement_date_basis->value,
                'account_number' => $account->account_number,
                'notes' => $account->notes,
                'is_active' => $account->is_active,
                'created_at' => $account->created_at->toIso8601String(),
                'updated_at' => $account->updated_at->toIso8601String(),
                'parent' => $account->parent ? ['id' => $account->parent->id, 'name' => $account->parent->name] : null,
                'children' => $account->children->map(fn (Account $child): array => [
                    'id' => $child->id,
                    'name' => $child->name,
                    'balance' => $child->balance,
                ])->all(),
                'group_balance' => $account->groupBalance(),
                ...$balanceAsOf,
            ],
        ]);
    }

    /**
     * @return array<string, JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()
                ->description('The account ID')
                ->required(),
            'as_of' => $schema->string()
                ->description('Also return the balance at the end of this day (YYYY-MM-DD), e.g. a statement closing date'),
            'date_basis' => $schema->string()
                ->enum(['transaction_date', 'posting_date'])
                ->description("Which date decides if an entry counts by as_of; defaults to the account's statement_date_basis"),
        ];
    }
}

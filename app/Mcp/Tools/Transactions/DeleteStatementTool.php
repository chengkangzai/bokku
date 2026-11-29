<?php

namespace App\Mcp\Tools\Transactions;

use App\Models\Statement;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive]
class DeleteStatementTool extends Tool
{
    protected string $description = 'Undo a reconciled statement: deletes the statement record and unreconciles all of its entries, so they can be corrected and the statement reconciled again.';

    public function handle(Request $request): Response|ResponseFactory
    {
        $validated = $request->validate([
            'id' => ['required', 'integer'],
        ]);

        $statement = Statement::where('user_id', $request->user()->id)->find($validated['id']);

        if (! $statement) {
            return Response::error('Statement not found or access denied.');
        }

        $count = $statement->transactions()->count();
        $statement->undo();

        return Response::structured([
            'message' => "Statement deleted and {$count} transaction(s) unreconciled.",
            'unreconciled_count' => $count,
        ]);
    }

    /**
     * @return array<string, JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()
                ->description('The statement ID (returned by reconcile-statement-tool as statement_id)')
                ->required(),
        ];
    }
}

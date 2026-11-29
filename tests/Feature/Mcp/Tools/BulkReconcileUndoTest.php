<?php

use App\Mcp\Servers\BokkuServer;
use App\Mcp\Tools\Transactions\BulkReconcileTool;
use App\Models\Account;
use App\Models\Transaction;
use App\Models\User;

it('returns what each entry looked like before, so a mistake can be undone', function () {
    $user = User::factory()->create();
    $account = Account::factory()->create(['user_id' => $user->id]);
    $toll = Transaction::factory()->expense()->withAmount(2.20)->create([
        'user_id' => $user->id, 'account_id' => $account->id, 'description' => 'PLUS toll', 'date' => '2026-10-03',
    ]);
    $already = Transaction::factory()->expense()->reconciled()->create(['user_id' => $user->id, 'account_id' => $account->id]);

    BokkuServer::actingAs($user)
        ->tool(BulkReconcileTool::class, ['transaction_ids' => [$toll->id, $already->id]])
        ->assertStructuredContent(fn ($json) => $json
            ->where('count', 2)
            ->where('changes.0.id', $toll->id)
            ->where('changes.0.description', 'PLUS toll')
            ->where('changes.0.amount', 2.2)
            ->where('changes.0.date', '2026-10-03')
            ->where('changes.0.was_reconciled', false)
            ->where('changes.0.is_reconciled', true)
            ->where('changes.1.was_reconciled', true)
            ->etc());
});

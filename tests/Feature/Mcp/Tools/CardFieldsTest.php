<?php

use App\Mcp\Servers\BokkuServer;
use App\Mcp\Tools\Accounts\GetAccountTool;
use App\Mcp\Tools\Accounts\UpdateAccountTool;
use App\Mcp\Tools\Transactions\CreateTransactionTool;
use App\Mcp\Tools\Transactions\GetTransactionTool;
use App\Mcp\Tools\Transactions\UpdateTransactionTool;
use App\Models\Account;
use App\Models\Transaction;
use App\Models\User;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->card = Account::factory()->creditCard()->create(['user_id' => $this->user->id, 'initial_balance' => 0]);
});

it('stores the posting date and the original foreign amount', function () {
    $response = BokkuServer::actingAs($this->user)->tool(CreateTransactionTool::class, [
        'type' => 'expense',
        'account_id' => $this->card->id,
        'amount' => 94.50,
        'description' => 'Anthropic',
        'date' => '2026-09-12',
        'posting_date' => '2026-09-14',
        'original_amount' => 20.00,
        'original_currency' => 'USD',
    ]);

    $response->assertOk();
    $transaction = Transaction::where('description', 'Anthropic')->sole();

    BokkuServer::actingAs($this->user)
        ->tool(GetTransactionTool::class, ['id' => $transaction->id])
        ->assertStructuredContent(fn ($json) => $json
            ->where('transaction.posting_date', '2026-09-14')
            ->where('transaction.original_amount', 20)
            ->where('transaction.original_currency', 'USD')
            ->etc());
});

it('updates the card fields', function () {
    $transaction = Transaction::factory()->expense()->create(['user_id' => $this->user->id, 'account_id' => $this->card->id, 'date' => '2026-09-12']);

    BokkuServer::actingAs($this->user)->tool(UpdateTransactionTool::class, [
        'id' => $transaction->id,
        'posting_date' => '2026-09-15',
        'original_amount' => 300,
        'original_currency' => 'CNY',
    ])->assertOk();

    expect($transaction->refresh())
        ->posting_date->toDateString()->toBe('2026-09-15')
        ->original_amount->toBe(300.0)
        ->original_currency->toBe('CNY');
});

it('uses the posting date for balances when the account cycles by posting date', function () {
    BokkuServer::actingAs($this->user)->tool(UpdateAccountTool::class, [
        'id' => $this->card->id,
        'statement_date_basis' => 'posting_date',
    ])->assertOk();

    Transaction::factory()->expense()->withAmount(100)->create(['user_id' => $this->user->id, 'account_id' => $this->card->id, 'date' => '2026-09-12', 'posting_date' => '2026-09-14']);
    Transaction::factory()->expense()->withAmount(40)->create(['user_id' => $this->user->id, 'account_id' => $this->card->id, 'date' => '2026-09-11']);

    BokkuServer::actingAs($this->user)
        ->tool(GetAccountTool::class, ['id' => $this->card->id, 'as_of' => '2026-09-13'])
        ->assertStructuredContent(fn ($json) => $json
            ->where('account.statement_date_basis', 'posting_date')
            ->where('account.balance_as_of.balance', 40)
            ->etc());
});

it('lets a single call override the account date basis', function () {
    Transaction::factory()->expense()->withAmount(100)->create(['user_id' => $this->user->id, 'account_id' => $this->card->id, 'date' => '2026-09-12', 'posting_date' => '2026-09-14']);

    BokkuServer::actingAs($this->user)
        ->tool(GetAccountTool::class, ['id' => $this->card->id, 'as_of' => '2026-09-13', 'date_basis' => 'posting_date'])
        ->assertStructuredContent(fn ($json) => $json->where('account.balance_as_of.balance', 0)->etc());

    BokkuServer::actingAs($this->user)
        ->tool(GetAccountTool::class, ['id' => $this->card->id, 'as_of' => '2026-09-13'])
        ->assertStructuredContent(fn ($json) => $json->where('account.balance_as_of.balance', 100)->etc());
});

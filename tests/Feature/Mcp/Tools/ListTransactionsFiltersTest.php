<?php

use App\Mcp\Servers\BokkuServer;
use App\Mcp\Tools\Transactions\ListTransactionsTool;
use App\Models\Account;
use App\Models\Payee;
use App\Models\Transaction;
use App\Models\User;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->savings = Account::factory()->create(['user_id' => $this->user->id, 'name' => 'GX Saving']);
    $this->current = Account::factory()->create(['user_id' => $this->user->id, 'name' => 'HLB Current']);
});

it('matches transfers into the filtered account, not only out of it', function () {
    Transaction::factory()->transfer()->create([
        'user_id' => $this->user->id,
        'account_id' => $this->current->id,
        'from_account_id' => $this->current->id,
        'to_account_id' => $this->savings->id,
        'description' => 'Move to GX',
    ]);

    BokkuServer::actingAs($this->user)
        ->tool(ListTransactionsTool::class, ['account_id' => $this->savings->id])
        ->assertOk()
        ->assertSee('Move to GX');
});

it('does not leak another users transfer into the same account id', function () {
    $stranger = User::factory()->create();
    Transaction::factory()->transfer()->create([
        'user_id' => $stranger->id,
        'to_account_id' => $this->savings->id,
        'description' => 'Stranger transfer',
    ]);

    BokkuServer::actingAs($this->user)
        ->tool(ListTransactionsTool::class, ['account_id' => $this->savings->id])
        ->assertOk()
        ->assertDontSee('Stranger transfer');
});

it('shows where a transfer went, plus payee and notes', function () {
    $payee = Payee::factory()->create(['user_id' => $this->user->id, 'name' => 'Mum']);
    Transaction::factory()->transfer()->create([
        'user_id' => $this->user->id,
        'account_id' => $this->current->id,
        'from_account_id' => $this->current->id,
        'to_account_id' => $this->savings->id,
        'payee_id' => $payee->id,
        'notes' => 'October relay',
    ]);

    BokkuServer::actingAs($this->user)
        ->tool(ListTransactionsTool::class)
        ->assertStructuredContent(fn ($json) => $json
            ->where('transactions.0.from_account', 'HLB Current')
            ->where('transactions.0.to_account', 'GX Saving')
            ->where('transactions.0.payee', 'Mum')
            ->where('transactions.0.notes', 'October relay')
            ->etc());
});

it('finds a transaction by exact amount', function () {
    Transaction::factory()->expense()->withAmount(2342.00)->create(['user_id' => $this->user->id, 'account_id' => $this->current->id, 'description' => 'Exact hit']);
    Transaction::factory()->expense()->withAmount(2342.50)->create(['user_id' => $this->user->id, 'account_id' => $this->current->id, 'description' => 'Near miss']);

    BokkuServer::actingAs($this->user)
        ->tool(ListTransactionsTool::class, ['amount' => 2342])
        ->assertOk()
        ->assertSee('Exact hit')
        ->assertDontSee('Near miss');
});

it('finds amounts within a tolerance', function () {
    Transaction::factory()->expense()->withAmount(99.40)->create(['user_id' => $this->user->id, 'account_id' => $this->current->id, 'description' => 'Low edge']);
    Transaction::factory()->expense()->withAmount(100.60)->create(['user_id' => $this->user->id, 'account_id' => $this->current->id, 'description' => 'High edge']);
    Transaction::factory()->expense()->withAmount(101.00)->create(['user_id' => $this->user->id, 'account_id' => $this->current->id, 'description' => 'Too far']);

    BokkuServer::actingAs($this->user)
        ->tool(ListTransactionsTool::class, ['amount' => 100, 'amount_tolerance' => 0.60])
        ->assertOk()
        ->assertSee(['Low edge', 'High edge'])
        ->assertDontSee('Too far');
});

it('includes the posting date in each row', function () {
    Transaction::factory()->expense()->create(['user_id' => $this->user->id, 'account_id' => $this->current->id, 'date' => '2026-09-12', 'posting_date' => '2026-09-14']);

    BokkuServer::actingAs($this->user)
        ->tool(ListTransactionsTool::class)
        ->assertStructuredContent(fn ($json) => $json->where('transactions.0.posting_date', '2026-09-14')->etc());
});

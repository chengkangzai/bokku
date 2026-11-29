<?php

use App\Mcp\Servers\BokkuServer;
use App\Mcp\Tools\Transactions\UpdateTransactionTool;
use App\Models\Account;
use App\Models\Transaction;
use App\Models\User;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->wrongCard = Account::factory()->create(['user_id' => $this->user->id, 'initial_balance' => 1000]);
    $this->rightCard = Account::factory()->create(['user_id' => $this->user->id, 'initial_balance' => 1000]);
});

it('moves an expense to another account and rebalances both', function () {
    $transaction = Transaction::factory()->expense()->withAmount(120)->create([
        'user_id' => $this->user->id,
        'account_id' => $this->wrongCard->id,
    ]);

    BokkuServer::actingAs($this->user)
        ->tool(UpdateTransactionTool::class, ['id' => $transaction->id, 'account_id' => $this->rightCard->id])
        ->assertOk();

    expect($transaction->refresh()->account_id)->toBe($this->rightCard->id)
        ->and($this->wrongCard->refresh()->balance)->toBe(1000.0)
        ->and($this->rightCard->refresh()->balance)->toBe(880.0);
});

it('redirects a misrouted transfer to the right destination', function () {
    $source = Account::factory()->create(['user_id' => $this->user->id, 'initial_balance' => 5000]);
    $transfer = Transaction::factory()->transfer()->withAmount(1000)->create([
        'user_id' => $this->user->id,
        'account_id' => $source->id,
        'from_account_id' => $source->id,
        'to_account_id' => $this->wrongCard->id,
    ]);

    BokkuServer::actingAs($this->user)
        ->tool(UpdateTransactionTool::class, ['id' => $transfer->id, 'to_account_id' => $this->rightCard->id])
        ->assertOk();

    expect($transfer->refresh()->to_account_id)->toBe($this->rightCard->id)
        ->and($source->refresh()->balance)->toBe(4000.0)
        ->and($this->wrongCard->refresh()->balance)->toBe(1000.0)
        ->and($this->rightCard->refresh()->balance)->toBe(2000.0);
});

it('refuses to move a transaction into another users account', function () {
    $stranger = Account::factory()->create();
    $transaction = Transaction::factory()->expense()->create([
        'user_id' => $this->user->id,
        'account_id' => $this->wrongCard->id,
    ]);

    BokkuServer::actingAs($this->user)
        ->tool(UpdateTransactionTool::class, ['id' => $transaction->id, 'account_id' => $stranger->id])
        ->assertHasErrors(['Account not found or access denied.']);

    expect($transaction->refresh()->account_id)->toBe($this->wrongCard->id);
});

it('turns an expense into a transfer between two accounts', function () {
    $transaction = Transaction::factory()->expense()->withAmount(200)->create([
        'user_id' => $this->user->id,
        'account_id' => $this->wrongCard->id,
    ]);

    BokkuServer::actingAs($this->user)
        ->tool(UpdateTransactionTool::class, [
            'id' => $transaction->id,
            'type' => 'transfer',
            'to_account_id' => $this->rightCard->id,
        ])
        ->assertOk();

    expect($this->wrongCard->refresh()->balance)->toBe(800.0)
        ->and($this->rightCard->refresh()->balance)->toBe(1200.0);
});

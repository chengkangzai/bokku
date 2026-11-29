<?php

use App\Mcp\Servers\BokkuServer;
use App\Mcp\Tools\Transactions\DeleteTransactionTool;
use App\Mcp\Tools\Transactions\UpdateTransactionTool;
use App\Models\Account;
use App\Models\Transaction;
use App\Models\User;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->account = Account::factory()->create(['user_id' => $this->user->id, 'initial_balance' => 1000]);
    $this->reconciled = Transaction::factory()->expense()->withAmount(50)->create([
        'user_id' => $this->user->id,
        'account_id' => $this->account->id,
        'date' => '2026-10-01',
        'is_reconciled' => true,
    ]);
});

it('rejects changing the amount of a reconciled transaction', function () {
    BokkuServer::actingAs($this->user)
        ->tool(UpdateTransactionTool::class, ['id' => $this->reconciled->id, 'amount' => 60])
        ->assertHasErrors();

    expect($this->reconciled->refresh()->amount)->toBe(50.0);
});

it('allows changing a reconciled transaction with force', function () {
    BokkuServer::actingAs($this->user)
        ->tool(UpdateTransactionTool::class, ['id' => $this->reconciled->id, 'amount' => 60, 'force' => true])
        ->assertOk();

    expect($this->reconciled->refresh()->amount)->toBe(60.0)
        ->and($this->account->refresh()->balance)->toBe(940.0);
});

it('still allows notes, category and tags on a reconciled transaction', function () {
    BokkuServer::actingAs($this->user)
        ->tool(UpdateTransactionTool::class, ['id' => $this->reconciled->id, 'notes' => 'Toll, PLUS highway', 'tags' => ['travel']])
        ->assertOk();

    expect($this->reconciled->refresh()->notes)->toBe('Toll, PLUS highway');
});

it('allows unreconciling, after which money fields can change', function () {
    BokkuServer::actingAs($this->user)
        ->tool(UpdateTransactionTool::class, ['id' => $this->reconciled->id, 'is_reconciled' => false])
        ->assertOk();

    BokkuServer::actingAs($this->user)
        ->tool(UpdateTransactionTool::class, ['id' => $this->reconciled->id, 'date' => '2026-10-02'])
        ->assertOk();

    expect($this->reconciled->refresh()->date->toDateString())->toBe('2026-10-02');
});

it('rejects deleting a reconciled transaction unless forced', function () {
    BokkuServer::actingAs($this->user)
        ->tool(DeleteTransactionTool::class, ['id' => $this->reconciled->id])
        ->assertHasErrors();

    expect(Transaction::find($this->reconciled->id))->not->toBeNull();

    BokkuServer::actingAs($this->user)
        ->tool(DeleteTransactionTool::class, ['id' => $this->reconciled->id, 'force' => true])
        ->assertOk();

    expect(Transaction::find($this->reconciled->id))->toBeNull();
});

it('rejects moving a reconciled transaction to another account', function () {
    $other = Account::factory()->create(['user_id' => $this->user->id]);

    BokkuServer::actingAs($this->user)
        ->tool(UpdateTransactionTool::class, ['id' => $this->reconciled->id, 'account_id' => $other->id])
        ->assertHasErrors();

    expect($this->reconciled->refresh()->account_id)->toBe($this->account->id);
});

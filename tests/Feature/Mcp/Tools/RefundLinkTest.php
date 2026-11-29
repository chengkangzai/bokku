<?php

use App\Mcp\Servers\BokkuServer;
use App\Mcp\Tools\Transactions\CreateTransactionTool;
use App\Mcp\Tools\Transactions\GetTransactionTool;
use App\Mcp\Tools\Transactions\UpdateTransactionTool;
use App\Models\Account;
use App\Models\Transaction;
use App\Models\User;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->account = Account::factory()->create(['user_id' => $this->user->id]);
    $this->charge = Transaction::factory()->expense()->withAmount(350)->create([
        'user_id' => $this->user->id, 'account_id' => $this->account->id, 'description' => 'Mindprofile', 'date' => '2026-09-01',
    ]);
});

it('links a refund to the charge it reverses', function () {
    BokkuServer::actingAs($this->user)->tool(CreateTransactionTool::class, [
        'type' => 'income', 'account_id' => $this->account->id, 'amount' => 350,
        'description' => 'Mindprofile refund', 'date' => '2026-09-20', 'refund_of_id' => $this->charge->id,
    ])->assertOk();

    $refund = Transaction::where('description', 'Mindprofile refund')->sole();

    expect($refund->refund_of_id)->toBe($this->charge->id);

    BokkuServer::actingAs($this->user)
        ->tool(GetTransactionTool::class, ['id' => $this->charge->id])
        ->assertStructuredContent(fn ($json) => $json
            ->where('transaction.refunds.0.id', $refund->id)
            ->where('transaction.refunded_total', 350)
            ->etc());

    BokkuServer::actingAs($this->user)
        ->tool(GetTransactionTool::class, ['id' => $refund->id])
        ->assertStructuredContent(fn ($json) => $json
            ->where('transaction.refund_of.id', $this->charge->id)
            ->where('transaction.refund_of.description', 'Mindprofile')
            ->etc());
});

it('links an existing transaction as a refund via update, and unlinks it with null', function () {
    $refund = Transaction::factory()->income()->withAmount(350)->create(['user_id' => $this->user->id, 'account_id' => $this->account->id]);

    BokkuServer::actingAs($this->user)
        ->tool(UpdateTransactionTool::class, ['id' => $refund->id, 'refund_of_id' => $this->charge->id])
        ->assertOk();

    expect($refund->refresh()->refund_of_id)->toBe($this->charge->id);

    BokkuServer::actingAs($this->user)
        ->tool(UpdateTransactionTool::class, ['id' => $refund->id, 'refund_of_id' => null])
        ->assertOk();

    expect($refund->refresh()->refund_of_id)->toBeNull();
});

it('rejects linking to another users transaction or to itself', function () {
    $foreign = Transaction::factory()->expense()->create();

    BokkuServer::actingAs($this->user)->tool(CreateTransactionTool::class, [
        'type' => 'income', 'account_id' => $this->account->id, 'amount' => 10,
        'description' => 'Bad link', 'date' => '2026-09-20', 'refund_of_id' => $foreign->id,
    ])->assertHasErrors();

    BokkuServer::actingAs($this->user)
        ->tool(UpdateTransactionTool::class, ['id' => $this->charge->id, 'refund_of_id' => $this->charge->id])
        ->assertHasErrors();
});

<?php

use App\Mcp\Servers\BokkuServer;
use App\Mcp\Tools\Transactions\BulkDeleteTransactionsTool;
use App\Mcp\Tools\Transactions\BulkUpdateTransactionsTool;
use App\Models\Account;
use App\Models\Category;
use App\Models\Payee;
use App\Models\Transaction;
use App\Models\User;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->account = Account::factory()->create(['user_id' => $this->user->id, 'initial_balance' => 1000]);
    $this->rows = Transaction::factory()->expense()->withAmount(10)->count(3)->create([
        'user_id' => $this->user->id, 'account_id' => $this->account->id,
    ]);
});

it('recategorises many transactions at once and adds a tag', function () {
    $category = Category::factory()->create(['user_id' => $this->user->id, 'type' => 'expense', 'name' => 'Tolls']);
    $payee = Payee::factory()->create(['user_id' => $this->user->id]);

    BokkuServer::actingAs($this->user)
        ->tool(BulkUpdateTransactionsTool::class, [
            'transaction_ids' => $this->rows->modelKeys(),
            'category_id' => $category->id,
            'payee_id' => $payee->id,
            'add_tags' => ['travel'],
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json->where('count', 3)->etc());

    $this->rows->each(function (Transaction $row) use ($category, $payee) {
        $row->refresh();
        expect($row->category_id)->toBe($category->id)
            ->and($row->payee_id)->toBe($payee->id)
            ->and($row->getUserTags()->pluck('name')->all())->toContain('travel');
    });

    expect($payee->refresh()->total_amount)->toBe(30.0);
});

it('rejects a bulk update that touches unknown ids or another users category', function () {
    $foreignCategory = Category::factory()->create();

    BokkuServer::actingAs($this->user)
        ->tool(BulkUpdateTransactionsTool::class, ['transaction_ids' => [...$this->rows->modelKeys(), 999999], 'notes' => 'x'])
        ->assertHasErrors();

    BokkuServer::actingAs($this->user)
        ->tool(BulkUpdateTransactionsTool::class, ['transaction_ids' => $this->rows->modelKeys(), 'category_id' => $foreignCategory->id])
        ->assertHasErrors();

    expect(Transaction::whereNotNull('notes')->where('notes', 'x')->count())->toBe(0);
});

it('deletes many transactions, rebalances, and returns what was deleted', function () {
    BokkuServer::actingAs($this->user)
        ->tool(BulkDeleteTransactionsTool::class, ['transaction_ids' => $this->rows->take(2)->modelKeys()])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('count', 2)
            ->has('deleted', 2)
            ->where('deleted.0.amount', 10)
            ->where('deleted.0.account_id', $this->account->id)
            ->etc());

    expect(Transaction::count())->toBe(1)
        ->and($this->account->refresh()->balance)->toBe(990.0);
});

it('deletes nothing if any entry is reconciled, unless forced', function () {
    $this->rows->first()->update(['is_reconciled' => true]);

    BokkuServer::actingAs($this->user)
        ->tool(BulkDeleteTransactionsTool::class, ['transaction_ids' => $this->rows->modelKeys()])
        ->assertHasErrors();

    expect(Transaction::count())->toBe(3);

    BokkuServer::actingAs($this->user)
        ->tool(BulkDeleteTransactionsTool::class, ['transaction_ids' => $this->rows->modelKeys(), 'force' => true])
        ->assertOk();

    expect(Transaction::count())->toBe(0)
        ->and($this->account->refresh()->balance)->toBe(1000.0);
});

it('does not delete other users transactions', function () {
    $foreign = Transaction::factory()->expense()->create();

    BokkuServer::actingAs($this->user)
        ->tool(BulkDeleteTransactionsTool::class, ['transaction_ids' => [$foreign->id]])
        ->assertHasErrors();

    expect(Transaction::find($foreign->id))->not->toBeNull();
});

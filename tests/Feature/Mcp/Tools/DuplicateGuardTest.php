<?php

use App\Mcp\Servers\BokkuServer;
use App\Mcp\Tools\Transactions\BulkCreateTransactionsTool;
use App\Mcp\Tools\Transactions\CreateTransactionTool;
use App\Models\Account;
use App\Models\Transaction;
use App\Models\User;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->account = Account::factory()->create(['user_id' => $this->user->id]);
    $this->existing = Transaction::factory()->expense()->withAmount(89.90)->create([
        'user_id' => $this->user->id, 'account_id' => $this->account->id, 'date' => '2026-10-10', 'description' => 'Apple',
    ]);
    $this->item = fn (array $overrides = []) => [
        'type' => 'expense', 'account_id' => $this->account->id, 'amount' => 89.90,
        'description' => 'Apple again', 'date' => '2026-10-12', ...$overrides,
    ];
});

it('blocks a create that matches an entry on the same account and amount within 3 days', function () {
    BokkuServer::actingAs($this->user)
        ->tool(CreateTransactionTool::class, ($this->item)())
        ->assertHasErrors()
        ->assertSee((string) $this->existing->id);

    expect(Transaction::count())->toBe(1);
});

it('creates it anyway with allow_duplicate', function () {
    BokkuServer::actingAs($this->user)
        ->tool(CreateTransactionTool::class, ($this->item)(['allow_duplicate' => true]))
        ->assertOk();

    expect(Transaction::count())->toBe(2);
});

it('does not block outside the 3 day window, on another account, or with another amount', function (array $overrides, bool $onOtherAccount) {
    if ($onOtherAccount) {
        $overrides['account_id'] = Account::factory()->create(['user_id' => $this->user->id])->id;
    }

    BokkuServer::actingAs($this->user)
        ->tool(CreateTransactionTool::class, ($this->item)($overrides))
        ->assertOk();
})->with([
    'four days later' => [['date' => '2026-10-14'], false],
    'different amount' => [['amount' => 89.91], false],
    'different account' => [[], true],
]);

it('blocks a duplicate transfer into the same account', function () {
    $other = Account::factory()->create(['user_id' => $this->user->id]);
    Transaction::factory()->transfer()->withAmount(494)->create([
        'user_id' => $this->user->id, 'account_id' => $other->id, 'from_account_id' => $other->id, 'to_account_id' => $this->account->id, 'date' => '2026-10-29',
    ]);

    BokkuServer::actingAs($this->user)
        ->tool(CreateTransactionTool::class, ['type' => 'transfer', 'from_account_id' => $other->id, 'to_account_id' => $this->account->id, 'amount' => 494, 'description' => 'Mum', 'date' => '2026-10-30'])
        ->assertHasErrors();
});

it('blocks a bulk create when an item duplicates an existing entry, naming the item', function () {
    BokkuServer::actingAs($this->user)
        ->tool(BulkCreateTransactionsTool::class, ['transactions' => [($this->item)(['amount' => 5]), ($this->item)()]])
        ->assertHasErrors()
        ->assertSee('Item 1');

    expect(Transaction::count())->toBe(1);
});

it('allows a bulk item through with its own allow_duplicate', function () {
    BokkuServer::actingAs($this->user)
        ->tool(BulkCreateTransactionsTool::class, ['transactions' => [($this->item)(['allow_duplicate' => true])]])
        ->assertOk();

    expect(Transaction::count())->toBe(2);
});

it('creates identical twins in one batch but warns about them', function () {
    $toll = ['type' => 'expense', 'account_id' => $this->account->id, 'amount' => 2.20, 'description' => 'PLUS toll', 'date' => '2026-11-01'];

    BokkuServer::actingAs($this->user)
        ->tool(BulkCreateTransactionsTool::class, ['transactions' => [$toll, $toll]])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('count', 2)
            ->where('warnings.0.indexes', [0, 1])
            ->etc());
});

it('does not treat a quick refund as a duplicate of its charge', function () {
    BokkuServer::actingAs($this->user)
        ->tool(CreateTransactionTool::class, ['type' => 'income', 'account_id' => $this->account->id, 'amount' => 89.90, 'description' => 'Apple refund', 'date' => '2026-10-12', 'refund_of_id' => $this->existing->id])
        ->assertOk();

    BokkuServer::actingAs($this->user)
        ->tool(CreateTransactionTool::class, ['type' => 'income', 'account_id' => $this->account->id, 'amount' => 89.90, 'description' => 'Cashback', 'date' => '2026-10-11'])
        ->assertHasErrors();
});

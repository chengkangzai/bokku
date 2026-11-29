<?php

use App\Mcp\Servers\BokkuServer;
use App\Mcp\Tools\Accounts\CreateAccountTool;
use App\Mcp\Tools\Accounts\GetAccountTool;
use App\Mcp\Tools\Accounts\ListAccountsTool;
use App\Mcp\Tools\Accounts\UpdateAccountTool;
use App\Models\Account;
use App\Models\User;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->gx = Account::factory()->create(['user_id' => $this->user->id, 'name' => 'GX', 'type' => 'bank', 'initial_balance' => 1000, 'balance' => 1000]);
});

it('creates a pocket under a main account and rolls up the group balance', function () {
    BokkuServer::actingAs($this->user)->tool(CreateAccountTool::class, [
        'name' => 'GX Pocket: Travel', 'type' => 'bank', 'currency' => 'MYR', 'initial_balance' => 250, 'parent_id' => $this->gx->id,
    ])->assertOk();

    $pocket = Account::where('name', 'GX Pocket: Travel')->sole();

    expect($pocket->parent_id)->toBe($this->gx->id);

    BokkuServer::actingAs($this->user)
        ->tool(GetAccountTool::class, ['id' => $this->gx->id])
        ->assertStructuredContent(fn ($json) => $json
            ->where('account.balance', 1000)
            ->where('account.group_balance', 1250)
            ->where('account.children.0.id', $pocket->id)
            ->where('account.children.0.balance', 250)
            ->etc());

    BokkuServer::actingAs($this->user)
        ->tool(GetAccountTool::class, ['id' => $pocket->id])
        ->assertStructuredContent(fn ($json) => $json->where('account.parent.id', $this->gx->id)->etc());
});

it('shows parent and group balance in the account list', function () {
    Account::factory()->create(['user_id' => $this->user->id, 'name' => 'GX Pocket', 'type' => 'bank', 'parent_id' => $this->gx->id, 'initial_balance' => 50, 'balance' => 50]);

    BokkuServer::actingAs($this->user)
        ->tool(ListAccountsTool::class)
        ->assertStructuredContent(fn ($json) => $json
            ->where('accounts.0.name', 'GX')
            ->where('accounts.0.group_balance', 1050)
            ->where('accounts.1.parent_id', $this->gx->id)
            ->etc());
});

it('moves an account under a parent and back out', function () {
    $pocket = Account::factory()->create(['user_id' => $this->user->id, 'type' => 'bank']);

    BokkuServer::actingAs($this->user)->tool(UpdateAccountTool::class, ['id' => $pocket->id, 'parent_id' => $this->gx->id])->assertOk();
    expect($pocket->refresh()->parent_id)->toBe($this->gx->id);

    BokkuServer::actingAs($this->user)->tool(UpdateAccountTool::class, ['id' => $pocket->id, 'parent_id' => null])->assertOk();
    expect($pocket->refresh()->parent_id)->toBeNull();
});

it('rejects invalid parents', function (Closure $makeParent, string $message) {
    $child = Account::factory()->create(['user_id' => $this->user->id, 'type' => 'bank']);
    $parentId = $makeParent->call($this, $child);

    BokkuServer::actingAs($this->user)
        ->tool(UpdateAccountTool::class, ['id' => $child->id, 'parent_id' => $parentId])
        ->assertHasErrors([$message]);
})->with([
    'another users account' => [fn () => Account::factory()->create(['type' => 'bank'])->id, 'Parent account not found or access denied.'],
    'itself' => [fn (Account $child) => $child->id, 'An account cannot be its own parent.'],
    'a sub-account' => [fn () => Account::factory()->create(['user_id' => $this->user->id, 'type' => 'bank', 'parent_id' => $this->gx->id])->id, 'Sub-accounts can only be one level deep.'],
    'a liability under an asset' => [fn () => Account::factory()->creditCard()->create(['user_id' => $this->user->id])->id, 'A sub-account must be on the same side (asset or liability) as its parent.'],
]);

it('rejects nesting an account that already has its own sub-accounts', function () {
    $other = Account::factory()->create(['user_id' => $this->user->id, 'type' => 'bank']);
    Account::factory()->create(['user_id' => $this->user->id, 'type' => 'bank', 'parent_id' => $this->gx->id]);

    BokkuServer::actingAs($this->user)
        ->tool(UpdateAccountTool::class, ['id' => $this->gx->id, 'parent_id' => $other->id])
        ->assertHasErrors(['Sub-accounts can only be one level deep.']);
});

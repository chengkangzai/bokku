<?php

use App\Mcp\Servers\BokkuServer;
use App\Mcp\Tools\Accounts\GetAccountTool;
use App\Models\Account;
use App\Models\Transaction;
use App\Models\User;

beforeEach(function () {
    $this->user = User::factory()->create();
});

it('returns the balance at the end of a given day', function () {
    $account = Account::factory()->create(['user_id' => $this->user->id, 'initial_balance' => 1000]);
    Transaction::factory()->expense()->withAmount(100)->create(['user_id' => $this->user->id, 'account_id' => $account->id, 'date' => '2026-10-05']);
    Transaction::factory()->income()->withAmount(50)->create(['user_id' => $this->user->id, 'account_id' => $account->id, 'date' => '2026-10-12']);
    Transaction::factory()->expense()->withAmount(300)->create(['user_id' => $this->user->id, 'account_id' => $account->id, 'date' => '2026-10-13']);

    BokkuServer::actingAs($this->user)
        ->tool(GetAccountTool::class, ['id' => $account->id, 'as_of' => '2026-10-12'])
        ->assertStructuredContent(fn ($json) => $json
            ->where('account.balance', 650)
            ->where('account.balance_as_of.date', '2026-10-12')
            ->where('account.balance_as_of.balance', 950)
            ->etc());
});

it('treats a liability balance as the outstanding amount on that day', function () {
    $card = Account::factory()->creditCard()->create(['user_id' => $this->user->id, 'initial_balance' => 0]);
    Transaction::factory()->expense()->withAmount(400)->create(['user_id' => $this->user->id, 'account_id' => $card->id, 'date' => '2026-09-10']);
    Transaction::factory()->expense()->withAmount(100)->create(['user_id' => $this->user->id, 'account_id' => $card->id, 'date' => '2026-09-20']);

    BokkuServer::actingAs($this->user)
        ->tool(GetAccountTool::class, ['id' => $card->id, 'as_of' => '2026-09-13'])
        ->assertStructuredContent(fn ($json) => $json->where('account.balance_as_of.balance', 400)->etc());
});

it('counts transfers in and out up to the date', function () {
    $account = Account::factory()->create(['user_id' => $this->user->id, 'initial_balance' => 0]);
    $other = Account::factory()->create(['user_id' => $this->user->id, 'initial_balance' => 1000]);
    Transaction::factory()->transfer()->withAmount(494)->create(['user_id' => $this->user->id, 'account_id' => $other->id, 'from_account_id' => $other->id, 'to_account_id' => $account->id, 'date' => '2026-10-29']);
    Transaction::factory()->transfer()->withAmount(94)->create(['user_id' => $this->user->id, 'account_id' => $account->id, 'from_account_id' => $account->id, 'to_account_id' => $other->id, 'date' => '2026-10-30']);

    BokkuServer::actingAs($this->user)
        ->tool(GetAccountTool::class, ['id' => $account->id, 'as_of' => '2026-10-30'])
        ->assertStructuredContent(fn ($json) => $json->where('account.balance_as_of.balance', 400)->etc());
});

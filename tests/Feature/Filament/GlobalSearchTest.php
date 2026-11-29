<?php

use App\Filament\Resources\Accounts\AccountResource;
use App\Filament\Resources\Transactions\TransactionResource;
use App\Models\Account;
use App\Models\Payee;
use App\Models\Transaction;
use App\Models\User;
use Filament\Facades\Filament;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->actingAs($this->user);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->account = Account::factory()->create(['user_id' => $this->user->id, 'name' => 'HLB Wise Card', 'account_number' => '4321', 'currency' => 'MYR']);
});

it('opens spotlight with cmd+k or ctrl+k', function () {
    expect(Filament::getPanel('admin')->getGlobalSearchKeyBindings())->toContain('command+k', 'ctrl+k');
});

it('finds accounts by name or account number, only the users own', function () {
    Account::factory()->create(['name' => 'HLB Someone Else']);

    $titles = fn (string $search) => AccountResource::getGlobalSearchResults($search)->pluck('title')->all();

    expect($titles('HLB'))->toBe(['HLB Wise Card'])
        ->and($titles('4321'))->toBe(['HLB Wise Card']);
});

it('shows type and balance under each account result', function () {
    $result = AccountResource::getGlobalSearchResults('Wise')->sole();

    expect($result->details)->toHaveKeys(['Type', 'Balance'])
        ->and($result->url)->toBe(AccountResource::getUrl('edit', ['record' => $this->account]));
});

it('finds transactions by description, payee or reference, only the users own', function () {
    $payee = Payee::factory()->create(['user_id' => $this->user->id, 'name' => 'Mindprofile']);
    Transaction::factory()->expense()->create(['user_id' => $this->user->id, 'account_id' => $this->account->id, 'description' => 'Course fee', 'payee_id' => $payee->id, 'reference' => 'INV-778']);
    Transaction::factory()->expense()->create(['description' => 'Course fee for a stranger']);

    $titles = fn (string $search) => TransactionResource::getGlobalSearchResults($search)->pluck('title')->all();

    expect($titles('Course'))->toBe(['Course fee'])
        ->and($titles('Mindprofile'))->toBe(['Course fee'])
        ->and($titles('INV-778'))->toBe(['Course fee']);
});

it('finds transactions by amount', function (string $search) {
    Transaction::factory()->expense()->withAmount(2342)->create(['user_id' => $this->user->id, 'account_id' => $this->account->id, 'description' => 'Insurance']);
    Transaction::factory()->expense()->withAmount(23.42)->create(['user_id' => $this->user->id, 'account_id' => $this->account->id, 'description' => 'Lunch']);

    expect(TransactionResource::getGlobalSearchResults($search)->pluck('title')->all())->toBe(['Insurance']);
})->with(['2342', '2,342.00', 'RM 2342']);

it('shows date, amount and account under each transaction result', function () {
    Transaction::factory()->expense()->withAmount(89.90)->create(['user_id' => $this->user->id, 'account_id' => $this->account->id, 'description' => 'Apple', 'date' => '2026-10-10']);

    $result = TransactionResource::getGlobalSearchResults('Apple')->sole();

    expect($result->details)->toMatchArray([
        'Date' => '2026-10-10',
        'Amount' => 'MYR 89.90',
        'Account' => 'HLB Wise Card',
    ]);
});

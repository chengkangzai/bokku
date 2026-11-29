<?php

use App\Enums\StatementDateBasis;
use App\Filament\Resources\Accounts\Pages\CreateAccount;
use App\Filament\Resources\Accounts\Pages\EditAccount;
use App\Filament\Resources\Accounts\Pages\ListAccounts;
use App\Models\Account;
use App\Models\Transaction;
use App\Models\User;
use Filament\Actions\DeleteAction;
use Filament\Actions\Testing\TestAction;

use function Pest\Livewire\livewire;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->actingAs($this->user);
    $this->gx = Account::factory()->create(['user_id' => $this->user->id, 'name' => 'GX', 'type' => 'bank', 'currency' => 'MYR', 'initial_balance' => 1000, 'balance' => 1000]);
});

it('creates a sub-account under a parent', function () {
    livewire(CreateAccount::class)
        ->fillForm([
            'name' => 'GX Pocket: Travel',
            'type' => 'bank',
            'initial_balance' => 200,
            'currency' => 'MYR',
            'parent_id' => $this->gx->id,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Account::where('name', 'GX Pocket: Travel')->sole()->parent_id)->toBe($this->gx->id);
});

it('rejects a parent on the other asset or liability side', function () {
    $card = Account::factory()->creditCard()->create(['user_id' => $this->user->id]);

    livewire(EditAccount::class, ['record' => $card->getRouteKey()])
        ->fillForm(['parent_id' => $this->gx->id])
        ->call('save')
        ->assertHasFormErrors(['parent_id']);
});

it('sets the statement date basis', function () {
    $card = Account::factory()->creditCard()->create(['user_id' => $this->user->id]);

    livewire(EditAccount::class, ['record' => $card->getRouteKey()])
        ->fillForm(['statement_date_basis' => StatementDateBasis::PostingDate])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($card->refresh()->statement_date_basis)->toBe(StatementDateBasis::PostingDate);
});

it('shows the group balance for a parent in the list', function () {
    Account::factory()->create(['user_id' => $this->user->id, 'name' => 'Pocket', 'type' => 'bank', 'parent_id' => $this->gx->id, 'initial_balance' => 250, 'balance' => 250]);

    livewire(ListAccounts::class)
        ->assertTableColumnStateSet('group_balance', 'MYR 1,250.00', $this->gx);
});

it('will not delete an account that holds reconciled transactions', function () {
    Transaction::factory()->expense()->reconciled()->create(['user_id' => $this->user->id, 'account_id' => $this->gx->id]);

    livewire(EditAccount::class, ['record' => $this->gx->getRouteKey()])
        ->callAction(DeleteAction::class)
        ->assertNotified('Account has reconciled transactions');

    expect(Account::find($this->gx->id))->not->toBeNull();
});

it('skips accounts with reconciled transactions in bulk delete', function () {
    $empty = Account::factory()->create(['user_id' => $this->user->id]);
    Transaction::factory()->expense()->reconciled()->create(['user_id' => $this->user->id, 'account_id' => $this->gx->id]);

    livewire(ListAccounts::class)
        ->selectTableRecords([$this->gx->id, $empty->id])
        ->callAction(TestAction::make('delete')->table()->bulk());

    expect(Account::find($this->gx->id))->not->toBeNull()
        ->and(Account::find($empty->id))->toBeNull();
});

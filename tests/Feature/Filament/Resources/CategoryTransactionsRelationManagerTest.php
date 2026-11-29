<?php

use App\Filament\Resources\Categories\Pages\EditCategory;
use App\Filament\Resources\Categories\RelationManagers\TransactionsRelationManager;
use App\Filament\Resources\Transactions\TransactionResource;
use App\Models\Account;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use Filament\Actions\EditAction;
use Filament\Actions\Testing\TestAction;
use Filament\Actions\ViewAction;
use Livewire\Features\SupportTesting\Testable;

use function Pest\Livewire\livewire;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->actingAs($this->user);

    $this->category = Category::factory()->expense()->create(['user_id' => $this->user->id, 'name' => 'Groceries']);
    $this->wallet = Account::factory()->create(['user_id' => $this->user->id, 'name' => 'Wallet']);
    $this->card = Account::factory()->creditCard()->create(['user_id' => $this->user->id, 'name' => 'Visa']);
});

function categoryTransaction(array $attributes = []): Transaction
{
    return Transaction::factory()->expense()->create([
        'user_id' => test()->user->id,
        'category_id' => test()->category->id,
        'account_id' => test()->wallet->id,
        ...$attributes,
    ]);
}

function categoryTransactions(): Testable
{
    return livewire(TransactionsRelationManager::class, [
        'ownerRecord' => test()->category,
        'pageClass' => EditCategory::class,
    ]);
}

it('is shown on the category edit page', function () {
    livewire(EditCategory::class, ['record' => $this->category->id])
        ->assertSeeLivewire(TransactionsRelationManager::class);
});

it('lists only the transactions in this category', function () {
    $inCategory = categoryTransaction(['description' => 'Tesco run']);
    $otherCategory = Transaction::factory()->expense()->create([
        'user_id' => $this->user->id,
        'account_id' => $this->wallet->id,
        'category_id' => Category::factory()->expense()->create(['user_id' => $this->user->id])->id,
    ]);

    categoryTransactions()
        ->assertOk()
        ->assertCanSeeTableRecords([$inCategory])
        ->assertCanNotSeeTableRecords([$otherCategory])
        ->assertCountTableRecords(1);
});

it('signs amounts by transaction type', function () {
    $expense = categoryTransaction(['amount' => 12.5]);
    $income = categoryTransaction(['type' => 'income', 'amount' => 40]);
    $transfer = categoryTransaction(['type' => 'transfer', 'amount' => 7, 'from_account_id' => $this->wallet->id, 'to_account_id' => $this->card->id]);

    categoryTransactions()
        ->assertTableColumnFormattedStateSet('amount', '-RM 12.50', $expense)
        ->assertTableColumnFormattedStateSet('amount', '+RM 40.00', $income)
        ->assertTableColumnFormattedStateSet('amount', 'RM 7.00', $transfer);
});

it('filters by account', function () {
    $onWallet = categoryTransaction();
    $onCard = categoryTransaction(['account_id' => $this->card->id]);

    categoryTransactions()
        ->filterTable('account_id', $this->card->id)
        ->assertCanSeeTableRecords([$onCard])
        ->assertCanNotSeeTableRecords([$onWallet]);
});

it('offers only the users own accounts in the account filter', function () {
    $foreign = Account::factory()->create(['name' => 'Someone Else Bank']);

    $options = categoryTransactions()->instance()->getTableFiltersForm()->getFlatFields(withHidden: true)['account_id.value']->getOptions();

    expect($options)->toHaveKeys([$this->wallet->id, $this->card->id])
        ->not->toHaveKey($foreign->id);
});

it('filters by reconciliation status', function () {
    $reconciled = categoryTransaction(['is_reconciled' => true]);
    $open = categoryTransaction(['is_reconciled' => false]);

    categoryTransactions()
        ->filterTable('is_reconciled', true)
        ->assertCanSeeTableRecords([$reconciled])
        ->assertCanNotSeeTableRecords([$open]);
});

it('filters by date range', function () {
    $before = categoryTransaction(['date' => '2026-08-31']);
    $inside = categoryTransaction(['date' => '2026-09-15']);
    $after = categoryTransaction(['date' => '2026-10-01']);

    categoryTransactions()
        ->filterTable('date_range', ['date_from' => '2026-09-01', 'date_to' => '2026-09-30'])
        ->assertCanSeeTableRecords([$inside])
        ->assertCanNotSeeTableRecords([$before, $after]);
});

it('links view and edit to the transaction edit page', function () {
    $transaction = categoryTransaction();
    $url = TransactionResource::getUrl('edit', ['record' => $transaction]);

    categoryTransactions()
        ->assertActionHasUrl(TestAction::make(ViewAction::class)->table($transaction), $url)
        ->assertActionHasUrl(TestAction::make(EditAction::class)->table($transaction), $url);
});

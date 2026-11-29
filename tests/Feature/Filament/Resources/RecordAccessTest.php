<?php

use App\Filament\Resources\Accounts\AccountResource;
use App\Filament\Resources\Budgets\BudgetResource;
use App\Filament\Resources\Categories\CategoryResource;
use App\Filament\Resources\Payees\PayeeResource;
use App\Filament\Resources\RecurringTransactions\RecurringTransactionResource;
use App\Filament\Resources\Statements\StatementResource;
use App\Filament\Resources\TransactionRules\TransactionRuleResource;
use App\Filament\Resources\Transactions\TransactionResource;
use App\Models\Account;
use App\Models\Budget;
use App\Models\Category;
use App\Models\Payee;
use App\Models\RecurringTransaction;
use App\Models\Statement;
use App\Models\Transaction;
use App\Models\TransactionRule;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Schema;

dataset('user owned resources', [
    'accounts' => [AccountResource::class, Account::class, 'edit'],
    'budgets' => [BudgetResource::class, Budget::class, 'edit'],
    'categories' => [CategoryResource::class, Category::class, 'edit'],
    'payees' => [PayeeResource::class, Payee::class, 'edit'],
    'recurring transactions' => [RecurringTransactionResource::class, RecurringTransaction::class, 'edit'],
    'statements' => [StatementResource::class, Statement::class, 'view'],
    'transaction rules' => [TransactionRuleResource::class, TransactionRule::class, 'edit'],
    'transactions' => [TransactionResource::class, Transaction::class, 'edit'],
]);

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->actingAs($this->user);
});

it('returns 404 for another users record', function (string $resource, string $model, string $page) {
    $theirs = $model::factory()->create();

    expect($theirs->user_id)->not->toBe($this->user->id);

    $this->get($resource::getUrl($page, ['record' => $theirs]))->assertNotFound();
})->with('user owned resources');

it('still opens the users own record', function (string $resource, string $model, string $page) {
    $mine = $model::factory()->create(['user_id' => $this->user->id]);

    $this->get($resource::getUrl($page, ['record' => $mine]))->assertSuccessful();
})->with('user owned resources');

it('scopes every admin resource over user owned data to the current user', function () {
    $unscoped = collect(Filament::getPanel('admin')->getResources())
        ->filter(fn (string $resource): bool => Schema::hasColumn((new ($resource::getModel()))->getTable(), 'user_id'))
        ->reject(fn (string $resource): bool => str_contains($resource::getEloquentQuery()->toRawSql(), 'user_id'))
        ->values()
        ->all();

    expect($unscoped)->toBe([]);
});

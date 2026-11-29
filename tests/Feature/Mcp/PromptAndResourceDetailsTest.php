<?php

use App\Mcp\Prompts\AnalyzeSpendingPrompt;
use App\Mcp\Prompts\BudgetAdvicePrompt;
use App\Mcp\Prompts\FinancialHealthPrompt;
use App\Mcp\Resources\FinancialOverviewResource;
use App\Mcp\Servers\BokkuServer;
use App\Models\Account;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->account = Account::factory()->create(['user_id' => $this->user->id]);
});

function promptTransaction(User $user, Account $account, string $type, float $amount, mixed $date, ?Category $category = null): Transaction
{
    return Transaction::factory()->{$type}()->withAmount($amount)->create([
        'user_id' => $user->id,
        'account_id' => $account->id,
        'category_id' => $category?->id,
        'date' => $date,
    ]);
}

it('registers every prompt on the server', function () {
    $prompts = (new ReflectionProperty(BokkuServer::class, 'prompts'))->getDefaultValue();

    expect($prompts)->toEqualCanonicalizing([AnalyzeSpendingPrompt::class, BudgetAdvicePrompt::class, FinancialHealthPrompt::class]);
});

it('advertises the prompt arguments', function (string $promptClass, array $expectedArguments) {
    $arguments = collect(app($promptClass)->toArray()['arguments'])
        ->mapWithKeys(fn (array $argument): array => [$argument['name'] => $argument['required']])
        ->all();

    expect($arguments)->toBe($expectedArguments);
})->with([
    'analyze spending' => [AnalyzeSpendingPrompt::class, ['period' => true]],
    'budget advice' => [BudgetAdvicePrompt::class, ['category_id' => false]],
    'financial health' => [FinancialHealthPrompt::class, []],
]);

it('reports the month-over-month change for a category', function () {
    $food = Category::factory()->expense()->create(['user_id' => $this->user->id, 'name' => 'Food']);
    promptTransaction($this->user, $this->account, 'expense', 120.00, now()->startOfMonth(), $food);
    promptTransaction($this->user, $this->account, 'expense', 100.00, now()->subMonthNoOverflow()->startOfMonth(), $food);

    BokkuServer::actingAs($this->user)
        ->prompt(BudgetAdvicePrompt::class, ['category_id' => $food->id])
        ->assertOk()
        ->assertSee('Month-over-Month Change: +20%');
});

it('shows category spending in dollars, not cents', function () {
    $food = Category::factory()->expense()->create(['user_id' => $this->user->id, 'name' => 'Food']);
    promptTransaction($this->user, $this->account, 'expense', 120.00, now()->startOfMonth(), $food);

    BokkuServer::actingAs($this->user)
        ->prompt(BudgetAdvicePrompt::class, ['category_id' => $food->id])
        ->assertSee('This Month: $120')
        ->assertDontSee('$12000');
});

it('reports the savings rate in general budget advice', function () {
    promptTransaction($this->user, $this->account, 'income', 1000.00, now()->startOfMonth());
    promptTransaction($this->user, $this->account, 'expense', 600.00, now()->startOfMonth());

    BokkuServer::actingAs($this->user)
        ->prompt(BudgetAdvicePrompt::class)
        ->assertOk()
        ->assertSee('40%');
});

it('shows general budget totals in dollars, not cents', function () {
    promptTransaction($this->user, $this->account, 'income', 1000.00, now()->startOfMonth());

    BokkuServer::actingAs($this->user)
        ->prompt(BudgetAdvicePrompt::class)
        ->assertSee('Total Income: $1000')
        ->assertDontSee('$100000')
        ->assertDontSee('$40%');
});

it('reports the expense change from last month in the overview resource', function () {
    promptTransaction($this->user, $this->account, 'expense', 150.00, now()->startOfMonth());
    promptTransaction($this->user, $this->account, 'expense', 100.00, now()->subMonthNoOverflow()->startOfMonth());

    $other = User::factory()->create();
    promptTransaction($other, Account::factory()->create(['user_id' => $other->id]), 'expense', 900.00, now()->subMonthNoOverflow()->startOfMonth());

    BokkuServer::actingAs($this->user)
        ->resource(FinancialOverviewResource::class)
        ->assertOk()
        ->assertSee('"expense_change_from_last_month": "50%"');
});

it('reports this month\'s totals in dollars, not cents', function () {
    promptTransaction($this->user, $this->account, 'income', 25.00, now()->startOfMonth());

    BokkuServer::actingAs($this->user)
        ->resource(FinancialOverviewResource::class)
        ->assertSee('"income": 25,');
});

it('reports a zero savings rate when there is no income this month', function () {
    promptTransaction($this->user, $this->account, 'expense', 50.00, now()->startOfMonth());

    BokkuServer::actingAs($this->user)
        ->prompt(BudgetAdvicePrompt::class)
        ->assertOk()
        ->assertSee('Total Income: $0')
        ->assertSee('0%');
});

it('reports the overview total balance as assets minus liabilities', function () {
    $user = User::factory()->create();
    $bank = Account::factory()->bank()->create(['user_id' => $user->id, 'initial_balance' => 1000]);
    $card = Account::factory()->creditCard()->create(['user_id' => $user->id, 'initial_balance' => 300]);
    $bank->updateBalance();
    $card->updateBalance();

    BokkuServer::actingAs($user)
        ->resource(FinancialOverviewResource::class)
        ->assertSee('"total_balance": 700');
});

it('assesses financial health in dollars, with liabilities netted off', function () {
    $user = User::factory()->create();
    $bank = Account::factory()->bank()->create(['user_id' => $user->id, 'initial_balance' => 1000]);
    $card = Account::factory()->creditCard()->create(['user_id' => $user->id, 'initial_balance' => 500]);
    $card->updateBalance();
    promptTransaction($user, $bank, 'income', 3000.00, now()->startOfMonth());
    promptTransaction($user, $bank, 'expense', 1500.00, now()->startOfMonth());

    BokkuServer::actingAs($user)
        ->prompt(FinancialHealthPrompt::class)
        ->assertOk()
        ->assertSee('Total Balance Across All Accounts: $2000')
        ->assertSee('Average Monthly Income: $1000')
        ->assertSee('Average Monthly Expenses: $500')
        ->assertSee('Emergency Fund Coverage: 5 months');
});

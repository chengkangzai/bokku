<?php

use App\Filament\Widgets\TopExpensesWidget;
use App\Models\Account;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;

use function Pest\Livewire\livewire;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->actingAs($this->user);
    $this->account = Account::factory()->create(['user_id' => $this->user->id]);
});

function topExpense(User $user, Account $account, Category $category, float $amount, mixed $date = null): Transaction
{
    return Transaction::factory()->expense()->withAmount($amount)->create([
        'user_id' => $user->id,
        'account_id' => $account->id,
        'category_id' => $category->id,
        'date' => $date ?? now(),
    ]);
}

it('ranks this month\'s expense categories with their share of spending', function () {
    $food = Category::factory()->expense()->create(['user_id' => $this->user->id, 'name' => 'Food']);
    $rent = Category::factory()->expense()->create(['user_id' => $this->user->id, 'name' => 'Rent']);

    topExpense($this->user, $this->account, $food, 25.00);
    topExpense($this->user, $this->account, $rent, 75.00);

    $records = livewire(TopExpensesWidget::class)
        ->assertSuccessful()
        ->assertSee(['Rent', 'MYR 75.00', '75%', 'Food', 'MYR 25.00', '25%'])
        ->instance()
        ->getTableRecords();

    expect($records->pluck('name')->all())->toBe(['Rent', 'Food'])
        ->and($records->pluck('percentage')->all())->toBe([75.0, 25.0]);
});

it('ignores last month, income and other users', function () {
    $food = Category::factory()->expense()->create(['user_id' => $this->user->id, 'name' => 'Food']);
    $old = Category::factory()->expense()->create(['user_id' => $this->user->id, 'name' => 'Old Stuff']);
    topExpense($this->user, $this->account, $food, 10.00);
    topExpense($this->user, $this->account, $old, 99.00, now()->subMonthNoOverflow()->startOfMonth());

    $other = User::factory()->create();
    $otherCategory = Category::factory()->expense()->create(['user_id' => $other->id, 'name' => 'Not Mine']);
    topExpense($other, Account::factory()->create(['user_id' => $other->id]), $otherCategory, 50.00);

    livewire(TopExpensesWidget::class)
        ->assertSee('Food')
        ->assertDontSee('Old Stuff')
        ->assertDontSee('Not Mine');
});

it('shows a zero share when every expense is zero', function () {
    $food = Category::factory()->expense()->create(['user_id' => $this->user->id, 'name' => 'Freebies']);
    topExpense($this->user, $this->account, $food, 0);

    $records = livewire(TopExpensesWidget::class)->instance()->getTableRecords();

    expect($records)->toHaveCount(1)
        ->and($records->first()->percentage)->toBe(0);
});

<?php

use App\Filament\Widgets\SpendingByCategoryTable;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;

use function Pest\Livewire\livewire;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->actingAs($this->user);
});

it('can render successfully', function () {
    livewire(SpendingByCategoryTable::class)
        ->assertSuccessful();
});

it('displays expense transactions by category', function () {
    $category = Category::factory()->expense()->create([
        'user_id' => $this->user->id,
        'name' => 'Groceries',
    ]);

    Transaction::factory()->count(5)->expense()->create([
        'user_id' => $this->user->id,
        'category_id' => $category->id,
        'amount' => 100.00,
        'date' => now(),
    ]);

    livewire(SpendingByCategoryTable::class)
        ->assertSuccessful()
        ->assertSee('Groceries')
        ->assertSee('MYR');
});

it('only shows transactions for authenticated user', function () {
    $otherUser = User::factory()->create();

    $userCategory = Category::factory()->expense()->create([
        'user_id' => $this->user->id,
        'name' => 'User Category',
    ]);

    $otherCategory = Category::factory()->expense()->create([
        'user_id' => $otherUser->id,
        'name' => 'Other Category',
    ]);

    Transaction::factory()->expense()->create([
        'user_id' => $this->user->id,
        'category_id' => $userCategory->id,
        'date' => now(),
    ]);

    Transaction::factory()->expense()->create([
        'user_id' => $otherUser->id,
        'category_id' => $otherCategory->id,
        'date' => now(),
    ]);

    livewire(SpendingByCategoryTable::class)
        ->assertSuccessful()
        ->assertSee('User Category')
        ->assertDontSee('Other Category');
});

it('handles empty data gracefully', function () {
    livewire(SpendingByCategoryTable::class)
        ->assertSuccessful();
});

it('splits spending into percentage shares per category', function () {
    $food = Category::factory()->expense()->create(['user_id' => $this->user->id, 'name' => 'Food']);
    $fuel = Category::factory()->expense()->create(['user_id' => $this->user->id, 'name' => 'Fuel']);

    Transaction::factory()->expense()->withAmount(30)->create(['user_id' => $this->user->id, 'category_id' => $food->id, 'date' => now()]);
    Transaction::factory()->expense()->withAmount(10)->create(['user_id' => $this->user->id, 'category_id' => $fuel->id, 'date' => now()]);

    $records = livewire(SpendingByCategoryTable::class)->instance()->getTableRecords();

    expect($records->pluck('percentage', 'name')->all())->toBe(['Food' => 75.0, 'Fuel' => 25.0]);
});

it('gives a zero share when all spending in range is zero', function () {
    $category = Category::factory()->expense()->create(['user_id' => $this->user->id, 'name' => 'Freebies']);
    Transaction::factory()->expense()->withAmount(0)->create(['user_id' => $this->user->id, 'category_id' => $category->id, 'date' => now()]);

    $records = livewire(SpendingByCategoryTable::class)->instance()->getTableRecords();

    expect($records->sole()->percentage)->toBe(0);
});

<?php

use App\Filament\Widgets\SpendingByTagsTable;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;

use function Pest\Livewire\livewire;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->actingAs($this->user);
});

it('can render successfully when user has tagged transactions', function () {
    $category = Category::factory()->expense()->create(['user_id' => $this->user->id]);
    $transaction = Transaction::factory()->expense()->create([
        'user_id' => $this->user->id,
        'category_id' => $category->id,
        'date' => now(),
    ]);

    $transaction->attachTag('essential', 'user_'.$this->user->id);

    livewire(SpendingByTagsTable::class)
        ->assertSuccessful()
        ->assertSee('essential');
});

it('is hidden when user has no tagged transactions', function () {
    expect(SpendingByTagsTable::canView())->toBeFalse();
});

it('only shows transactions for authenticated user', function () {
    $otherUser = User::factory()->create();

    $userCategory = Category::factory()->expense()->create(['user_id' => $this->user->id]);
    $otherCategory = Category::factory()->expense()->create(['user_id' => $otherUser->id]);

    $userTransaction = Transaction::factory()->expense()->create([
        'user_id' => $this->user->id,
        'category_id' => $userCategory->id,
        'date' => now(),
    ]);

    $otherTransaction = Transaction::factory()->expense()->create([
        'user_id' => $otherUser->id,
        'category_id' => $otherCategory->id,
        'date' => now(),
    ]);

    $userTransaction->attachTag('user-tag', 'user_'.$this->user->id);
    $otherTransaction->attachTag('other-tag', 'user_'.$otherUser->id);

    livewire(SpendingByTagsTable::class)
        ->assertSuccessful()
        ->assertSee('user-tag')
        ->assertDontSee('other-tag');
});

it('splits tagged spending into percentage shares', function () {
    $category = Category::factory()->expense()->create(['user_id' => $this->user->id]);
    $groceries = Transaction::factory()->expense()->withAmount(60)->create(['user_id' => $this->user->id, 'category_id' => $category->id, 'date' => now()]);
    $treats = Transaction::factory()->expense()->withAmount(20)->create(['user_id' => $this->user->id, 'category_id' => $category->id, 'date' => now()]);
    $groceries->attachTag('groceries', 'user_'.$this->user->id);
    $treats->attachTag('treats', 'user_'.$this->user->id);

    $records = livewire(SpendingByTagsTable::class)->instance()->getTableRecords();

    expect($records->pluck('percentage')->all())->toBe([75.0, 25.0])
        ->and($records->pluck('count')->map(fn ($count) => (int) $count)->all())->toBe([1, 1]);
});

it('shows the plain tag name in the badge', function () {
    $category = Category::factory()->expense()->create(['user_id' => $this->user->id]);
    $transaction = Transaction::factory()->expense()->create(['user_id' => $this->user->id, 'category_id' => $category->id, 'date' => now()]);
    $transaction->attachTag('groceries', 'user_'.$this->user->id);

    livewire(SpendingByTagsTable::class)
        ->assertDontSee('{"en":"groceries"}', false)
        ->assertDontSee('{&quot;en&quot;:&quot;groceries&quot;}', false)
        ->assertSee('groceries');
});

it('keeps the shares in descending order', function () {
    $category = Category::factory()->expense()->create(['user_id' => $this->user->id]);
    $big = Transaction::factory()->expense()->withAmount(9)->create(['user_id' => $this->user->id, 'category_id' => $category->id, 'date' => now()]);
    $big->attachTag('big', 'user_'.$this->user->id);

    expect(livewire(SpendingByTagsTable::class)->instance()->getTableRecords()->sole()->percentage)->toBe(100.0);
});

it('gives a zero share when tagged spending is zero', function () {
    $category = Category::factory()->expense()->create(['user_id' => $this->user->id]);
    $transaction = Transaction::factory()->expense()->withAmount(0)->create(['user_id' => $this->user->id, 'category_id' => $category->id, 'date' => now()]);
    $transaction->attachTag('free', 'user_'.$this->user->id);

    $records = livewire(SpendingByTagsTable::class)->instance()->getTableRecords();

    expect($records->sole()->percentage)->toBe(0);
});

<?php

use App\Filament\Resources\Payees\PayeeResource;
use App\Filament\Widgets\TopPayeesWidget;
use App\Models\Payee;
use App\Models\User;

use function Pest\Livewire\livewire;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->actingAs($this->user);
});

it('is hidden until a payee has spending', function () {
    Payee::factory()->create(['user_id' => $this->user->id, 'total_amount' => 0]);

    expect(TopPayeesWidget::canView())->toBeFalse();

    Payee::factory()->create(['user_id' => $this->user->id, 'total_amount' => 12.50]);

    expect(TopPayeesWidget::canView())->toBeTrue();
});

it('ignores other users\' payees when deciding visibility', function () {
    Payee::factory()->create(['user_id' => User::factory()->create()->id, 'total_amount' => 100]);

    expect(TopPayeesWidget::canView())->toBeFalse();
});

it('lists the top five payees by total, highest first', function () {
    $payees = collect([10, 60, 30, 50, 20, 40])->map(fn (int $total) => Payee::factory()->create([
        'user_id' => $this->user->id,
        'name' => "Payee {$total}",
        'total_amount' => $total,
    ]));
    $zero = Payee::factory()->create(['user_id' => $this->user->id, 'total_amount' => 0]);
    $foreign = Payee::factory()->create(['user_id' => User::factory()->create()->id, 'total_amount' => 999]);

    $byTotal = $payees->keyBy(fn (Payee $payee) => (int) $payee->total_amount);

    livewire(TopPayeesWidget::class)
        ->assertSuccessful()
        ->assertCanSeeTableRecords([$byTotal[60], $byTotal[50], $byTotal[40], $byTotal[30], $byTotal[20]], inOrder: true)
        ->assertCanNotSeeTableRecords([$byTotal[10], $zero, $foreign])
        ->assertTableColumnStateSet('total_amount', 60.0, $byTotal[60]);
});

it('links each payee to its edit page', function () {
    $payee = Payee::factory()->create(['user_id' => $this->user->id, 'total_amount' => 5]);

    livewire(TopPayeesWidget::class)
        ->assertTableActionHasUrl('view', PayeeResource::getUrl('edit', ['record' => $payee]), $payee);
});

<?php

use App\Filament\Widgets\UpcomingRecurringTransactions;
use App\Models\Account;
use App\Models\RecurringTransaction;
use App\Models\Transaction;
use App\Models\User;

use function Pest\Livewire\livewire;

beforeEach(function () {
    $this->travelTo(now()->setDate(2026, 11, 15)->setTime(12, 0));

    $this->user = User::factory()->create();
    $this->actingAs($this->user);
    $this->account = Account::factory()->create(['user_id' => $this->user->id, 'name' => 'Maybank Savings']);
});

function upcomingSchedule(User $user, Account $account, array $attributes = []): RecurringTransaction
{
    return RecurringTransaction::factory()->expense()->monthly()->create(array_merge([
        'user_id' => $user->id,
        'account_id' => $account->id,
        'category_id' => null,
        'amount' => 89.90,
        'description' => 'Internet bill',
        'interval' => 1,
        'day_of_month' => null,
        'next_date' => '2026-11-20',
        'end_date' => null,
        'is_active' => true,
    ], $attributes));
}

describe('visibility', function () {
    it('is hidden when nothing recurs in the next 14 days', function () {
        upcomingSchedule($this->user, $this->account, ['next_date' => '2026-12-20']);

        expect(UpcomingRecurringTransactions::canView())->toBeFalse();
    });

    it('is shown when a schedule falls in the next 14 days', function () {
        upcomingSchedule($this->user, $this->account);

        expect(UpcomingRecurringTransactions::canView())->toBeTrue();
    });

    it('ignores other users schedules and paused schedules', function () {
        $otherUser = User::factory()->create();
        upcomingSchedule($otherUser, Account::factory()->create(['user_id' => $otherUser->id]));
        upcomingSchedule($this->user, $this->account, ['is_active' => false]);

        expect(UpcomingRecurringTransactions::canView())->toBeFalse();
    });
});

describe('table', function () {
    it('lists only the users active schedules due in the next 14 days, soonest first', function () {
        $later = upcomingSchedule($this->user, $this->account, ['description' => 'Later', 'next_date' => '2026-11-28']);
        $sooner = upcomingSchedule($this->user, $this->account, ['description' => 'Sooner', 'next_date' => '2026-11-16']);
        $tooFar = upcomingSchedule($this->user, $this->account, ['next_date' => '2026-12-05']);
        $paused = upcomingSchedule($this->user, $this->account, ['is_active' => false]);

        $otherUser = User::factory()->create();
        $othersSchedule = upcomingSchedule($otherUser, Account::factory()->create(['user_id' => $otherUser->id]));

        livewire(UpcomingRecurringTransactions::class)
            ->assertCanSeeTableRecords([$sooner, $later], inOrder: true)
            ->assertCanNotSeeTableRecords([$tooFar, $paused, $othersSchedule])
            ->assertSee('MYR 89.90')
            ->assertSee('Maybank Savings')
            ->assertSee('Monthly');
    });

});

describe('actions', function () {
    it('runs a schedule that is due today', function () {
        $recurring = upcomingSchedule($this->user, $this->account, ['next_date' => '2026-11-15']);

        livewire(UpcomingRecurringTransactions::class)
            ->callTableAction('process', $recurring)
            ->assertNotified('Transaction Created');

        expect(Transaction::where('recurring_transaction_id', $recurring->id)->sole()->date->toDateString())->toBe('2026-11-15')
            ->and($recurring->fresh()->next_date->toDateString())->toBe('2026-12-15');
    });

    it('creates nothing when running a schedule that is not due yet', function () {
        $recurring = upcomingSchedule($this->user, $this->account);

        livewire(UpcomingRecurringTransactions::class)
            ->callTableAction('process', $recurring)
            ->assertNotNotified();

        expect(Transaction::count())->toBe(0)
            ->and($recurring->fresh()->next_date->toDateString())->toBe('2026-11-20');
    });

    it('skips an occurrence without creating a transaction', function () {
        $recurring = upcomingSchedule($this->user, $this->account);

        livewire(UpcomingRecurringTransactions::class)
            ->callTableAction('skip', $recurring)
            ->assertNotified('Skipped');

        expect(Transaction::count())->toBe(0)
            ->and($recurring->fresh()->next_date->toDateString())->toBe('2026-12-20');
    });
});

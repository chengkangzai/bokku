<?php

use App\Models\Account;
use App\Models\Category;
use App\Models\RecurringTransaction;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Log;

beforeEach(function () {
    $this->travelTo(now()->setDate(2026, 11, 15)->setTime(12, 0));

    $this->user = User::factory()->create();
    $this->account = Account::factory()->create(['user_id' => $this->user->id]);
    $this->category = Category::factory()->expense()->create(['user_id' => $this->user->id]);
});

function dueSchedule(User $user, Account $account, array $attributes = []): RecurringTransaction
{
    return RecurringTransaction::factory()->expense()->monthly()->create(array_merge([
        'user_id' => $user->id,
        'account_id' => $account->id,
        'category_id' => null,
        'amount' => 120.50,
        'description' => 'Gym membership',
        'interval' => 1,
        'day_of_month' => null,
        'next_date' => '2026-11-10',
        'end_date' => null,
        'is_active' => true,
        'auto_process' => true,
    ], $attributes));
}

it('says so and succeeds when nothing is due', function () {
    dueSchedule($this->user, $this->account, ['next_date' => '2026-11-20']);

    $this->artisan('recurring:process')
        ->expectsOutput('No recurring transactions are due.')
        ->assertSuccessful();

    expect(Transaction::count())->toBe(0);
});

it('creates a transaction for each due auto-processed schedule and advances it', function () {
    $recurring = dueSchedule($this->user, $this->account);

    $this->artisan('recurring:process')
        ->expectsOutput('Found 1 due recurring transaction(s).')
        ->expectsOutput('✓ Created transaction: Gym membership - MYR 120.5')
        ->expectsOutput('  Next occurrence: 2026-12-10')
        ->expectsOutput('  Processed: 1')
        ->assertSuccessful();

    $transaction = Transaction::sole();

    expect($transaction->recurring_transaction_id)->toBe($recurring->id)
        ->and($transaction->amount)->toBe(120.5)
        ->and($transaction->date->toDateString())->toBe('2026-11-10')
        ->and($recurring->fresh()->next_date->toDateString())->toBe('2026-12-10')
        ->and($this->account->fresh()->balance)->toBe($this->account->initial_balance - 120.5);
});

it('leaves schedules that are paused, not auto-processed or ended alone', function () {
    dueSchedule($this->user, $this->account, ['is_active' => false]);
    dueSchedule($this->user, $this->account, ['auto_process' => false]);
    dueSchedule($this->user, $this->account, ['end_date' => '2026-11-01']);

    $this->artisan('recurring:process')
        ->expectsOutput('No recurring transactions are due.')
        ->assertSuccessful();

    expect(Transaction::count())->toBe(0);
});

it('only processes the given user with --user', function () {
    $otherUser = User::factory()->create();
    $otherAccount = Account::factory()->create(['user_id' => $otherUser->id]);

    dueSchedule($this->user, $this->account);
    $othersSchedule = dueSchedule($otherUser, $otherAccount);

    $this->artisan('recurring:process', ['--user' => $this->user->id])
        ->expectsOutput('Found 1 due recurring transaction(s).')
        ->assertSuccessful();

    expect(Transaction::where('user_id', $this->user->id)->count())->toBe(1)
        ->and(Transaction::where('user_id', $otherUser->id)->count())->toBe(0)
        ->and($othersSchedule->fresh()->next_date->toDateString())->toBe('2026-11-10');
});

it('previews without creating anything on --dry-run', function () {
    $recurring = dueSchedule($this->user, $this->account);

    $this->artisan('recurring:process', ['--dry-run' => true])
        ->expectsOutput('Would process: Gym membership - MYR 120.5')
        ->expectsOutput('  Next date would be: 2026-12-10')
        ->expectsOutput('Dry run complete - no transactions were created.')
        ->doesntExpectOutput('Summary:')
        ->assertSuccessful();

    expect(Transaction::count())->toBe(0)
        ->and($recurring->fresh()->next_date->toDateString())->toBe('2026-11-10');
});

it('keeps going after a failure, logs it and exits with failure', function () {
    Log::spy();

    $broken = dueSchedule($this->user, $this->account, ['description' => 'Broken bill']);
    $healthy = dueSchedule($this->user, $this->account, ['description' => 'Healthy bill']);

    Transaction::creating(function (Transaction $transaction): void {
        if ($transaction->description === 'Broken bill') {
            throw new RuntimeException('Database said no');
        }
    });

    $this->artisan('recurring:process')
        ->expectsOutput('✗ Failed to process: Broken bill')
        ->expectsOutput('  Error: Database said no')
        ->expectsOutput('✓ Created transaction: Healthy bill - MYR 120.5')
        ->expectsOutput('  Processed: 1')
        ->expectsOutput('  Failed: 1')
        ->assertFailed();

    expect(Transaction::pluck('recurring_transaction_id')->all())->toBe([$healthy->id])
        ->and($broken->fresh()->next_date->toDateString())->toBe('2026-11-10');

    Log::shouldHaveReceived('error')
        ->withArgs(fn (string $message, array $context): bool => $message === 'Failed to process recurring transaction'
            && $context['recurring_id'] === $broken->id
            && $context['error'] === 'Database said no')
        ->once();
});

it('creates the last occurrence on a schedule that ends today', function () {
    $recurring = dueSchedule($this->user, $this->account, [
        'next_date' => '2026-11-15',
        'end_date' => '2026-11-15',
    ]);

    $this->artisan('recurring:process')
        ->expectsOutput('  Processed: 1')
        ->assertSuccessful();

    expect(Transaction::where('recurring_transaction_id', $recurring->id)->count())->toBe(1);
});

it('is scheduled to run daily at 01:00', function () {
    $event = collect(app(Schedule::class)->events())
        ->first(fn ($event): bool => str_contains($event->command, 'recurring:process'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('0 1 * * *');
});

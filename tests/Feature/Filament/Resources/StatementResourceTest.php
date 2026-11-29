<?php

use App\Filament\Resources\Statements\Pages\CreateStatement;
use App\Filament\Resources\Statements\Pages\ListStatements;
use App\Filament\Resources\Statements\Pages\ViewStatement;
use App\Filament\Resources\Statements\StatementResource;
use App\Models\Account;
use App\Models\Statement;
use App\Models\Transaction;
use App\Models\User;
use Filament\Actions\DeleteAction;

use function Pest\Livewire\livewire;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->actingAs($this->user);
    $this->card = Account::factory()->creditCard()->create(['user_id' => $this->user->id, 'initial_balance' => 0, 'currency' => 'MYR']);
    $this->charges = collect([[100, '2026-09-02'], [50, '2026-09-10']])->map(fn (array $row) => Transaction::factory()->expense()->withAmount($row[0])->create([
        'user_id' => $this->user->id, 'account_id' => $this->card->id, 'date' => $row[1],
    ]));
});

it('renders the pages', function () {
    $this->get(StatementResource::getUrl('index'))->assertSuccessful();
    $this->get(StatementResource::getUrl('create'))->assertSuccessful();
});

it('records a matching statement and reconciles its entries', function () {
    livewire(CreateStatement::class)
        ->fillForm([
            'account_id' => $this->card->id,
            'closing_date' => '2026-09-13',
            'closing_balance' => 150,
            'reference' => 'HLB Sep',
        ])
        ->call('create')
        ->assertHasNoFormErrors()
        ->assertNotified();

    $statement = Statement::sole();

    expect($statement->user_id)->toBe($this->user->id)
        ->and($statement->transactions()->count())->toBe(2)
        ->and(Transaction::where('is_reconciled', true)->count())->toBe(2);
});

it('reconciles only the ticked entries', function () {
    livewire(CreateStatement::class)
        ->fillForm([
            'account_id' => $this->card->id,
            'closing_date' => '2026-09-13',
            'closing_balance' => 150,
            'transaction_ids' => [$this->charges[0]->id],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect($this->charges[0]->refresh()->is_reconciled)->toBeTrue()
        ->and($this->charges[1]->refresh()->is_reconciled)->toBeFalse();
});

it('refuses a statement that does not match and shows the gap', function () {
    livewire(CreateStatement::class)
        ->fillForm([
            'account_id' => $this->card->id,
            'closing_date' => '2026-09-13',
            'closing_balance' => 172.20,
        ])
        ->call('create')
        ->assertNotified('Statement does not match');

    expect(Statement::count())->toBe(0)
        ->and(Transaction::where('is_reconciled', true)->count())->toBe(0);
});

it('only offers the users own accounts', function () {
    $foreign = Account::factory()->create();

    livewire(CreateStatement::class)
        ->fillForm(['account_id' => $foreign->id, 'closing_date' => '2026-09-13', 'closing_balance' => 0])
        ->call('create')
        ->assertHasFormErrors(['account_id']);
});

it('lists only the users statements', function () {
    $mine = Statement::factory()->create(['user_id' => $this->user->id, 'account_id' => $this->card->id]);
    $theirs = Statement::factory()->create();

    livewire(ListStatements::class)
        ->assertCanSeeTableRecords([$mine])
        ->assertCanNotSeeTableRecords([$theirs]);
});

it('deleting a statement unreconciles its entries', function () {
    livewire(CreateStatement::class)
        ->fillForm(['account_id' => $this->card->id, 'closing_date' => '2026-09-13', 'closing_balance' => 150])
        ->call('create');

    $statement = Statement::sole();

    livewire(ViewStatement::class, ['record' => $statement->getRouteKey()])
        ->callAction(DeleteAction::class);

    expect(Statement::count())->toBe(0)
        ->and(Transaction::where('is_reconciled', true)->count())->toBe(0)
        ->and(Transaction::whereNotNull('statement_id')->count())->toBe(0);
});

it('cannot view another users statement', function () {
    $theirs = Statement::factory()->create();

    $this->get(StatementResource::getUrl('view', ['record' => $theirs]))->assertNotFound();
});

describe('statement preview and duplicate dates', function () {
    beforeEach(function () {
        livewire(CreateStatement::class)
            ->fillForm(['account_id' => $this->card->id, 'closing_date' => '2026-09-13', 'closing_balance' => 150])
            ->call('create')
            ->assertHasNoFormErrors();

        Transaction::factory()->expense()->withAmount(30)->create([
            'user_id' => $this->user->id, 'account_id' => $this->card->id, 'date' => '2026-10-05',
        ]);
    });

    it('previews both the balance and continuity checks for the next statement', function () {
        livewire(CreateStatement::class)
            ->fillForm(['account_id' => $this->card->id, 'closing_date' => '2026-10-13', 'closing_balance' => 180])
            ->assertSee('✓ Bokku balance MYR 180.00 vs statement MYR 180.00 (difference 0.00).')
            ->assertSee('✓ Previous statement 2026-09-13 closed at MYR 150.00; plus these entries gives MYR 180.00 (difference 0.00).');
    });

    it('flags a broken chain in the continuity preview', function () {
        livewire(CreateStatement::class)
            ->fillForm(['account_id' => $this->card->id, 'closing_date' => '2026-10-13', 'closing_balance' => 200])
            ->assertSee('✗ Previous statement 2026-09-13 closed at MYR 150.00; plus these entries gives MYR 180.00');
    });

    it('explains in the preview why a statement date cannot be used', function () {
        livewire(CreateStatement::class)
            ->fillForm(['account_id' => $this->card->id, 'closing_date' => '2026-09-13', 'closing_balance' => 150])
            ->assertSee('A statement for this account already exists on 2026-09-13');
    });

    it('refuses to save a second statement on the same date', function () {
        livewire(CreateStatement::class)
            ->fillForm(['account_id' => $this->card->id, 'closing_date' => '2026-09-13', 'closing_balance' => 150])
            ->call('create')
            ->assertNotified('Statement could not be checked');

        expect(Statement::count())->toBe(1);
    });
});

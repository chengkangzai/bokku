<?php

use App\Enums\TransactionType;
use App\Filament\Resources\Transactions\Pages\CreateTransaction;
use App\Filament\Resources\Transactions\Pages\EditTransaction;
use App\Filament\Resources\Transactions\Pages\ListTransactions;
use App\Models\Account;
use App\Models\Category;
use App\Models\Payee;
use App\Models\Transaction;
use App\Models\User;
use Filament\Actions\DeleteAction;
use Filament\Actions\Testing\TestAction;

use function Pest\Livewire\livewire;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->actingAs($this->user);
    $this->account = Account::factory()->create(['user_id' => $this->user->id, 'initial_balance' => 1000, 'is_active' => true]);
    $this->other = Account::factory()->create(['user_id' => $this->user->id, 'initial_balance' => 1000, 'is_active' => true]);
});

describe('editing a reconciled transaction', function () {
    beforeEach(function () {
        $this->reconciled = Transaction::factory()->expense()->withAmount(50)->create([
            'user_id' => $this->user->id, 'account_id' => $this->account->id, 'is_reconciled' => true, 'date' => '2026-10-01', 'category_id' => null,
        ]);
    });

    it('locks money fields until force edit is switched on', function () {
        livewire(EditTransaction::class, ['record' => $this->reconciled->getRouteKey()])
            ->assertFormFieldIsDisabled('amount')
            ->assertFormFieldIsDisabled('account_id')
            ->assertFormFieldIsEnabled('notes')
            ->fillForm(['force_edit' => true])
            ->assertFormFieldIsEnabled('amount');
    });

    it('saves a money change with force edit', function () {
        livewire(EditTransaction::class, ['record' => $this->reconciled->getRouteKey()])
            ->fillForm(['force_edit' => true, 'amount' => 70])
            ->call('save')
            ->assertHasNoFormErrors();

        expect($this->reconciled->refresh()->amount)->toBe(70.0)
            ->and($this->account->refresh()->balance)->toBe(930.0);
    });

    it('saves notes without force edit', function () {
        livewire(EditTransaction::class, ['record' => $this->reconciled->getRouteKey()])
            ->fillForm(['notes' => 'checked'])
            ->call('save')
            ->assertHasNoFormErrors();

        expect($this->reconciled->refresh()->notes)->toBe('checked');
    });

    it('needs confirmation to delete it', function () {
        livewire(EditTransaction::class, ['record' => $this->reconciled->getRouteKey()])
            ->callAction(DeleteAction::class, ['confirm_reconciled' => false])
            ->assertHasActionErrors(['confirm_reconciled']);

        expect(Transaction::find($this->reconciled->id))->not->toBeNull();

        livewire(EditTransaction::class, ['record' => $this->reconciled->getRouteKey()])
            ->callAction(DeleteAction::class, ['confirm_reconciled' => true]);

        expect(Transaction::find($this->reconciled->id))->toBeNull();
    });
});

it('keeps the transfer source in sync when the from account changes', function () {
    $third = Account::factory()->create(['user_id' => $this->user->id, 'initial_balance' => 1000, 'is_active' => true]);
    $transfer = Transaction::factory()->transfer()->withAmount(100)->create([
        'user_id' => $this->user->id, 'account_id' => $this->account->id, 'from_account_id' => $this->account->id, 'to_account_id' => $this->other->id, 'category_id' => null,
    ]);

    livewire(EditTransaction::class, ['record' => $transfer->getRouteKey()])
        ->fillForm(['account_id' => $third->id])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($transfer->refresh()->from_account_id)->toBe($third->id)
        ->and($this->account->refresh()->balance)->toBe(1000.0)
        ->and($third->refresh()->balance)->toBe(900.0)
        ->and($this->other->refresh()->balance)->toBe(1100.0);
});

describe('bulk actions', function () {
    beforeEach(function () {
        $this->rows = Transaction::factory()->expense()->withAmount(10)->count(3)->create([
            'user_id' => $this->user->id, 'account_id' => $this->account->id,
        ]);
    });

    it('updates category, payee and tags of the selected rows', function () {
        $category = Category::factory()->create(['user_id' => $this->user->id, 'type' => 'expense']);
        $payee = Payee::factory()->create(['user_id' => $this->user->id]);

        livewire(ListTransactions::class)
            ->selectTableRecords($this->rows->modelKeys())
            ->callAction(TestAction::make('bulk_update')->table()->bulk(), [
                'category_id' => $category->id,
                'payee_id' => $payee->id,
                'add_tags' => ['travel'],
            ])
            ->assertHasNoActionErrors();

        $this->rows->each(fn (Transaction $row) => expect($row->refresh())
            ->category_id->toBe($category->id)
            ->payee_id->toBe($payee->id));
    });

    it('reconciles and unreconciles the selected rows', function () {
        livewire(ListTransactions::class)
            ->selectTableRecords($this->rows->modelKeys())
            ->callAction(TestAction::make('reconcile')->table()->bulk());

        expect(Transaction::where('is_reconciled', true)->count())->toBe(3);

        livewire(ListTransactions::class)
            ->selectTableRecords($this->rows->modelKeys())
            ->callAction(TestAction::make('unreconcile')->table()->bulk());

        expect(Transaction::where('is_reconciled', true)->count())->toBe(0);
    });

    it('skips reconciled rows when bulk deleting unless asked to include them', function () {
        $this->rows->first()->update(['is_reconciled' => true]);

        livewire(ListTransactions::class)
            ->selectTableRecords($this->rows->modelKeys())
            ->callAction(TestAction::make('delete_selected')->table()->bulk(), ['include_reconciled' => false]);

        expect(Transaction::pluck('id')->all())->toBe([$this->rows->first()->id]);

        livewire(ListTransactions::class)
            ->selectTableRecords([$this->rows->first()->id])
            ->callAction(TestAction::make('delete_selected')->table()->bulk(), ['include_reconciled' => true]);

        expect(Transaction::count())->toBe(0)
            ->and($this->account->refresh()->balance)->toBe(1000.0);
    });
});

it('stores card fields and a refund link from the form', function () {
    $charge = Transaction::factory()->expense()->withAmount(89.90)->create(['user_id' => $this->user->id, 'account_id' => $this->account->id]);
    $refund = Transaction::factory()->income()->withAmount(89.90)->create(['user_id' => $this->user->id, 'account_id' => $this->account->id, 'category_id' => null]);

    livewire(EditTransaction::class, ['record' => $refund->getRouteKey()])
        ->fillForm([
            'posting_date' => '2026-10-03',
            'original_amount' => 20,
            'original_currency' => 'USD',
            'refund_of_id' => $charge->id,
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($refund->refresh())
        ->posting_date->toDateString()->toBe('2026-10-03')
        ->original_amount->toBe(20.0)
        ->original_currency->toBe('USD')
        ->refund_of_id->toBe($charge->id);
});

it('sets the transfer source when a transfer is created in the UI', function () {
    livewire(CreateTransaction::class)
        ->fillForm([
            'type' => TransactionType::Transfer,
            'amount' => 100,
            'date' => now()->toDateString(),
            'description' => 'To savings',
            'account_id' => $this->account->id,
            'to_account_id' => $this->other->id,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Transaction::where('description', 'To savings')->sole()->from_account_id)->toBe($this->account->id);
});

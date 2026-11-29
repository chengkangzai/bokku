<?php

use App\Enums\TransactionType;
use App\Filament\Resources\Transactions\Pages\CreateTransaction;
use App\Filament\Resources\Transactions\Pages\ListTransactions;
use App\Filament\Resources\Transactions\TransactionResource;
use App\Models\Account;
use App\Models\Budget;
use App\Models\Category;
use App\Models\Payee;
use App\Models\Transaction;
use App\Models\TransactionRule;
use App\Models\User;
use Filament\Actions\Testing\TestAction;

use function Pest\Livewire\livewire;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->actingAs($this->user);

    $this->account = Account::factory()->create(['user_id' => $this->user->id, 'name' => 'Maybank', 'balance' => 500, 'currency' => 'MYR']);
    $this->savings = Account::factory()->create(['user_id' => $this->user->id, 'name' => 'Wise']);
    $this->transport = Category::factory()->expense()->create(['user_id' => $this->user->id, 'name' => 'Transport']);

    $this->grabRule = TransactionRule::factory()->create([
        'user_id' => $this->user->id,
        'name' => 'Grab to transport',
        'apply_to' => 'all',
        'is_active' => true,
        'conditions' => [['field' => 'description', 'operator' => 'contains', 'value' => 'GRAB']],
        'actions' => [['type' => 'set_category', 'category_id' => $this->transport->id]],
    ]);
});

function uncategorisedExpense(string $description): Transaction
{
    return Transaction::withoutEvents(fn () => Transaction::factory()->expense()->create([
        'user_id' => test()->user->id,
        'account_id' => test()->account->id,
        'category_id' => null,
        'description' => $description,
    ]));
}

describe('matching rules preview', function () {
    it('names the rules that will apply to the new transaction', function () {
        livewire(CreateTransaction::class)
            ->fillForm(['type' => TransactionType::Expense, 'description' => 'GRAB ride home', 'amount' => 18])
            ->assertSee('✓ Will apply: Grab to transport');
    });

    it('says when no rule matches', function () {
        livewire(CreateTransaction::class)
            ->fillForm(['type' => TransactionType::Expense, 'description' => 'Bookshop', 'amount' => 18])
            ->assertSee('No matching rules found');
    });

    it('ignores inactive rules and rules for another type', function () {
        $this->grabRule->update(['is_active' => false]);
        TransactionRule::factory()->create([
            'user_id' => $this->user->id,
            'name' => 'Income only',
            'apply_to' => 'income',
            'is_active' => true,
            'conditions' => [['field' => 'description', 'operator' => 'contains', 'value' => 'GRAB']],
            'actions' => [['type' => 'add_tag', 'tag' => 'x']],
        ]);

        livewire(CreateTransaction::class)
            ->fillForm(['type' => TransactionType::Expense, 'description' => 'GRAB ride home', 'amount' => 18])
            ->assertSee('No matching rules found');
    });

    it('ignores other users rules', function () {
        $this->grabRule->update(['user_id' => User::factory()->create()->id]);

        livewire(CreateTransaction::class)
            ->fillForm(['type' => TransactionType::Expense, 'description' => 'GRAB ride home', 'amount' => 18])
            ->assertSee('No matching rules found');
    });
});

describe('apply rules actions', function () {
    it('applies matching rules to one transaction', function () {
        $transaction = uncategorisedExpense('GRAB airport');

        livewire(ListTransactions::class)
            ->callAction(TestAction::make('apply_rules')->table($transaction))
            ->assertNotified('Rules Applied');

        expect($transaction->refresh())
            ->category_id->toBe($this->transport->id)
            ->applied_rule_id->toBe($this->grabRule->id);
    });

    it('warns when no rule matches the transaction', function () {
        $transaction = uncategorisedExpense('Bookshop');

        livewire(ListTransactions::class)
            ->callAction(TestAction::make('apply_rules')->table($transaction))
            ->assertNotified('No Rules Applied');

        expect($transaction->refresh()->applied_rule_id)->toBeNull();
    });

    it('hides the action once a rule has been applied', function () {
        $transaction = uncategorisedExpense('GRAB airport');
        $transaction->update(['applied_rule_id' => $this->grabRule->id]);

        livewire(ListTransactions::class)
            ->assertActionHidden(TestAction::make('apply_rules')->table($transaction));
    });

    it('applies rules in bulk and counts what it skipped', function () {
        $matching = uncategorisedExpense('GRAB office');
        $unmatched = uncategorisedExpense('Bookshop');
        $alreadyRuled = uncategorisedExpense('GRAB again');
        $alreadyRuled->update(['applied_rule_id' => $this->grabRule->id]);

        livewire(ListTransactions::class)
            ->selectTableRecords([$matching->id, $unmatched->id, $alreadyRuled->id])
            ->callAction(TestAction::make('apply_rules_bulk')->table()->bulk())
            ->assertNotified('Rules Applied');

        expect($matching->refresh()->category_id)->toBe($this->transport->id)
            ->and($unmatched->refresh()->applied_rule_id)->toBeNull()
            ->and($alreadyRuled->refresh()->category_id)->toBeNull();
    });
});

describe('form hints', function () {
    it('shows the balance after an expense', function () {
        livewire(CreateTransaction::class)
            ->fillForm(['type' => TransactionType::Expense, 'account_id' => $this->account->id, 'amount' => 120])
            ->assertSee('Current balance: MYR 500.00 → After transaction: MYR 380.00');
    });

    it('shows no balance hint for an account that does not exist', function () {
        livewire(CreateTransaction::class)
            ->fillForm(['type' => TransactionType::Expense, 'account_id' => 999999, 'amount' => 120])
            ->assertDontSee('Current balance');
    });

    it('does not reveal another users account balance', function () {
        $foreign = Account::factory()->create(['balance' => 98765.43, 'currency' => 'MYR']);

        livewire(CreateTransaction::class)
            ->fillForm(['type' => TransactionType::Expense, 'account_id' => $foreign->id, 'amount' => 1])
            ->assertDontSee('98,765.43');
    });

    it('does not reveal another users category budget', function () {
        $stranger = User::factory()->create();
        $foreignCategory = Category::factory()->expense()->create(['user_id' => $stranger->id]);
        Budget::factory()->create([
            'user_id' => $stranger->id,
            'category_id' => $foreignCategory->id,
            'amount' => 4321,
            'period' => 'monthly',
            'start_date' => now()->startOfMonth(),
        ]);

        livewire(CreateTransaction::class)
            ->fillForm(['type' => TransactionType::Expense, 'category_id' => $foreignCategory->id, 'amount' => 5000])
            ->assertDontSee('679.00 over your', escape: false);
    });

    it('fills the default category from the users own payee', function () {
        $payee = Payee::factory()->create(['user_id' => $this->user->id, 'default_category_id' => $this->transport->id]);

        livewire(CreateTransaction::class)
            ->fillForm(['type' => TransactionType::Expense, 'payee_id' => $payee->id])
            ->assertSchemaStateSet(['category_id' => $this->transport->id]);
    });

    it('ignores another users payee default category', function () {
        $stranger = User::factory()->create();
        $foreignCategory = Category::factory()->expense()->create(['user_id' => $stranger->id]);
        $foreignPayee = Payee::factory()->create(['user_id' => $stranger->id, 'default_category_id' => $foreignCategory->id]);

        livewire(CreateTransaction::class)
            ->fillForm(['type' => TransactionType::Expense, 'payee_id' => $foreignPayee->id])
            ->assertSchemaStateSet(['category_id' => null]);
    });

    it('warns when an expense pushes a category over its budget', function () {
        Budget::factory()->create([
            'user_id' => $this->user->id,
            'category_id' => $this->transport->id,
            'amount' => 100,
            'period' => 'monthly',
            'start_date' => now()->startOfMonth(),
        ]);

        $warning = $this->transport->getBudgetWarning(150);

        expect($warning)->not->toBeNull();

        livewire(CreateTransaction::class)
            ->fillForm(['type' => TransactionType::Expense, 'category_id' => $this->transport->id, 'amount' => 150])
            ->assertSee($warning);
    });

    it('shows no budget hint for a category that does not exist', function () {
        livewire(CreateTransaction::class)
            ->fillForm(['type' => TransactionType::Expense, 'category_id' => 999999, 'amount' => 150])
            ->assertOk()
            ->assertDontSee('budget');
    });
});

it('creates a new category from the transaction form with the chosen type', function () {
    livewire(CreateTransaction::class)
        ->fillForm(['type' => TransactionType::Income])
        ->callAction(TestAction::make('createOption')->schemaComponent('category_id'), [
            'name' => 'Side gigs',
            'color' => '#22c55e',
        ])
        ->assertHasNoFormErrors();

    $category = Category::where('name', 'Side gigs')->sole();

    expect($category->user_id)->toBe($this->user->id)
        ->and($category->type)->toBe('income');
});

it('lists transfers with no category choices', function () {
    $transfer = Transaction::factory()->transfer()->create([
        'user_id' => $this->user->id,
        'account_id' => $this->account->id,
        'from_account_id' => $this->account->id,
        'to_account_id' => $this->savings->id,
        'category_id' => null,
    ]);

    $component = livewire(ListTransactions::class)->assertCanSeeTableRecords([$transfer]);

    $column = $component->instance()->getTable()->getColumn('category_id')->record($transfer);

    expect($column->getOptions())->toBe([])
        ->and($column->isDisabled())->toBeTrue();
});

it('shows both sides of a transfer in spotlight results', function () {
    Transaction::factory()->transfer()->create([
        'user_id' => $this->user->id,
        'account_id' => $this->account->id,
        'from_account_id' => $this->account->id,
        'to_account_id' => $this->savings->id,
        'description' => 'Move to savings',
    ]);

    $result = TransactionResource::getGlobalSearchResults('Move to savings')->sole();

    expect($result->details['Account'])->toBe('Maybank → Wise');
});

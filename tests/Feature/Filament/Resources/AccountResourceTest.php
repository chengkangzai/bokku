<?php

use App\Filament\Resources\Accounts\AccountResource;
use App\Filament\Resources\Accounts\Pages\CreateAccount;
use App\Filament\Resources\Accounts\Pages\EditAccount;
use App\Filament\Resources\Accounts\Pages\ListAccounts;
use App\Filament\Resources\Accounts\RelationManagers\TransactionsRelationManager;
use App\Filament\Resources\Accounts\Widgets\NetWorthOverview;
use App\Models\Account;
use App\Models\Transaction;
use App\Models\User;
use Filament\Actions\Testing\TestAction;

use function Pest\Livewire\livewire;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->actingAs($this->user);
});

describe('AccountResource Page Rendering', function () {
    it('can render index page', function () {
        $this->get(AccountResource::getUrl('index'))->assertSuccessful();
    });

    it('can render create page', function () {
        $this->get(AccountResource::getUrl('create'))->assertSuccessful();
    });

    it('can render edit page', function () {
        $account = Account::factory()->create(['user_id' => $this->user->id]);

        $this->get(AccountResource::getUrl('edit', ['record' => $account]))->assertSuccessful();
    });

    it('registers the net worth widget as a list page header widget', function () {
        expect(AccountResource::getWidgets())->toContain(NetWorthOverview::class);

        livewire(ListAccounts::class)
            ->assertSuccessful()
            ->assertSeeLivewire(NetWorthOverview::class);
    });
});

describe('AccountResource CRUD Operations', function () {
    it('can create account', function () {
        $newData = Account::factory()->make(['user_id' => $this->user->id]);

        livewire(CreateAccount::class)
            ->fillForm([
                'name' => $newData->name,
                'type' => $newData->type,
                'initial_balance' => $newData->initial_balance,
                'currency' => $newData->currency,
                'account_number' => $newData->account_number,
                'color' => $newData->color,
                'notes' => $newData->notes,
                'is_active' => $newData->is_active,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas(Account::class, [
            'name' => $newData->name,
            'type' => $newData->type,
            'currency' => $newData->currency,
            'user_id' => $this->user->id,
            'balance' => round($newData->initial_balance * 100), // DB stores cents
        ]);
    });

    it('can create account with different types', function () {
        $accountTypes = ['bank', 'cash', 'credit_card', 'loan'];

        foreach ($accountTypes as $type) {
            $accountData = Account::factory()->make([
                'user_id' => $this->user->id,
                'type' => $type,
                'name' => "Test {$type} Account",
            ]);

            livewire(CreateAccount::class)
                ->fillForm([
                    'name' => $accountData->name,
                    'type' => $accountData->type,
                    'initial_balance' => $accountData->initial_balance,
                    'currency' => $accountData->currency,
                    'color' => $accountData->color,
                    'is_active' => $accountData->is_active,
                ])
                ->call('create')
                ->assertHasNoFormErrors();

            $this->assertDatabaseHas(Account::class, [
                'name' => $accountData->name,
                'type' => $type,
                'user_id' => $this->user->id,
            ]);
        }
    });

    it('can validate required fields on create', function () {
        livewire(CreateAccount::class)
            ->fillForm([
                'name' => '',
                'type' => '',
                'currency' => '',
            ])
            ->call('create')
            ->assertHasFormErrors(['name' => 'required', 'type' => 'required', 'currency' => 'required']);
    });

    it('can retrieve account data for editing', function () {
        $account = Account::factory()->create(['user_id' => $this->user->id]);

        livewire(EditAccount::class, ['record' => $account->getRouteKey()])
            ->assertFormSet([
                'name' => $account->name,
                'type' => $account->type,
                'initial_balance' => $account->initial_balance,
                'currency' => $account->currency,
                'account_number' => $account->account_number,
                'color' => $account->color,
                'notes' => $account->notes,
                'is_active' => $account->is_active,
            ]);
    });

    it('can save updated account data', function () {
        $account = Account::factory()->create(['user_id' => $this->user->id]);
        $newData = Account::factory()->make(['user_id' => $this->user->id]);

        livewire(EditAccount::class, ['record' => $account->getRouteKey()])
            ->fillForm([
                'name' => $newData->name,
                'type' => $newData->type,
                'currency' => $newData->currency,
                'account_number' => $newData->account_number,
                'color' => $newData->color,
                'notes' => $newData->notes,
                'is_active' => $newData->is_active,
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        expect($account->refresh())
            ->name->toBe($newData->name)
            ->type->toBe($newData->type)
            ->currency->toBe($newData->currency)
            ->account_number->toBe($newData->account_number)
            ->color->toBe($newData->color)
            ->notes->toBe($newData->notes)
            ->is_active->toBe($newData->is_active);
    });

    it('can edit a liability account with a zero initial balance', function () {
        $account = Account::factory()->creditCard()->create([
            'user_id' => $this->user->id,
            'initial_balance' => 0,
        ]);

        livewire(EditAccount::class, ['record' => $account->getRouteKey()])
            ->fillForm([
                'name' => 'Renamed Credit Card',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        expect($account->refresh())
            ->name->toBe('Renamed Credit Card')
            ->initial_balance->toBe(0.0);
    });

    it('can create an account with a positive initial balance', function () {
        livewire(CreateAccount::class)
            ->fillForm([
                'name' => 'New Savings',
                'type' => 'bank',
                'initial_balance' => 5000,
                'currency' => 'MYR',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas(Account::class, [
            'name' => 'New Savings',
            'user_id' => $this->user->id,
            'initial_balance' => 500000,
        ]);
    });
});

describe('AccountResource Table Functionality', function () {
    it('can list user accounts', function () {
        $userAccounts = Account::factory()->count(3)->create(['user_id' => $this->user->id]);
        Account::factory()->count(2)->create(); // Other user accounts

        livewire(ListAccounts::class)
            ->assertCanSeeTableRecords($userAccounts)
            ->assertCountTableRecords(3);
    });

    it('cannot see other users accounts', function () {
        $userAccounts = Account::factory()->count(2)->create(['user_id' => $this->user->id]);
        $otherUserAccounts = Account::factory()->count(3)->create();

        livewire(ListAccounts::class)
            ->assertCanSeeTableRecords($userAccounts)
            ->assertCanNotSeeTableRecords($otherUserAccounts)
            ->assertCountTableRecords(2);
    });

    it('can search accounts by name', function () {
        $searchableAccount = Account::factory()->create([
            'user_id' => $this->user->id,
            'name' => 'Special Savings Account',
        ]);
        Account::factory()->count(2)->create(['user_id' => $this->user->id]);

        livewire(ListAccounts::class)
            ->searchTable('Special')
            ->assertCanSeeTableRecords([$searchableAccount])
            ->assertCountTableRecords(1);
    });

    it('can filter accounts by type', function () {
        $bankAccounts = Account::factory()->count(2)->create([
            'user_id' => $this->user->id,
            'type' => 'bank',
        ]);
        Account::factory()->count(2)->create([
            'user_id' => $this->user->id,
            'type' => 'cash',
        ]);

        livewire(ListAccounts::class)
            ->filterTable('type', 'bank')
            ->assertCanSeeTableRecords($bankAccounts)
            ->assertCountTableRecords(2);
    });

    it('can filter accounts by active status', function () {
        $activeAccounts = Account::factory()->count(2)->create([
            'user_id' => $this->user->id,
            'is_active' => true,
        ]);
        Account::factory()->count(2)->create([
            'user_id' => $this->user->id,
            'is_active' => false,
        ]);

        livewire(ListAccounts::class)
            ->filterTable('is_active', true)
            ->assertCanSeeTableRecords($activeAccounts)
            ->assertCountTableRecords(2);
    });

    it('hides inactive accounts by default', function () {
        $activeAccounts = Account::factory()->count(2)->create([
            'user_id' => $this->user->id,
            'is_active' => true,
        ]);
        $inactiveAccounts = Account::factory()->count(2)->create([
            'user_id' => $this->user->id,
            'is_active' => false,
        ]);

        livewire(ListAccounts::class)
            ->assertCanSeeTableRecords($activeAccounts)
            ->assertCanNotSeeTableRecords($inactiveAccounts)
            ->assertCountTableRecords(2);
    });

    it('can show all accounts when active filter cleared', function () {
        Account::factory()->count(2)->create([
            'user_id' => $this->user->id,
            'is_active' => true,
        ]);
        Account::factory()->count(2)->create([
            'user_id' => $this->user->id,
            'is_active' => false,
        ]);

        livewire(ListAccounts::class)
            ->filterTable('is_active', null)
            ->assertCountTableRecords(4);
    });

    it('can sort accounts by name', function () {
        $accountA = Account::factory()->create([
            'user_id' => $this->user->id,
            'name' => 'Alpha Account',
        ]);
        $accountB = Account::factory()->create([
            'user_id' => $this->user->id,
            'name' => 'Beta Account',
        ]);
        $accountC = Account::factory()->create([
            'user_id' => $this->user->id,
            'name' => 'Gamma Account',
        ]);

        livewire(ListAccounts::class)
            ->sortTable('name')
            ->assertCanSeeTableRecords([$accountA, $accountB, $accountC], inOrder: true);
    });

    it('lists accounts by their manual sort order regardless of type', function () {
        $loan = Account::factory()->loan()->create([
            'user_id' => $this->user->id,
            'sort_order' => 0,
        ]);
        $creditCard = Account::factory()->creditCard()->create([
            'user_id' => $this->user->id,
            'sort_order' => 1,
        ]);
        $bank = Account::factory()->create([
            'user_id' => $this->user->id,
            'type' => 'bank',
            'sort_order' => 2,
        ]);

        livewire(ListAccounts::class)
            ->assertCanSeeTableRecords([$loan, $creditCard, $bank], inOrder: true);
    });

    it('can render account columns', function () {
        Account::factory()->count(3)->create(['user_id' => $this->user->id]);

        livewire(ListAccounts::class)
            ->assertCanRenderTableColumn('name')
            ->assertCanRenderTableColumn('type')
            ->assertCanRenderTableColumn('balance')
            ->assertCanRenderTableColumn('currency')
            ->assertCanRenderTableColumn('is_active');
    });
});

describe('AccountResource User Data Scoping', function () {
    it('only shows accounts for authenticated user', function () {
        $user1 = User::factory()->create();
        $user2 = User::factory()->create();

        $user1Accounts = Account::factory()->count(2)->create(['user_id' => $user1->id]);
        $user2Accounts = Account::factory()->count(3)->create(['user_id' => $user2->id]);

        // Test as user1
        $this->actingAs($user1);
        livewire(ListAccounts::class)
            ->assertCanSeeTableRecords($user1Accounts)
            ->assertCanNotSeeTableRecords($user2Accounts)
            ->assertCountTableRecords(2);

        // Test as user2
        $this->actingAs($user2);
        livewire(ListAccounts::class)
            ->assertCanSeeTableRecords($user2Accounts)
            ->assertCanNotSeeTableRecords($user1Accounts)
            ->assertCountTableRecords(3);
    });

    it('prevents editing other users accounts', function () {
        $otherUser = User::factory()->create();
        $otherAccount = Account::factory()->create(['user_id' => $otherUser->id]);

        $this->get(AccountResource::getUrl('edit', ['record' => $otherAccount]))
            ->assertNotFound();
    });
});

describe('AccountResource Balance Adjustment', function () {
    it('has disabled initial_balance field on edit page', function () {
        $account = Account::factory()->create(['user_id' => $this->user->id]);

        livewire(EditAccount::class, ['record' => $account->getRouteKey()])
            ->assertFormFieldIsDisabled('initial_balance');
    });

    it('can adjust account balance with positive adjustment', function () {
        $account = Account::factory()->create([
            'user_id' => $this->user->id,
            'initial_balance' => 1000.00,
            'balance' => 1000.00,
        ]);

        $newBalance = 1500.00;
        $adjustmentNote = 'Bank reconciliation adjustment';

        livewire(EditAccount::class, ['record' => $account->getRouteKey()])
            ->callAction(
                TestAction::make('adjustBalance')->schemaComponent('initial_balance'),
                data: [
                    'new_balance' => $newBalance,
                    'adjustment_note' => $adjustmentNote,
                ]
            )
            ->assertHasNoActionErrors()
            ->assertNotified();

        // Check that adjustment transaction was created
        $this->assertDatabaseHas('transactions', [
            'user_id' => $this->user->id,
            'account_id' => $account->id,
            'type' => 'income',
            'amount' => 50000, // 500.00 * 100 (stored in cents)
            'description' => "Balance Adjustment: {$adjustmentNote}",
        ]);

        // Check that account balance was updated
        expect($account->refresh()->balance)->toBe(1500.00);
    });

    it('adjusts a liability balance with the inverted transaction type', function () {
        $loan = Account::factory()->loan()->create([
            'user_id' => $this->user->id,
            'initial_balance' => 1000.00,
            'balance' => 1000.00,
        ]);

        livewire(EditAccount::class, ['record' => $loan->getRouteKey()])
            ->callAction(
                TestAction::make('adjustBalance')->schemaComponent('initial_balance'),
                data: [
                    'new_balance' => 900.00,
                    'adjustment_note' => 'Statement reconciliation',
                ]
            )
            ->assertHasNoActionErrors()
            ->assertNotified();

        $this->assertDatabaseHas('transactions', [
            'user_id' => $this->user->id,
            'account_id' => $loan->id,
            'type' => 'income',
            'amount' => 10000,
        ]);

        expect($loan->refresh()->balance)->toBe(900.00);
    });

    it('can adjust account balance with negative adjustment', function () {
        $account = Account::factory()->create([
            'user_id' => $this->user->id,
            'initial_balance' => 1000.00,
            'balance' => 1000.00,
        ]);

        $newBalance = 750.00;
        $adjustmentNote = 'Correction for duplicate transaction';

        livewire(EditAccount::class, ['record' => $account->getRouteKey()])
            ->callAction(
                TestAction::make('adjustBalance')->schemaComponent('initial_balance'),
                data: [
                    'new_balance' => $newBalance,
                    'adjustment_note' => $adjustmentNote,
                ]
            )
            ->assertHasNoActionErrors()
            ->assertNotified();

        // Check that adjustment transaction was created
        $this->assertDatabaseHas('transactions', [
            'user_id' => $this->user->id,
            'account_id' => $account->id,
            'type' => 'expense',
            'amount' => 25000, // 250.00 * 100 (stored in cents)
            'description' => "Balance Adjustment: {$adjustmentNote}",
        ]);

        // Check that account balance was updated
        expect($account->refresh()->balance)->toBe(750.00);
    });

    it('shows warning when adjustment amount is zero', function () {
        $account = Account::factory()->create([
            'user_id' => $this->user->id,
            'initial_balance' => 1000.00,
            'balance' => 1000.00,
        ]);

        livewire(EditAccount::class, ['record' => $account->getRouteKey()])
            ->callAction(
                TestAction::make('adjustBalance')->schemaComponent('initial_balance'),
                data: [
                    'new_balance' => 1000.00, // Same as current balance
                    'adjustment_note' => 'No change needed',
                ]
            )
            ->assertHasNoActionErrors()
            ->assertNotified(); // Should show warning notification

        // Check that no transaction was created
        $this->assertDatabaseMissing('transactions', [
            'account_id' => $account->id,
            'description' => 'Balance Adjustment: No change needed',
        ]);

        // Balance should remain unchanged
        expect($account->refresh()->balance)->toBe(1000.00);
    });

    it('can adjust balance without a note', function () {
        $account = Account::factory()->create([
            'user_id' => $this->user->id,
            'initial_balance' => 1000.00,
            'balance' => 1000.00,
        ]);

        livewire(EditAccount::class, ['record' => $account->getRouteKey()])
            ->callAction(
                TestAction::make('adjustBalance')->schemaComponent('initial_balance'),
                data: [
                    'new_balance' => 1200.00,
                    'adjustment_note' => '', // Empty note
                ]
            )
            ->assertHasNoActionErrors()
            ->assertNotified();

        // Check that adjustment transaction was created with default message
        $this->assertDatabaseHas('transactions', [
            'user_id' => $this->user->id,
            'account_id' => $account->id,
            'type' => 'income',
            'amount' => 20000, // 200.00 * 100 (stored in cents)
            'description' => 'Balance Adjustment: Manual balance adjustment',
        ]);

        expect($account->refresh()->balance)->toBe(1200.00);
    });

    it('preserves initial_balance when adjusting balance', function () {
        $account = Account::factory()->create([
            'user_id' => $this->user->id,
            'initial_balance' => 1000.00,
            'balance' => 1000.00,
        ]);

        $originalInitialBalance = $account->initial_balance;

        livewire(EditAccount::class, ['record' => $account->getRouteKey()])
            ->callAction(
                TestAction::make('adjustBalance')->schemaComponent('initial_balance'),
                data: [
                    'new_balance' => 1300.00,
                    'adjustment_note' => 'Test adjustment',
                ]
            );

        // Initial balance should remain unchanged
        expect($account->refresh()->initial_balance)->toBe($originalInitialBalance);
    });
});

describe('AccountResource TransactionsRelationManager', function () {
    it('shows regular transactions for the account', function () {
        $account = Account::factory()->create(['user_id' => $this->user->id]);

        $incomeTransaction = Transaction::factory()->income()->create([
            'user_id' => $this->user->id,
            'account_id' => $account->id,
            'description' => 'Salary',
        ]);

        $expenseTransaction = Transaction::factory()->expense()->create([
            'user_id' => $this->user->id,
            'account_id' => $account->id,
            'description' => 'Groceries',
        ]);

        livewire(TransactionsRelationManager::class, [
            'ownerRecord' => $account,
            'pageClass' => EditAccount::class,
        ])
            ->assertCanSeeTableRecords([$incomeTransaction, $expenseTransaction])
            ->assertCountTableRecords(2);
    });

    it('shows outgoing transfers from the account', function () {
        $fromAccount = Account::factory()->create(['user_id' => $this->user->id, 'name' => 'Checking']);
        $toAccount = Account::factory()->create(['user_id' => $this->user->id, 'name' => 'Savings']);

        $transferTransaction = Transaction::factory()->transfer()->create([
            'user_id' => $this->user->id,
            'account_id' => $fromAccount->id,
            'from_account_id' => $fromAccount->id,
            'to_account_id' => $toAccount->id,
            'description' => 'Transfer to savings',
        ]);

        livewire(TransactionsRelationManager::class, [
            'ownerRecord' => $fromAccount,
            'pageClass' => EditAccount::class,
        ])
            ->assertCanSeeTableRecords([$transferTransaction])
            ->assertCountTableRecords(1);
    });

    it('shows incoming transfers to the account', function () {
        $fromAccount = Account::factory()->create(['user_id' => $this->user->id, 'name' => 'Checking']);
        $toAccount = Account::factory()->create(['user_id' => $this->user->id, 'name' => 'Savings']);

        $transferTransaction = Transaction::factory()->transfer()->create([
            'user_id' => $this->user->id,
            'account_id' => $fromAccount->id,
            'from_account_id' => $fromAccount->id,
            'to_account_id' => $toAccount->id,
            'description' => 'Transfer from checking',
        ]);

        livewire(TransactionsRelationManager::class, [
            'ownerRecord' => $toAccount,
            'pageClass' => EditAccount::class,
        ])
            ->assertCanSeeTableRecords([$transferTransaction])
            ->assertCountTableRecords(1);
    });

    it('shows all related transactions including regular and transfers', function () {
        $account = Account::factory()->create(['user_id' => $this->user->id, 'name' => 'Main Account']);
        $otherAccount = Account::factory()->create(['user_id' => $this->user->id, 'name' => 'Secondary Account']);

        // Regular transaction
        $expense = Transaction::factory()->expense()->create([
            'user_id' => $this->user->id,
            'account_id' => $account->id,
            'description' => 'Purchase',
        ]);

        // Outgoing transfer
        $transferOut = Transaction::factory()->transfer()->create([
            'user_id' => $this->user->id,
            'account_id' => $account->id,
            'from_account_id' => $account->id,
            'to_account_id' => $otherAccount->id,
            'description' => 'Transfer out',
        ]);

        // Incoming transfer
        $transferIn = Transaction::factory()->transfer()->create([
            'user_id' => $this->user->id,
            'account_id' => $otherAccount->id,
            'from_account_id' => $otherAccount->id,
            'to_account_id' => $account->id,
            'description' => 'Transfer in',
        ]);

        livewire(TransactionsRelationManager::class, [
            'ownerRecord' => $account,
            'pageClass' => EditAccount::class,
        ])
            ->assertCanSeeTableRecords([$expense, $transferOut, $transferIn])
            ->assertCountTableRecords(3);
    });

    it('does not show transactions from other accounts', function () {
        $account = Account::factory()->create(['user_id' => $this->user->id]);
        $otherAccount = Account::factory()->create(['user_id' => $this->user->id]);

        $accountTransaction = Transaction::factory()->expense()->create([
            'user_id' => $this->user->id,
            'account_id' => $account->id,
            'description' => 'My transaction',
        ]);

        $otherTransaction = Transaction::factory()->expense()->create([
            'user_id' => $this->user->id,
            'account_id' => $otherAccount->id,
            'description' => 'Other transaction',
        ]);

        livewire(TransactionsRelationManager::class, [
            'ownerRecord' => $account,
            'pageClass' => EditAccount::class,
        ])
            ->assertCanSeeTableRecords([$accountTransaction])
            ->assertCanNotSeeTableRecords([$otherTransaction])
            ->assertCountTableRecords(1);
    });
});

describe('AccountResource TransactionsRelationManager transfer details', function () {
    it('shows the other side of each transfer and nothing for legacy transfers', function () {
        $account = Account::factory()->create(['user_id' => $this->user->id, 'name' => 'Main']);
        $savings = Account::factory()->create(['user_id' => $this->user->id, 'name' => 'Savings']);

        $out = Transaction::factory()->transfer()->create([
            'user_id' => $this->user->id,
            'account_id' => $account->id,
            'from_account_id' => $account->id,
            'to_account_id' => $savings->id,
        ]);
        $in = Transaction::factory()->transfer()->create([
            'user_id' => $this->user->id,
            'account_id' => $savings->id,
            'from_account_id' => $savings->id,
            'to_account_id' => $account->id,
        ]);
        $legacy = Transaction::factory()->transfer()->create([
            'user_id' => $this->user->id,
            'account_id' => $account->id,
            'from_account_id' => null,
            'to_account_id' => $savings->id,
        ]);
        $expense = Transaction::factory()->expense()->create([
            'user_id' => $this->user->id,
            'account_id' => $account->id,
        ]);

        livewire(TransactionsRelationManager::class, [
            'ownerRecord' => $account,
            'pageClass' => EditAccount::class,
        ])
            ->assertCanSeeTableRecords([$out, $in, $legacy, $expense])
            ->assertTableColumnStateSet('transfer_info', '→ Savings', $out)
            ->assertTableColumnStateSet('transfer_info', '← Savings', $in)
            ->assertTableColumnStateSet('transfer_info', null, $legacy)
            ->assertTableColumnStateSet('transfer_info', null, $expense);
    });

    it('does not list another users transactions on the account', function () {
        $account = Account::factory()->create(['user_id' => $this->user->id]);
        $foreign = Transaction::factory()->expense()->create(['account_id' => $account->id]);

        livewire(TransactionsRelationManager::class, [
            'ownerRecord' => $account,
            'pageClass' => EditAccount::class,
        ])
            ->assertCanNotSeeTableRecords([$foreign]);
    });
});

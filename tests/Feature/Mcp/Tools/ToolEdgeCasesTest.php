<?php

use App\Mcp\Servers\BokkuServer;
use App\Mcp\Tools\Accounts\AdjustBalanceTool;
use App\Mcp\Tools\Accounts\CreateAccountTool;
use App\Mcp\Tools\Accounts\DeleteAccountTool;
use App\Mcp\Tools\Accounts\UpdateAccountTool;
use App\Mcp\Tools\Budgets\UpdateBudgetTool;
use App\Mcp\Tools\Categories\ListCategoriesTool;
use App\Mcp\Tools\Categories\UpdateCategoryTool;
use App\Mcp\Tools\Payees\UpdatePayeeTool;
use App\Mcp\Tools\TransactionRules\ListTransactionRulesTool;
use App\Mcp\Tools\TransactionRules\TestTransactionRuleTool;
use App\Mcp\Tools\TransactionRules\UpdateTransactionRuleTool;
use App\Mcp\Tools\Transactions\BulkUpdateTransactionsTool;
use App\Mcp\Tools\Transactions\CreateTransactionTool;
use App\Mcp\Tools\Transactions\ListTransactionsTool;
use App\Mcp\Tools\Transactions\ReconcileStatementTool;
use App\Mcp\Tools\Transactions\UpdateTransactionTool;
use App\Models\Account;
use App\Models\Budget;
use App\Models\Category;
use App\Models\Payee;
use App\Models\Transaction;
use App\Models\TransactionRule;
use App\Models\User;
use Illuminate\Testing\Fluent\AssertableJson;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->otherUser = User::factory()->create();
    $this->account = Account::factory()->bank()->create(['user_id' => $this->user->id, 'initial_balance' => 500]);
    $this->account->updateBalance();
});

describe('account tools', function () {
    it('makes no adjustment when the balance already matches', function () {
        BokkuServer::actingAs($this->user)->tool(AdjustBalanceTool::class, [
            'account_id' => $this->account->id,
            'new_balance' => 500,
        ])->assertOk()->assertSee('No adjustment needed');

        expect(Transaction::count())->toBe(0);
    });

    it('rejects creating a sub-account under another users account', function () {
        $foreign = Account::factory()->create(['user_id' => $this->otherUser->id]);

        BokkuServer::actingAs($this->user)->tool(CreateAccountTool::class, [
            'name' => 'Sneaky',
            'type' => 'bank',
            'currency' => 'MYR',
            'parent_id' => $foreign->id,
        ])->assertHasErrors(['Parent account not found or access denied.']);

        expect(Account::where('name', 'Sneaky')->exists())->toBeFalse();
    });

    it('refuses to delete an account that only receives transfers', function () {
        $destination = Account::factory()->bank()->create(['user_id' => $this->user->id, 'name' => 'Savings']);
        Transaction::factory()->transfer()->create([
            'user_id' => $this->user->id,
            'account_id' => $this->account->id,
            'from_account_id' => $this->account->id,
            'to_account_id' => $destination->id,
            'category_id' => null,
        ]);

        BokkuServer::actingAs($this->user)->tool(DeleteAccountTool::class, ['id' => $destination->id])
            ->assertHasErrors(["Cannot delete account 'Savings' because it has transfer transactions."]);

        expect($destination->fresh())->not->toBeNull();
    });

    it('updates type, currency, account number and notes', function () {
        BokkuServer::actingAs($this->user)->tool(UpdateAccountTool::class, [
            'id' => $this->account->id,
            'type' => 'cash',
            'currency' => 'sgd',
            'account_number' => '1234',
            'notes' => 'Wallet',
        ])->assertOk();

        $account = $this->account->fresh();

        expect($account->type->value)->toBe('cash')
            ->and($account->currency)->toBe('SGD')
            ->and($account->account_number)->toBe('1234')
            ->and($account->notes)->toBe('Wallet');
    });
});

describe('budget, category and payee tools', function () {
    it('moves a budget start date', function () {
        $category = Category::factory()->expense()->create(['user_id' => $this->user->id]);
        $budget = Budget::factory()->create(['user_id' => $this->user->id, 'category_id' => $category->id]);

        BokkuServer::actingAs($this->user)->tool(UpdateBudgetTool::class, [
            'id' => $budget->id,
            'start_date' => '2026-01-15',
        ])->assertOk();

        expect($budget->fresh()->start_date->toDateString())->toBe('2026-01-15');
    });

    it('filters categories by partial name', function () {
        Category::factory()->expense()->create(['user_id' => $this->user->id, 'name' => 'Groceries']);
        Category::factory()->expense()->create(['user_id' => $this->user->id, 'name' => 'Transport']);
        Category::factory()->expense()->create(['user_id' => $this->otherUser->id, 'name' => 'Grocery Elsewhere']);

        BokkuServer::actingAs($this->user)->tool(ListCategoriesTool::class, ['name' => 'grocer'])
            ->assertOk()
            ->assertSee('Groceries')
            ->assertDontSee('Transport')
            ->assertDontSee('Grocery Elsewhere');
    });

    it('updates a category type, icon and sort order', function () {
        $category = Category::factory()->expense()->create(['user_id' => $this->user->id]);

        BokkuServer::actingAs($this->user)->tool(UpdateCategoryTool::class, [
            'id' => $category->id,
            'type' => 'income',
            'icon' => 'heroicon-o-banknotes',
            'sort_order' => 7,
        ])->assertOk();

        $category->refresh();

        expect($category->type)->toBe('income')
            ->and($category->icon)->toBe('heroicon-o-banknotes')
            ->and($category->sort_order)->toBe(7);
    });

    it('rejects a payee default category owned by someone else', function () {
        $payee = Payee::factory()->create(['user_id' => $this->user->id]);
        $foreignCategory = Category::factory()->expense()->create(['user_id' => $this->otherUser->id]);

        BokkuServer::actingAs($this->user)->tool(UpdatePayeeTool::class, [
            'id' => $payee->id,
            'default_category_id' => $foreignCategory->id,
        ])->assertHasErrors(['The specified default category does not exist.']);

        expect($payee->fresh()->default_category_id)->not->toBe($foreignCategory->id);
    });

    it('updates a payee type and notes', function () {
        $payee = Payee::factory()->create(['user_id' => $this->user->id, 'type' => 'merchant']);

        BokkuServer::actingAs($this->user)->tool(UpdatePayeeTool::class, [
            'id' => $payee->id,
            'type' => 'utility',
            'notes' => 'Electricity',
        ])->assertOk();

        expect($payee->fresh()->type->value)->toBe('utility')
            ->and($payee->fresh()->notes)->toBe('Electricity');
    });
});

describe('transaction rule tools', function () {
    it('filters rules by the transaction type they apply to', function () {
        TransactionRule::factory()->create(['user_id' => $this->user->id, 'name' => 'Expense rule', 'apply_to' => 'expense']);
        TransactionRule::factory()->create(['user_id' => $this->user->id, 'name' => 'Income rule', 'apply_to' => 'income']);

        BokkuServer::actingAs($this->user)->tool(ListTransactionRulesTool::class, ['apply_to' => 'expense'])
            ->assertOk()
            ->assertSee('Expense rule')
            ->assertDontSee('Income rule');
    });

    it('tests a saved rule only against the transaction type it applies to', function () {
        $rule = TransactionRule::factory()->create([
            'user_id' => $this->user->id,
            'apply_to' => 'expense',
            'conditions' => [['field' => 'description', 'operator' => 'contains', 'value' => 'grab']],
        ]);
        $expense = Transaction::factory()->expense()->create([
            'user_id' => $this->user->id, 'account_id' => $this->account->id, 'description' => 'GRAB ride',
        ]);
        Transaction::factory()->income()->create([
            'user_id' => $this->user->id, 'account_id' => $this->account->id, 'description' => 'GRAB refund',
        ]);

        BokkuServer::actingAs($this->user)->tool(TestTransactionRuleTool::class, ['id' => $rule->id])
            ->assertOk()
            ->assertStructuredContent(fn (AssertableJson $json) => $json
                ->where('scanned', 1)
                ->where('matched', 1)
                ->where('transactions.0.id', $expense->id)
                ->etc());
    });

    it('does not test another users saved rule', function () {
        $rule = TransactionRule::factory()->create(['user_id' => $this->otherUser->id]);

        BokkuServer::actingAs($this->user)->tool(TestTransactionRuleTool::class, ['id' => $rule->id])
            ->assertHasErrors(['Transaction rule not found or access denied.']);
    });

    it('rejects an operator that does not suit the field in a draft rule', function () {
        BokkuServer::actingAs($this->user)->tool(TestTransactionRuleTool::class, [
            'conditions' => [['field' => 'amount', 'operator' => 'contains', 'value' => '10']],
        ])->assertHasErrors(["Operator 'contains' is not supported for field 'amount'."]);
    });

    it('rejects an update whose action points at another users category', function () {
        $rule = TransactionRule::factory()->create(['user_id' => $this->user->id]);
        $originalActions = $rule->actions;
        $foreignCategory = Category::factory()->expense()->create(['user_id' => $this->otherUser->id]);

        BokkuServer::actingAs($this->user)->tool(UpdateTransactionRuleTool::class, [
            'id' => $rule->id,
            'actions' => [['type' => 'set_category', 'category_id' => $foreignCategory->id]],
        ])->assertHasErrors();

        expect($rule->fresh()->actions)->toEqual($originalActions);
    });

    it('replaces a rules actions', function () {
        $rule = TransactionRule::factory()->create(['user_id' => $this->user->id]);

        BokkuServer::actingAs($this->user)->tool(UpdateTransactionRuleTool::class, [
            'id' => $rule->id,
            'actions' => [['type' => 'set_notes', 'notes' => 'Reviewed']],
        ])->assertOk();

        expect($rule->fresh()->actions)->toEqual([['type' => 'set_notes', 'notes' => 'Reviewed']]);
    });
});

describe('transaction tools', function () {
    it('filters transactions by category, reconciled state and search text', function () {
        $food = Category::factory()->expense()->create(['user_id' => $this->user->id]);
        $match = Transaction::factory()->expense()->create([
            'user_id' => $this->user->id, 'account_id' => $this->account->id, 'category_id' => $food->id,
            'description' => 'Lunch', 'reference' => 'INV-778', 'is_reconciled' => true,
        ]);
        Transaction::factory()->expense()->create([
            'user_id' => $this->user->id, 'account_id' => $this->account->id, 'category_id' => $food->id,
            'description' => 'Dinner', 'reference' => 'INV-778', 'is_reconciled' => false,
        ]);
        Transaction::factory()->expense()->create([
            'user_id' => $this->user->id, 'account_id' => $this->account->id, 'category_id' => null,
            'description' => 'Other', 'reference' => 'INV-778', 'is_reconciled' => true,
        ]);

        BokkuServer::actingAs($this->user)->tool(ListTransactionsTool::class, [
            'category_id' => $food->id,
            'is_reconciled' => true,
            'search' => 'inv-778',
        ])->assertOk()->assertStructuredContent(fn (AssertableJson $json) => $json
            ->has('transactions', 1)
            ->where('transactions.0.id', $match->id)
            ->etc());
    });

    it('updates category, payee and reference on a transaction', function () {
        $transaction = Transaction::factory()->expense()->create(['user_id' => $this->user->id, 'account_id' => $this->account->id]);
        $category = Category::factory()->expense()->create(['user_id' => $this->user->id]);
        $payee = Payee::factory()->create(['user_id' => $this->user->id]);

        BokkuServer::actingAs($this->user)->tool(UpdateTransactionTool::class, [
            'id' => $transaction->id,
            'category_id' => $category->id,
            'payee_id' => $payee->id,
            'reference' => 'REF-1',
        ])->assertOk();

        $transaction->refresh();

        expect($transaction->category_id)->toBe($category->id)
            ->and($transaction->payee_id)->toBe($payee->id)
            ->and($transaction->reference)->toBe('REF-1');
    });

    it('refuses to turn an expense into a transfer without a destination', function () {
        $transaction = Transaction::factory()->expense()->create(['user_id' => $this->user->id, 'account_id' => $this->account->id]);

        BokkuServer::actingAs($this->user)->tool(UpdateTransactionTool::class, [
            'id' => $transaction->id,
            'type' => 'transfer',
        ])->assertHasErrors(['Transfer transactions require both from_account_id and to_account_id.']);

        expect($transaction->fresh()->type->value)->toBe('expense');
    });

    it('refuses a transfer from an account to itself', function () {
        $transaction = Transaction::factory()->expense()->create(['user_id' => $this->user->id, 'account_id' => $this->account->id]);

        BokkuServer::actingAs($this->user)->tool(UpdateTransactionTool::class, [
            'id' => $transaction->id,
            'type' => 'transfer',
            'to_account_id' => $this->account->id,
        ])->assertHasErrors(['A transfer needs two different accounts.']);
    });

    it('removes tags in bulk', function () {
        $transaction = Transaction::factory()->expense()->create(['user_id' => $this->user->id, 'account_id' => $this->account->id]);
        $transaction->attachUserTag(['trip', 'work']);

        BokkuServer::actingAs($this->user)->tool(BulkUpdateTransactionsTool::class, [
            'transaction_ids' => [$transaction->id],
            'remove_tags' => ['trip'],
        ])->assertOk();

        expect($transaction->fresh()->getUserTags()->pluck('name')->all())->toBe(['work']);
    });

    it('refuses to reconcile entries dated after the closing date', function () {
        $late = Transaction::factory()->expense()->create([
            'user_id' => $this->user->id, 'account_id' => $this->account->id, 'date' => '2026-02-05',
        ]);

        BokkuServer::actingAs($this->user)->tool(ReconcileStatementTool::class, [
            'account_id' => $this->account->id,
            'closing_date' => '2026-01-31',
            'closing_balance' => 500,
            'transaction_ids' => [$late->id],
        ])->assertHasErrors(["These transactions fall after the closing date: {$late->id}."]);

        expect($late->fresh()->is_reconciled)->toBeFalse();
    });
});

describe('creating transactions', function () {
    it('requires an account for income and expenses', function () {
        BokkuServer::actingAs($this->user)->tool(CreateTransactionTool::class, [
            'type' => 'expense', 'amount' => 10, 'description' => 'Coffee', 'date' => '2026-03-01',
        ])->assertHasErrors(['Income and expense transactions require an account_id.']);
    });

    it('rejects a transfer into another users account', function () {
        $foreign = Account::factory()->create(['user_id' => $this->otherUser->id]);

        BokkuServer::actingAs($this->user)->tool(CreateTransactionTool::class, [
            'type' => 'transfer', 'amount' => 10, 'description' => 'Move', 'date' => '2026-03-01',
            'from_account_id' => $this->account->id, 'to_account_id' => $foreign->id,
        ])->assertHasErrors(['One or both accounts not found or access denied.']);

        expect(Transaction::count())->toBe(0);
    });

    it('rejects a transfer to the same account', function () {
        BokkuServer::actingAs($this->user)->tool(CreateTransactionTool::class, [
            'type' => 'transfer', 'amount' => 10, 'description' => 'Move', 'date' => '2026-03-01',
            'from_account_id' => $this->account->id, 'to_account_id' => $this->account->id,
        ])->assertHasErrors(['Cannot transfer to the same account.']);
    });

    it('rejects another users payee', function () {
        $foreignPayee = Payee::factory()->create(['user_id' => $this->otherUser->id]);

        BokkuServer::actingAs($this->user)->tool(CreateTransactionTool::class, [
            'type' => 'expense', 'amount' => 10, 'description' => 'Coffee', 'date' => '2026-03-01',
            'account_id' => $this->account->id, 'payee_id' => $foreignPayee->id,
        ])->assertHasErrors(['Payee not found or access denied.']);

        expect(Transaction::count())->toBe(0);
    });
});

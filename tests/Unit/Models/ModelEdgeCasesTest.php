<?php

use App\Enums\PayeeType;
use App\Enums\TransactionType;
use App\Models\Account;
use App\Models\Budget;
use App\Models\Category;
use App\Models\PassportClient;
use App\Models\Payee;
use App\Models\PendingUpload;
use App\Models\RecurringTransaction;
use App\Models\Statement;
use App\Models\Transaction;
use App\Models\TransactionRule;
use App\Models\User;
use Laravel\Passport\Contracts\AuthorizationViewResponse;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->bank = Account::factory()->bank()->create(['user_id' => $this->user->id, 'initial_balance' => 1000]);
    $this->bank->updateBalance();
});

describe('Account', function () {
    it('reports no effect for a transaction on a different account', function () {
        $other = Account::factory()->bank()->create(['user_id' => $this->user->id]);
        $transaction = Transaction::factory()->expense()->withAmount(25)->create([
            'user_id' => $this->user->id, 'account_id' => $other->id,
        ]);

        expect($this->bank->effectInCents($transaction))->toBe(0)
            ->and($other->effectInCents($transaction))->toBe(-2500);
    });

    it('never blocks spending on a loan for lack of funds', function () {
        $loan = Account::factory()->loan()->create(['user_id' => $this->user->id, 'initial_balance' => 0]);
        $loan->updateBalance();

        expect($loan->hasSufficientBalance(1_000_000))->toBeTrue();
    });

    it('describes a loan in terms of its current outstanding amount', function () {
        $loan = Account::factory()->loan()->create(['user_id' => $this->user->id, 'initial_balance' => 1000, 'currency' => 'MYR']);
        $loan->updateBalance();

        expect($loan->getBalanceWarningMessage(100, TransactionType::Expense))
            ->toStartWith('Current outstanding: MYR 1,000.00');
    });

    it('shows a liability outstanding growing when money is spent from it', function (string $state) {
        $liability = Account::factory()->{$state}()->create(['user_id' => $this->user->id, 'initial_balance' => 1000, 'currency' => 'MYR']);
        $liability->updateBalance();

        expect($liability->getBalanceWarningMessage(100, TransactionType::Expense))
            ->toBe('Current outstanding: MYR 1,000.00 → New outstanding: MYR 1,100.00');
    })->with(['loan', 'creditCard']);

    it('never warns about insufficient funds on a credit card', function () {
        $card = Account::factory()->creditCard()->create(['user_id' => $this->user->id, 'initial_balance' => 0, 'currency' => 'MYR']);
        $card->updateBalance();

        expect($card->hasSufficientBalance(500))->toBeTrue()
            ->and($card->getBalanceWarningMessage(500, TransactionType::Expense))
            ->toBe('Current outstanding: MYR 0.00 → New outstanding: MYR 500.00');
    });
});

describe('Budget and Category', function () {
    it('counts nothing spent when the budget has no category', function () {
        $budget = Budget::factory()->create(['user_id' => $this->user->id]);
        $budget->setRelation('category', null);

        expect($budget->getSpentAmount())->toBe(0.0);
    });

    it('gives no budget warning when the budget amount is zero', function () {
        $category = Category::factory()->expense()->create(['user_id' => $this->user->id]);
        Budget::factory()->create(['user_id' => $this->user->id, 'category_id' => $category->id, 'amount' => 0]);

        expect($category->getBudgetWarning(50))->toBeNull();
    });
});

describe('relationships', function () {
    it('links users to their budgets and recurring transactions', function () {
        $budget = Budget::factory()->create(['user_id' => $this->user->id]);
        $recurring = RecurringTransaction::factory()->create(['user_id' => $this->user->id, 'account_id' => $this->bank->id]);
        Budget::factory()->create();

        expect($this->user->budgets->modelKeys())->toBe([$budget->id])
            ->and($this->user->recurringTransactions->modelKeys())->toBe([$recurring->id]);
    });

    it('links pending uploads and statements to their user', function () {
        $transaction = Transaction::factory()->create(['user_id' => $this->user->id, 'account_id' => $this->bank->id]);
        $upload = PendingUpload::create([
            'user_id' => $this->user->id,
            'transaction_id' => $transaction->id,
            'upload_token' => str_repeat('u', 64),
            'storage_key' => 'pending-uploads/x.png',
            'original_filename' => 'x.png',
            'mime_type' => 'image/png',
            'expected_size' => 10,
            'expires_at' => now()->addMinutes(5),
        ]);
        $statement = Statement::factory()->create(['user_id' => $this->user->id, 'account_id' => $this->bank->id]);

        expect($upload->user->id)->toBe($this->user->id)
            ->and($statement->user->id)->toBe($this->user->id);
    });

    it('links a transaction to its statement and recurring schedule', function () {
        $statement = Statement::factory()->create(['user_id' => $this->user->id, 'account_id' => $this->bank->id]);
        $recurring = RecurringTransaction::factory()->create(['user_id' => $this->user->id, 'account_id' => $this->bank->id]);
        $transaction = Transaction::factory()->create([
            'user_id' => $this->user->id,
            'account_id' => $this->bank->id,
            'is_reconciled' => true,
            'statement_id' => $statement->id,
            'recurring_transaction_id' => $recurring->id,
        ]);

        expect($transaction->statement->id)->toBe($statement->id)
            ->and($transaction->recurringTransaction->id)->toBe($recurring->id);
    });
});

describe('Transaction payee totals', function () {
    it('recalculates the previous payee when a transaction changes payee', function () {
        $oldPayee = Payee::factory()->create(['user_id' => $this->user->id]);
        $newPayee = Payee::factory()->create(['user_id' => $this->user->id]);
        $created = Transaction::factory()->expense()->withAmount(40)->create([
            'user_id' => $this->user->id, 'account_id' => $this->bank->id, 'payee_id' => $oldPayee->id,
        ]);

        expect($oldPayee->fresh()->total_amount)->toBe(40.0);

        Transaction::find($created->id)->update(['payee_id' => $newPayee->id]);

        expect($oldPayee->fresh()->total_amount)->toBe(0.0)
            ->and($newPayee->fresh()->total_amount)->toBe(40.0);
    });

    it('recalculates the new payee when the same instance already loaded its old payee', function () {
        $oldPayee = Payee::factory()->create(['user_id' => $this->user->id]);
        $newPayee = Payee::factory()->create(['user_id' => $this->user->id]);
        $transaction = Transaction::factory()->expense()->withAmount(40)->create([
            'user_id' => $this->user->id, 'account_id' => $this->bank->id, 'payee_id' => $oldPayee->id,
        ]);

        $transaction->update(['payee_id' => $newPayee->id]);

        expect($oldPayee->fresh()->total_amount)->toBe(0.0)
            ->and($newPayee->fresh()->total_amount)->toBe(40.0);
    });

    it('recalculates the new account when the same instance already loaded its old account', function () {
        $savings = Account::factory()->bank()->create(['user_id' => $this->user->id, 'initial_balance' => 0]);
        $transaction = Transaction::factory()->expense()->withAmount(40)->create([
            'user_id' => $this->user->id, 'account_id' => $this->bank->id,
        ]);
        $transaction->load('account');

        $transaction->update(['account_id' => $savings->id]);

        expect($this->bank->fresh()->balance)->toBe(1000.0)
            ->and($savings->fresh()->balance)->toBe(-40.0);
    });
});

describe('TransactionRule', function () {
    beforeEach(function () {
        $this->transaction = Transaction::factory()->expense()->create([
            'user_id' => $this->user->id, 'account_id' => $this->bank->id, 'category_id' => null, 'description' => 'Shell petrol',
        ]);
    });

    it('does not match a condition on an unknown field', function () {
        $rule = TransactionRule::factory()->create([
            'user_id' => $this->user->id,
            'conditions' => [['field' => 'merchant_code', 'operator' => 'equals', 'value' => '5541']],
        ]);

        expect($rule->matches($this->transaction))->toBeFalse();
    });

    it('does not match a condition on a field the transaction leaves empty', function () {
        $rule = TransactionRule::factory()->create([
            'user_id' => $this->user->id,
            'conditions' => [['field' => 'category_id', 'operator' => 'not_equals', 'value' => 999]],
        ]);

        expect($rule->matches($this->transaction))->toBeFalse();
    });

    it('matches a not_equals condition only when the value differs', function () {
        $rule = fn (string $value) => new TransactionRule([
            'user_id' => $this->user->id,
            'is_active' => true,
            'apply_to' => 'all',
            'conditions' => [['field' => 'description', 'operator' => 'not_equals', 'value' => $value]],
        ]);

        expect($rule('Grab ride')->matches($this->transaction))->toBeTrue()
            ->and($rule('Shell petrol')->matches($this->transaction))->toBeFalse();
    });

    it('leaves a transaction untouched when the rule does not match', function () {
        $rule = TransactionRule::factory()->create([
            'user_id' => $this->user->id,
            'conditions' => [['field' => 'description', 'operator' => 'contains', 'value' => 'grab']],
            'actions' => [['type' => 'set_notes', 'notes' => 'Ride']],
        ]);

        $rule->apply($this->transaction);

        expect($this->transaction->fresh()->notes)->not->toBe('Ride')
            ->and($rule->fresh()->times_applied)->toBe(0);
    });

    it('moves an unreconciled transaction to another of the users accounts', function () {
        $card = Account::factory()->bank()->create(['user_id' => $this->user->id]);

        (new TransactionRule(['user_id' => $this->user->id]))
            ->executeAction(['type' => 'set_account', 'account_id' => $card->id], $this->transaction);

        expect($this->transaction->fresh()->account_id)->toBe($card->id);
    });

    it('updates both account balances when a rule moves a transaction', function () {
        $card = Account::factory()->bank()->create(['user_id' => $this->user->id, 'initial_balance' => 500]);
        $card->updateBalance();
        $this->transaction->update(['amount' => 30]);

        (new TransactionRule(['user_id' => $this->user->id]))
            ->executeAction(['type' => 'set_account', 'account_id' => $card->id], $this->transaction);

        expect($this->bank->fresh()->balance)->toBe(1000.0)
            ->and($card->fresh()->balance)->toBe(470.0);
    });

    it('moves both sides of a transfer when a rule sets its source account', function () {
        $savings = Account::factory()->bank()->create(['user_id' => $this->user->id, 'initial_balance' => 0]);
        $card = Account::factory()->bank()->create(['user_id' => $this->user->id, 'initial_balance' => 200]);
        $card->updateBalance();
        $transfer = Transaction::factory()->transfer()->withAmount(50)->create([
            'user_id' => $this->user->id, 'account_id' => $this->bank->id,
            'from_account_id' => $this->bank->id, 'to_account_id' => $savings->id,
        ]);

        (new TransactionRule(['user_id' => $this->user->id]))
            ->executeAction(['type' => 'set_account', 'account_id' => $card->id], $transfer);

        expect($transfer->fresh()->only(['account_id', 'from_account_id']))
            ->toBe(['account_id' => $card->id, 'from_account_id' => $card->id])
            ->and($this->bank->fresh()->balance)->toBe(1000.0 - $this->transaction->amount)
            ->and($card->fresh()->balance)->toBe(150.0)
            ->and($savings->fresh()->balance)->toBe(50.0);
    });

    it('ignores an unknown action type', function () {
        (new TransactionRule(['user_id' => $this->user->id]))
            ->executeAction(['type' => 'send_email'], $this->transaction);

        expect($this->transaction->fresh()->only(['account_id', 'category_id', 'notes']))
            ->toBe($this->transaction->only(['account_id', 'category_id', 'notes']));
    });
});

describe('User net worth history', function () {
    it('counts future-dated transactions in the current month', function () {
        Transaction::factory()->income()->withAmount(200)->create([
            'user_id' => $this->user->id, 'account_id' => $this->bank->id, 'date' => now()->addMonths(2),
        ]);

        $history = $this->user->netWorthBreakdownHistory(2);

        expect(array_values($history)[1]['assets'])->toBe(1200.0);
    });

    it('treats a transfer out of a credit card as new debt', function () {
        $card = Account::factory()->creditCard()->create(['user_id' => $this->user->id, 'initial_balance' => 0]);
        Transaction::factory()->transfer()->withAmount(300)->create([
            'user_id' => $this->user->id,
            'account_id' => $card->id,
            'from_account_id' => $card->id,
            'to_account_id' => $this->bank->id,
            'category_id' => null,
            'date' => now(),
        ]);

        $now = array_values($this->user->netWorthBreakdownHistory(1))[0];

        expect($now['assets'])->toBe(1300.0)
            ->and($now['liabilities'])->toBe(300.0)
            ->and($now['net'])->toBe(1000.0);
    });

    it('skips transactions on accounts excluded from net worth', function () {
        $excluded = Account::factory()->bank()->create([
            'user_id' => $this->user->id, 'initial_balance' => 0, 'exclude_from_net_worth' => true,
        ]);
        Transaction::factory()->income()->withAmount(999)->create([
            'user_id' => $this->user->id, 'account_id' => $excluded->id, 'date' => now(),
        ]);

        $now = array_values($this->user->netWorthBreakdownHistory(1, ownOnly: true))[0];

        expect($now['assets'])->toBe(1000.0);
    });
});

describe('tags', function () {
    it('finds only transactions carrying every requested tag for that user', function () {
        $both = Transaction::factory()->expense()->create(['user_id' => $this->user->id, 'account_id' => $this->bank->id]);
        $one = Transaction::factory()->expense()->create(['user_id' => $this->user->id, 'account_id' => $this->bank->id]);
        $both->attachTags(['food', 'trip'], 'user_'.$this->user->id);
        $one->attachTags(['food'], 'user_'.$this->user->id);

        $other = User::factory()->create();
        $otherAccount = Account::factory()->bank()->create(['user_id' => $other->id]);
        $otherTransaction = Transaction::factory()->expense()->create(['user_id' => $other->id, 'account_id' => $otherAccount->id]);
        $otherTransaction->attachTags(['food', 'trip'], 'user_'.$other->id);

        expect(Transaction::withAllUserTags(['food', 'trip'], $this->user->id)->pluck('id')->all())->toBe([$both->id]);
    });
});

describe('enums', function () {
    it('gives every payee type an icon', function (PayeeType $type, string $icon) {
        expect($type->getIcon())->toBe($icon);
    })->with([
        [PayeeType::Merchant, 'heroicon-o-building-storefront'],
        [PayeeType::Person, 'heroicon-o-user'],
        [PayeeType::Company, 'heroicon-o-building-office-2'],
        [PayeeType::Government, 'heroicon-o-building-library'],
        [PayeeType::Utility, 'heroicon-o-bolt'],
    ]);

    it('gives every transaction type a formatted label', function (TransactionType $type, string $label) {
        expect($type->getFormattedLabel())->toBe($label);
    })->with([
        [TransactionType::Income, '💰 Income'],
        [TransactionType::Expense, '💸 Expense'],
        [TransactionType::Transfer, '🔄 Transfer'],
    ]);
});

describe('OAuth', function () {
    it('skips the consent screen for every client', function () {
        expect((new PassportClient)->skipsAuthorization($this->user, []))->toBeTrue();
    });

    it('renders the MCP consent screen when one is shown', function () {
        $this->withoutVite();

        $client = new PassportClient(['name' => 'Claude Desktop']);
        $client->id = 'client-1';

        $response = app(AuthorizationViewResponse::class)
            ->withParameters([
                'client' => $client,
                'user' => $this->user,
                'scopes' => [],
                'authToken' => 'token-123',
                'request' => request(),
            ])
            ->toResponse(request());

        expect($response->render())
            ->toContain('Authorize Claude Desktop')
            ->toContain($this->user->email)
            ->toContain('token-123');
    });
});

describe('Account balance warning', function () {
    it('warns about insufficient funds when spending more than a bank account holds', function () {
        $bank = Account::factory()->bank()->create(['user_id' => $this->user->id, 'initial_balance' => 1000, 'currency' => 'MYR']);
        $bank->updateBalance();

        expect($bank->getBalanceWarningMessage(1500, TransactionType::Expense))
            ->toBe('⚠️ Insufficient funds! Current balance: MYR 1,000.00 (Short by MYR 500.00)');
    });
});

describe('RecurringTransaction with an unrecognised frequency', function () {
    it('falls back to a monthly step and shows the raw frequency', function () {
        $recurring = new RecurringTransaction([
            'frequency' => 'fortnightly',
            'interval' => 1,
            'next_date' => '2026-01-15',
        ]);

        expect($recurring->calculateNextDate()->toDateString())->toBe('2026-02-15')
            ->and($recurring->frequency_label)->toStartWith('fortnightly');
    });
});

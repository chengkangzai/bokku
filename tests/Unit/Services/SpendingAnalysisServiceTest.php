<?php

use App\Models\Account;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use App\Services\SpendingAnalysisService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->service = new SpendingAnalysisService;
    $this->month = CarbonImmutable::now()->startOfMonth();
});

describe('summary', function () {
    it('totals the month and computes deltas against the previous month', function () {
        Transaction::factory()->income()->withAmount(1000.00)->create([
            'user_id' => $this->user->id,
            'date' => $this->month,
        ]);
        Transaction::factory()->expense()->withAmount(400.00)->create([
            'user_id' => $this->user->id,
            'date' => $this->month,
        ]);
        Transaction::factory()->expense()->withAmount(800.00)->create([
            'user_id' => $this->user->id,
            'date' => $this->month->subMonth(),
        ]);

        $summary = $this->service->summary($this->user->id, $this->month);

        expect($summary['income'])->toBe(1000.0)
            ->and($summary['expense'])->toBe(400.0)
            ->and($summary['net'])->toBe(600.0)
            ->and($summary['expense_delta'])->toBe(-50.0)
            ->and($summary['income_delta'])->toBeNull();
    });

    it('ignores other users', function () {
        Transaction::factory()->income()->withAmount(999.00)->create([
            'date' => $this->month,
        ]);

        $summary = $this->service->summary($this->user->id, $this->month);

        expect($summary['income'])->toBe(0.0);
    });
});

describe('breakdown', function () {
    it('includes uncategorized spending', function () {
        $category = Category::factory()->expense()->create(['user_id' => $this->user->id]);

        Transaction::factory()->expense()->withAmount(300.00)->create([
            'user_id' => $this->user->id,
            'category_id' => $category->id,
            'date' => $this->month,
        ]);
        Transaction::factory()->expense()->withAmount(120.00)->create([
            'user_id' => $this->user->id,
            'category_id' => null,
            'date' => $this->month,
        ]);

        $breakdown = $this->service->breakdown($this->user->id, $this->month);

        expect($breakdown)->toHaveCount(2)
            ->and($breakdown->pluck('name')->all())->toContain('Uncategorized')
            ->and($breakdown->firstWhere('name', 'Uncategorized')->total)->toBe(120.0);
    });

    it('attaches previous month totals per category', function () {
        $category = Category::factory()->expense()->create(['user_id' => $this->user->id]);

        Transaction::factory()->expense()->withAmount(200.00)->create([
            'user_id' => $this->user->id,
            'category_id' => $category->id,
            'date' => $this->month,
        ]);
        Transaction::factory()->expense()->withAmount(500.00)->create([
            'user_id' => $this->user->id,
            'category_id' => $category->id,
            'date' => $this->month->subMonth(),
        ]);

        $row = $this->service->breakdown($this->user->id, $this->month)->first();

        expect($row->total)->toBe(200.0)
            ->and($row->previous)->toBe(500.0);
    });
});

describe('topMovers', function () {
    it('ranks categories by absolute change including disappeared ones', function () {
        $food = Category::factory()->expense()->create(['user_id' => $this->user->id, 'name' => 'Food']);
        $travel = Category::factory()->expense()->create(['user_id' => $this->user->id, 'name' => 'Travel']);

        Transaction::factory()->expense()->withAmount(100.00)->create([
            'user_id' => $this->user->id, 'category_id' => $food->id, 'date' => $this->month,
        ]);
        Transaction::factory()->expense()->withAmount(700.00)->create([
            'user_id' => $this->user->id, 'category_id' => $food->id, 'date' => $this->month->subMonth(),
        ]);
        Transaction::factory()->expense()->withAmount(50.00)->create([
            'user_id' => $this->user->id, 'category_id' => $travel->id, 'date' => $this->month->subMonth(),
        ]);

        $movers = $this->service->topMovers($this->user->id, $this->month);

        expect($movers[0]['name'])->toBe('Food')
            ->and($movers[0]['change'])->toBe(-600.0)
            ->and($movers[0]['percent'])->toBe(-85.7)
            ->and($movers[1]['name'])->toBe('Travel')
            ->and($movers[1]['change'])->toBe(-50.0);
    });
});

describe('trends', function () {
    it('builds monthly series and averages completed months only', function () {
        Transaction::factory()->expense()->withAmount(300.00)->create([
            'user_id' => $this->user->id,
            'date' => $this->month->subMonth(),
        ]);
        Transaction::factory()->expense()->withAmount(100.00)->create([
            'user_id' => $this->user->id,
            'date' => $this->month,
        ]);
        Transaction::factory()->income()->withAmount(500.00)->create([
            'user_id' => $this->user->id,
            'date' => $this->month,
        ]);

        $trends = $this->service->trends($this->user->id, $this->month, 3);

        expect($trends['labels'])->toHaveCount(3)
            ->and(end($trends['expense']))->toBe(100.0)
            ->and(end($trends['net']))->toBe(400.0)
            ->and($trends['average_expense'])->toBe(150.0); // (0 + 300) / 2 completed months
    });
});

describe('tags', function () {
    it('detects tagged transactions and breaks down spending by tag', function () {
        expect($this->service->hasTaggedTransactions($this->user->id))->toBeFalse();

        $category = Category::factory()->expense()->create(['user_id' => $this->user->id]);
        $transaction = Transaction::factory()->expense()->withAmount(80.00)->create([
            'user_id' => $this->user->id,
            'category_id' => $category->id,
            'date' => $this->month,
        ]);
        $transaction->attachTag('holiday', "user_{$this->user->id}");

        expect($this->service->hasTaggedTransactions($this->user->id))->toBeTrue();

        $tags = $this->service->tagBreakdown($this->user->id, $this->month);

        expect($tags)->toHaveCount(1)
            ->and($tags->first()->name)->toBe('holiday')
            ->and($tags->first()->total)->toBe(80.0)
            ->and($tags->first()->color)->toBe(Category::DEFAULT_COLORS[0]);
    });
});

describe('tagBreakdown previous month', function () {
    it('attaches last month\'s total for a tag that was also used then', function () {
        $category = Category::factory()->expense()->create(['user_id' => $this->user->id]);

        $now = Transaction::factory()->expense()->withAmount(50.00)->create([
            'user_id' => $this->user->id, 'category_id' => $category->id, 'date' => $this->month,
        ]);
        $before = Transaction::factory()->expense()->withAmount(20.00)->create([
            'user_id' => $this->user->id, 'category_id' => $category->id, 'date' => $this->month->subMonth(),
        ]);
        $now->attachTag('holiday', "user_{$this->user->id}");
        $before->attachTag('holiday', "user_{$this->user->id}");

        $tag = $this->service->tagBreakdown($this->user->id, $this->month)->sole();

        expect($tag->total)->toBe(50.0)
            ->and($tag->previous)->toBe(20.0);
    });
});

describe('incomeSources', function () {
    it('attaches last month\'s total per income category, or null when new', function () {
        $salary = Category::factory()->income()->create(['user_id' => $this->user->id, 'name' => 'Salary']);
        $bonus = Category::factory()->income()->create(['user_id' => $this->user->id, 'name' => 'Bonus']);

        Transaction::factory()->income()->withAmount(3000.00)->create([
            'user_id' => $this->user->id, 'category_id' => $salary->id, 'date' => $this->month,
        ]);
        Transaction::factory()->income()->withAmount(2800.00)->create([
            'user_id' => $this->user->id, 'category_id' => $salary->id, 'date' => $this->month->subMonth(),
        ]);
        Transaction::factory()->income()->withAmount(500.00)->create([
            'user_id' => $this->user->id, 'category_id' => $bonus->id, 'date' => $this->month,
        ]);

        $sources = $this->service->incomeSources($this->user->id, $this->month)->keyBy('name');

        expect($sources['Salary']->total)->toBe(3000.0)
            ->and($sources['Salary']->previous)->toBe(2800.0)
            ->and($sources['Bonus']->previous)->toBeNull();
    });
});

describe('cashflow', function () {
    it('subtracts loan repayments from net income to give free cash', function () {
        $bank = Account::factory()->create(['user_id' => $this->user->id, 'initial_balance' => 0]);
        $carLoan = Account::factory()->loan()->create(['user_id' => $this->user->id, 'name' => 'Car Loan', 'initial_balance' => 10000]);
        $heldLoan = Account::factory()->loan()->create(['user_id' => $this->user->id, 'name' => 'Mum Loan', 'exclude_from_net_worth' => true]);
        $unusedLoan = Account::factory()->loan()->create(['user_id' => $this->user->id, 'name' => 'Idle Loan']);

        Transaction::factory()->income()->withAmount(5000.00)->create(['user_id' => $this->user->id, 'account_id' => $bank->id, 'category_id' => null, 'date' => $this->month]);
        Transaction::factory()->expense()->withAmount(1200.00)->create(['user_id' => $this->user->id, 'account_id' => $bank->id, 'category_id' => null, 'date' => $this->month]);
        Transaction::factory()->income()->withAmount(4000.00)->create(['user_id' => $this->user->id, 'account_id' => $bank->id, 'category_id' => null, 'date' => $this->month->subMonth()]);

        foreach ([[$carLoan, 800.00, $this->month], [$carLoan, 700.00, $this->month->subMonth()], [$heldLoan, 300.00, $this->month]] as [$loan, $amount, $date]) {
            Transaction::factory()->transfer()->withAmount($amount)->create([
                'user_id' => $this->user->id,
                'account_id' => $bank->id,
                'from_account_id' => $bank->id,
                'to_account_id' => $loan->id,
                'date' => $date,
            ]);
        }

        $other = User::factory()->create();
        Transaction::factory()->income()->withAmount(999.00)->create(['user_id' => $other->id, 'account_id' => Account::factory()->create(['user_id' => $other->id])->id, 'date' => $this->month]);

        $cashflow = $this->service->cashflow($this->user->id, $this->month, 2);

        expect($cashflow['labels'])->toBe([$this->month->subMonth()->format('M Y'), $this->month->format('M Y')])
            ->and($cashflow['income'])->toBe([4000.0, 5000.0])
            ->and($cashflow['expense'])->toBe([0.0, 1200.0])
            ->and($cashflow['net'])->toBe([4000.0, 3800.0])
            ->and($cashflow['debt_service'])->toBe([['name' => 'Car Loan', 'values' => [700.0, 800.0]]])
            ->and($cashflow['debt_total'])->toBe([700.0, 800.0])
            ->and($cashflow['free'])->toBe([3300.0, 3000.0]);
    });

    it('returns zero series for a user with no activity', function () {
        $cashflow = $this->service->cashflow($this->user->id, $this->month, 3);

        expect($cashflow['net'])->toBe([0.0, 0.0, 0.0])
            ->and($cashflow['debt_service'])->toBe([])
            ->and($cashflow['free'])->toBe([0.0, 0.0, 0.0]);
    });
});

describe('balanceSheet', function () {
    it('applies future-dated entries to the final column only', function () {
        $bank = Account::factory()->create(['user_id' => $this->user->id, 'name' => 'Wallet', 'initial_balance' => 100]);
        $past = $this->month->subMonths(2);

        Transaction::factory()->expense()->withAmount(30.00)->create(['user_id' => $this->user->id, 'account_id' => $bank->id, 'category_id' => null, 'date' => $past]);
        Transaction::factory()->income()->withAmount(50.00)->create(['user_id' => $this->user->id, 'account_id' => $bank->id, 'category_id' => null, 'date' => $this->month->addMonths(2)]);

        $sheet = $this->service->balanceSheet($this->user->id, $this->month->subMonth(), 2);

        expect($sheet['assets'][0]['name'])->toBe('Wallet')
            ->and($sheet['assets'][0]['values'])->toBe([70.0, 120.0]);
    });

    it('ignores entries booked against an account the user does not own', function () {
        $mine = Account::factory()->create(['user_id' => $this->user->id, 'name' => 'Mine', 'initial_balance' => 10]);
        $foreign = Account::factory()->create(['user_id' => User::factory()->create()->id]);

        Transaction::factory()->income()->withAmount(500.00)->create([
            'user_id' => $this->user->id, 'account_id' => $foreign->id, 'category_id' => null, 'date' => $this->month,
        ]);

        $sheet = $this->service->balanceSheet($this->user->id, $this->month, 1);

        expect($sheet['assets'])->toBe([['name' => 'Mine', 'group' => 'Cash & Bank', 'values' => [10.0]]]);
    });
});

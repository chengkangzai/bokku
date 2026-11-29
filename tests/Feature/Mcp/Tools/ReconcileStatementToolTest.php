<?php

use App\Mcp\Servers\BokkuServer;
use App\Mcp\Tools\Transactions\BulkReconcileTool;
use App\Mcp\Tools\Transactions\DeleteStatementTool;
use App\Mcp\Tools\Transactions\ReconcileStatementTool;
use App\Mcp\Tools\Transactions\ReconcileTransactionTool;
use App\Mcp\Tools\Transactions\UpdateTransactionTool;
use App\Models\Account;
use App\Models\Statement;
use App\Models\Transaction;
use App\Models\User;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->card = Account::factory()->creditCard()->create(['user_id' => $this->user->id, 'initial_balance' => 0]);
    $this->spend = fn (float $amount, string $date, array $extra = []) => Transaction::factory()->expense()->withAmount($amount)->create([
        'user_id' => $this->user->id, 'account_id' => $this->card->id, 'date' => $date, ...$extra,
    ]);
});

it('reconciles every unreconciled entry up to the closing date when the balance matches', function () {
    $a = ($this->spend)(100, '2026-09-02');
    $b = ($this->spend)(50, '2026-09-10');
    $after = ($this->spend)(30, '2026-09-20');

    BokkuServer::actingAs($this->user)
        ->tool(ReconcileStatementTool::class, [
            'account_id' => $this->card->id,
            'closing_date' => '2026-09-13',
            'closing_balance' => 150,
            'reference' => 'HLB Sep 2026',
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('reconciled', true)
            ->where('checks.balance.bokku_balance', 150)
            ->where('checks.balance.difference', 0)
            ->where('checks.balance.passed', true)
            ->etc());

    $statement = Statement::sole();

    expect($statement->reference)->toBe('HLB Sep 2026')
        ->and($statement->closing_balance)->toBe(150.0)
        ->and($a->refresh()->is_reconciled)->toBeTrue()
        ->and($a->statement_id)->toBe($statement->id)
        ->and($b->refresh()->statement_id)->toBe($statement->id)
        ->and($after->refresh()->is_reconciled)->toBeFalse();
});

it('refuses and reports the gap when the balance does not match', function () {
    ($this->spend)(100, '2026-09-02');
    $listed = ($this->spend)(50, '2026-09-10');

    BokkuServer::actingAs($this->user)
        ->tool(ReconcileStatementTool::class, [
            'account_id' => $this->card->id,
            'closing_date' => '2026-09-13',
            'closing_balance' => 172.20,
            'transaction_ids' => [$listed->id],
        ])
        ->assertStructuredContent(fn ($json) => $json
            ->where('reconciled', false)
            ->where('checks.balance.difference', 22.2)
            ->where('checks.balance.passed', false)
            ->has('unlisted_unreconciled', 1)
            ->etc());

    expect(Statement::count())->toBe(0)
        ->and($listed->refresh()->is_reconciled)->toBeFalse();
});

it('only checks with dry_run', function () {
    ($this->spend)(100, '2026-09-02');

    BokkuServer::actingAs($this->user)
        ->tool(ReconcileStatementTool::class, [
            'account_id' => $this->card->id,
            'closing_date' => '2026-09-13',
            'closing_balance' => 100,
            'dry_run' => true,
        ])
        ->assertStructuredContent(fn ($json) => $json->where('reconciled', false)->where('would_reconcile', true)->etc());

    expect(Statement::count())->toBe(0);
});

it('also checks previous closing plus listed entries, catching errors that cancel out', function () {
    $first = ($this->spend)(100, '2026-08-05');

    BokkuServer::actingAs($this->user)
        ->tool(ReconcileStatementTool::class, ['account_id' => $this->card->id, 'closing_date' => '2026-08-13', 'closing_balance' => 100])
        ->assertStructuredContent(fn ($json) => $json->where('reconciled', true)->missing('checks.continuity')->etc());

    $wrongCardCharge = ($this->spend)(60, '2026-09-02');
    $listed = ($this->spend)(40, '2026-09-05');

    BokkuServer::actingAs($this->user)
        ->tool(ReconcileStatementTool::class, [
            'account_id' => $this->card->id,
            'closing_date' => '2026-09-13',
            'closing_balance' => 200,
            'transaction_ids' => [$listed->id],
        ])
        ->assertStructuredContent(fn ($json) => $json
            ->where('reconciled', false)
            ->where('checks.balance.passed', true)
            ->where('checks.continuity.previous_closing_date', '2026-08-13')
            ->where('checks.continuity.previous_closing_balance', 100)
            ->where('checks.continuity.expected_balance', 140)
            ->where('checks.continuity.difference', 60)
            ->where('checks.continuity.passed', false)
            ->etc());
});

it('rejects transaction ids that are not on the account', function () {
    $elsewhere = Transaction::factory()->expense()->create(['user_id' => $this->user->id]);

    BokkuServer::actingAs($this->user)
        ->tool(ReconcileStatementTool::class, [
            'account_id' => $this->card->id,
            'closing_date' => '2026-09-13',
            'closing_balance' => 0,
            'transaction_ids' => [$elsewhere->id],
        ])
        ->assertHasErrors();
});

it('rejects another users account', function () {
    $stranger = Account::factory()->create();

    BokkuServer::actingAs($this->user)
        ->tool(ReconcileStatementTool::class, ['account_id' => $stranger->id, 'closing_date' => '2026-09-13', 'closing_balance' => 0])
        ->assertHasErrors(['Account not found or access denied.']);
});

it('cuts off by posting date when the account cycles on it', function () {
    $this->card->update(['statement_date_basis' => 'posting_date']);
    $inCycle = ($this->spend)(100, '2026-09-11');
    $postedLater = ($this->spend)(25, '2026-09-12', ['posting_date' => '2026-09-15']);

    BokkuServer::actingAs($this->user)
        ->tool(ReconcileStatementTool::class, ['account_id' => $this->card->id, 'closing_date' => '2026-09-13', 'closing_balance' => 100])
        ->assertStructuredContent(fn ($json) => $json->where('reconciled', true)->etc());

    expect($inCycle->refresh()->is_reconciled)->toBeTrue()
        ->and($postedLater->refresh()->is_reconciled)->toBeFalse();
});

it('counts transfers into the account as payments', function () {
    $bank = Account::factory()->create(['user_id' => $this->user->id, 'initial_balance' => 1000]);
    ($this->spend)(300, '2026-09-02');
    Transaction::factory()->transfer()->withAmount(200)->create([
        'user_id' => $this->user->id, 'account_id' => $bank->id, 'from_account_id' => $bank->id, 'to_account_id' => $this->card->id, 'date' => '2026-09-08',
    ]);

    BokkuServer::actingAs($this->user)
        ->tool(ReconcileStatementTool::class, ['account_id' => $this->card->id, 'closing_date' => '2026-09-13', 'closing_balance' => 100])
        ->assertStructuredContent(fn ($json) => $json->where('reconciled', true)->where('reconciled_count', 2)->etc());
});

it('explains instead of crashing when a statement already exists for that date', function () {
    ($this->spend)(100, '2026-09-02');
    $args = ['account_id' => $this->card->id, 'closing_date' => '2026-09-13', 'closing_balance' => 100];

    BokkuServer::actingAs($this->user)->tool(ReconcileStatementTool::class, $args)->assertOk();

    BokkuServer::actingAs($this->user)
        ->tool(ReconcileStatementTool::class, $args)
        ->assertHasErrors()
        ->assertSee('already');

    expect(Statement::count())->toBe(1);
});

it('undoes a statement, unreconciling its entries so it can be redone', function () {
    $entry = ($this->spend)(100, '2026-09-02');
    BokkuServer::actingAs($this->user)->tool(ReconcileStatementTool::class, ['account_id' => $this->card->id, 'closing_date' => '2026-09-13', 'closing_balance' => 100]);
    $statement = Statement::sole();

    BokkuServer::actingAs($this->user)
        ->tool(DeleteStatementTool::class, ['id' => $statement->id])
        ->assertOk();

    expect(Statement::count())->toBe(0)
        ->and($entry->refresh()->is_reconciled)->toBeFalse()
        ->and($entry->statement_id)->toBeNull();
});

it('cannot undo another users statement', function () {
    $theirs = Statement::factory()->create();

    BokkuServer::actingAs($this->user)
        ->tool(DeleteStatementTool::class, ['id' => $theirs->id])
        ->assertHasErrors();

    expect(Statement::find($theirs->id))->not->toBeNull();
});

it('detaches an entry from its statement when it is unreconciled', function (string $how) {
    $entry = ($this->spend)(100, '2026-09-02');
    BokkuServer::actingAs($this->user)->tool(ReconcileStatementTool::class, ['account_id' => $this->card->id, 'closing_date' => '2026-09-13', 'closing_balance' => 100]);

    match ($how) {
        'single' => BokkuServer::actingAs($this->user)->tool(ReconcileTransactionTool::class, ['id' => $entry->id, 'is_reconciled' => false]),
        'bulk' => BokkuServer::actingAs($this->user)->tool(BulkReconcileTool::class, ['transaction_ids' => [$entry->id], 'is_reconciled' => false]),
        'update' => BokkuServer::actingAs($this->user)->tool(UpdateTransactionTool::class, ['id' => $entry->id, 'is_reconciled' => false]),
    };

    expect($entry->refresh()->statement_id)->toBeNull();
})->with(['single', 'bulk', 'update']);

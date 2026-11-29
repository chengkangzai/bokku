<?php

namespace App\Services;

use App\Models\Account;
use App\Models\Statement;
use App\Models\Transaction;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class StatementReconciliationService
{
    /**
     * Check a statement against Bokku and, when every check passes and this is not
     * a dry run, record the statement and reconcile its entries in one go.
     *
     * The balance check compares Bokku's computed balance at the closing date with
     * the statement. When the account already has an earlier statement, the
     * continuity check also requires previous closing + listed entries = closing,
     * which catches two mistakes that cancel each other out.
     *
     * @param  array<int, int>|null  $transactionIds  Defaults to every unreconciled entry up to the closing date
     * @return array{
     *     reconciled: bool,
     *     would_reconcile: bool,
     *     statement: ?Statement,
     *     checks: array<string, array<string, mixed>>,
     *     transactions: Collection<int, Transaction>,
     *     unlisted_unreconciled: Collection<int, Transaction>,
     * }
     *
     * @throws InvalidArgumentException When a statement already exists on that date or a listed entry is invalid
     */
    public function reconcile(
        Account $account,
        CarbonInterface $closingDate,
        float $closingBalance,
        ?array $transactionIds = null,
        ?string $reference = null,
        bool $dryRun = false,
    ): array {
        $existing = $account->statements()->whereDate('closing_date', $closingDate->toDateString())->first();

        if ($existing) {
            throw new InvalidArgumentException("A statement for this account already exists on {$closingDate->toDateString()} (statement {$existing->id}). Delete it first to redo it; that unreconciles its entries.");
        }

        $closingCents = (int) round($closingBalance * 100);
        $dateColumn = $account->statement_date_basis->column();

        $upToClosing = fn (): Builder => $account->allTransactions()
            ->where('user_id', $account->user_id)
            ->whereRaw("{$dateColumn} <= ?", [$closingDate->toDateString()]);

        $transactions = $transactionIds === null
            ? $upToClosing()->where('is_reconciled', false)->orderBy('date')->get()
            : $this->listedTransactions($account, $transactionIds, $closingDate);

        $unlisted = $upToClosing()
            ->where('is_reconciled', false)
            ->whereNotIn('id', $transactions->modelKeys())
            ->orderBy('date')
            ->get();

        $bokkuCents = (int) round($account->balanceAsOf($closingDate) * 100);

        $checks = [
            'balance' => [
                'statement_balance' => $closingCents / 100,
                'bokku_balance' => $bokkuCents / 100,
                'difference' => ($closingCents - $bokkuCents) / 100,
                'passed' => $closingCents === $bokkuCents,
            ],
        ];

        $previous = $account->statements()
            ->whereDate('closing_date', '<', $closingDate->toDateString())
            ->latest('closing_date')
            ->first();

        if ($previous) {
            $expectedCents = (int) $previous->getRawOriginal('closing_balance')
                + $transactions->sum(fn (Transaction $transaction): int => $account->effectInCents($transaction));

            $checks['continuity'] = [
                'previous_closing_date' => $previous->closing_date->toDateString(),
                'previous_closing_balance' => $previous->closing_balance,
                'listed_total' => ($expectedCents - (int) $previous->getRawOriginal('closing_balance')) / 100,
                'expected_balance' => $expectedCents / 100,
                'difference' => ($closingCents - $expectedCents) / 100,
                'passed' => $closingCents === $expectedCents,
            ];
        }

        $passed = collect($checks)->every(fn (array $check): bool => $check['passed']);
        $statement = null;

        if ($passed && ! $dryRun) {
            $statement = DB::transaction(function () use ($account, $closingDate, $closingBalance, $reference, $transactions): Statement {
                $statement = $account->statements()->create([
                    'user_id' => $account->user_id,
                    'closing_date' => $closingDate->toDateString(),
                    'closing_balance' => $closingBalance,
                    'reference' => $reference,
                ]);

                Transaction::whereKey($transactions->modelKeys())
                    ->update(['is_reconciled' => true, 'statement_id' => $statement->id]);

                return $statement;
            });
        }

        return [
            'reconciled' => $statement !== null,
            'would_reconcile' => $passed,
            'statement' => $statement,
            'checks' => $checks,
            'transactions' => $transactions,
            'unlisted_unreconciled' => $unlisted,
        ];
    }

    /**
     * @param  array<int, int>  $transactionIds
     * @return Collection<int, Transaction>
     *
     * @throws InvalidArgumentException
     */
    private function listedTransactions(Account $account, array $transactionIds, CarbonInterface $closingDate): Collection
    {
        $transactions = $account->allTransactions()
            ->where('user_id', $account->user_id)
            ->whereIn('id', $transactionIds)
            ->orderBy('date')
            ->get();

        $missing = array_diff($transactionIds, $transactions->modelKeys());

        if ($missing !== []) {
            throw new InvalidArgumentException('These transactions are not on this account: '.implode(', ', $missing).'.');
        }

        $dateColumn = $account->statement_date_basis->column();
        $afterClosing = $account->allTransactions()
            ->whereIn('id', $transactionIds)
            ->whereRaw("{$dateColumn} > ?", [$closingDate->toDateString()])
            ->pluck('id')
            ->all();

        if ($afterClosing !== []) {
            throw new InvalidArgumentException('These transactions fall after the closing date: '.implode(', ', $afterClosing).'.');
        }

        return $transactions;
    }
}

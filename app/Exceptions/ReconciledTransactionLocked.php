<?php

namespace App\Exceptions;

use App\Models\Transaction;
use RuntimeException;

class ReconciledTransactionLocked extends RuntimeException
{
    /**
     * @param  array<int, string>  $fields
     */
    public static function forUpdate(Transaction $transaction, array $fields): self
    {
        return new self(sprintf(
            'Transaction %d is reconciled, so %s cannot change. Unreconcile it first, or pass force: true.',
            $transaction->id,
            implode(', ', $fields),
        ));
    }

    public static function forDelete(Transaction $transaction): self
    {
        return new self("Transaction {$transaction->id} is reconciled and cannot be deleted. Unreconcile it first, or pass force: true.");
    }
}

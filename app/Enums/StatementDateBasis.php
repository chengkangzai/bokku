<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum StatementDateBasis: string implements HasLabel
{
    case TransactionDate = 'transaction_date';
    case PostingDate = 'posting_date';

    public function getLabel(): string
    {
        return match ($this) {
            self::TransactionDate => 'Transaction date',
            self::PostingDate => 'Posting date',
        };
    }

    /**
     * SQL expression for the date a transaction counts on under this basis.
     */
    public function column(): string
    {
        return match ($this) {
            self::TransactionDate => 'DATE(date)',
            self::PostingDate => 'DATE(COALESCE(posting_date, date))',
        };
    }
}

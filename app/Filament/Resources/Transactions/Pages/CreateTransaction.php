<?php

namespace App\Filament\Resources\Transactions\Pages;

use App\Enums\TransactionType;
use App\Filament\Resources\Transactions\TransactionResource;
use Filament\Resources\Pages\CreateRecord;
use Filament\Support\Enums\Width;

class CreateTransaction extends CreateRecord
{
    protected static string $resource = TransactionResource::class;

    public function getMaxContentWidth(): Width
    {
        return Width::Full;
    }

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['user_id'] = auth()->id();

        $type = $data['type'] instanceof TransactionType ? $data['type'] : TransactionType::from($data['type']);

        if ($type === TransactionType::Transfer) {
            $data['from_account_id'] = $data['account_id'];
        }

        return $data;
    }
}

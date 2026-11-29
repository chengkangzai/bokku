<?php

namespace App\Filament\Resources\Transactions\Pages;

use App\Enums\TransactionType;
use App\Filament\Resources\Transactions\TransactionResource;
use App\Models\Transaction;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Enums\Width;
use Illuminate\Database\Eloquent\Model;

class EditTransaction extends EditRecord
{
    protected static string $resource = TransactionResource::class;

    public function getMaxContentWidth(): Width
    {
        return Width::Full;
    }

    protected function getHeaderActions(): array
    {
        return [
            TransactionResource::deleteAction(),
        ];
    }

    /**
     * Keep account_id and from_account_id in step for transfers, and clear the
     * transfer columns for income and expenses.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        if (! array_key_exists('account_id', $data)) {
            return $data;
        }

        $type = $data['type'] ?? $this->getRecord()->type;
        $type = $type instanceof TransactionType ? $type : TransactionType::from($type);

        if ($type === TransactionType::Transfer) {
            $data['from_account_id'] = $data['account_id'];
        } else {
            $data['from_account_id'] = null;
            $data['to_account_id'] = null;
        }

        return $data;
    }

    /**
     * @param  Transaction  $record
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        if ($this->data['force_edit'] ?? false) {
            $record->withoutReconciliationLock();
        }

        return parent::handleRecordUpdate($record, $data);
    }
}

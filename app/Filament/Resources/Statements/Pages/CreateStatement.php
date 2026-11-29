<?php

namespace App\Filament\Resources\Statements\Pages;

use App\Filament\Resources\Statements\StatementResource;
use App\Models\Account;
use App\Services\StatementReconciliationService;
use Carbon\Carbon;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

class CreateStatement extends CreateRecord
{
    protected static string $resource = StatementResource::class;

    protected static ?string $title = 'Reconcile statement';

    /**
     * Record the statement only when it matches Bokku; otherwise explain the gap
     * and keep the form open.
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        $account = Account::where('user_id', auth()->id())->findOrFail($data['account_id']);

        try {
            $result = app(StatementReconciliationService::class)->reconcile(
                $account,
                Carbon::parse($data['closing_date']),
                (float) $data['closing_balance'],
                filled($data['transaction_ids'] ?? null) ? array_map('intval', $data['transaction_ids']) : null,
                $data['reference'] ?? null,
            );
        } catch (InvalidArgumentException $exception) {
            Notification::make()->title('Statement could not be checked')->body($exception->getMessage())->danger()->send();

            $this->halt();
        }

        if (! $result['reconciled']) {
            Notification::make()
                ->title('Statement does not match')
                ->body(StatementResource::describeChecks($result['checks'], $account->currency))
                ->danger()
                ->persistent()
                ->send();

            $this->halt();
        }

        return $result['statement'];
    }

    protected function getCreatedNotificationTitle(): ?string
    {
        return 'Statement reconciled';
    }
}

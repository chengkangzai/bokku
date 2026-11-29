<?php

namespace App\Filament\Resources\Statements\Pages;

use App\Filament\Resources\Statements\StatementResource;
use Filament\Resources\Pages\ViewRecord;

class ViewStatement extends ViewRecord
{
    protected static string $resource = StatementResource::class;

    protected function getHeaderActions(): array
    {
        return [
            StatementResource::deleteAction(),
        ];
    }
}

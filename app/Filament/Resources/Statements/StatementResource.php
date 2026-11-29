<?php

namespace App\Filament\Resources\Statements;

use App\Filament\Resources\Statements\Pages\CreateStatement;
use App\Filament\Resources\Statements\Pages\ListStatements;
use App\Filament\Resources\Statements\Pages\ViewStatement;
use App\Models\Account;
use App\Models\Statement;
use App\Models\Transaction;
use App\Services\StatementReconciliationService;
use Carbon\Carbon;
use Filament\Actions\DeleteAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;

class StatementResource extends Resource
{
    protected static ?string $model = Statement::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-document-check';

    protected static string|\UnitEnum|null $navigationGroup = 'Finance';

    protected static ?int $navigationSort = 2;

    protected static ?string $recordTitleAttribute = 'reference';

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->columns(['default' => 1, 'lg' => 3])
            ->components([
                Section::make('Statement')
                    ->schema([
                        Select::make('account_id')
                            ->label('Account')
                            ->relationship('account', 'name', fn (Builder $query) => $query->where('user_id', auth()->id()))
                            ->required()
                            ->native(false)
                            ->live(),

                        DatePicker::make('closing_date')
                            ->required()
                            ->live(),

                        TextInput::make('closing_balance')
                            ->label('Closing balance')
                            ->helperText('For cards and loans, the amount outstanding')
                            ->required()
                            ->money()
                            ->live(onBlur: true),

                        TextInput::make('reference')
                            ->placeholder('e.g. HLB Sep 2026')
                            ->maxLength(255),
                    ])
                    ->columnSpan(['lg' => 1]),

                Section::make('Entries')
                    ->description('Leave everything unticked to include every unreconciled entry up to the closing date.')
                    ->schema([
                        CheckboxList::make('transaction_ids')
                            ->hiddenLabel()
                            ->options(fn (Get $get): array => static::candidateOptions($get))
                            ->bulkToggleable()
                            ->live()
                            ->columns(1),

                        TextEntry::make('check')
                            ->label('Check')
                            ->state(fn (Get $get): ?string => static::previewCheck($get)),
                    ])
                    ->columnSpan(['lg' => 2]),
            ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Statement')
                    ->schema([
                        TextEntry::make('account.name')->label('Account'),
                        TextEntry::make('closing_date')->date(),
                        TextEntry::make('closing_balance')
                            ->formatStateUsing(fn (Statement $record): string => $record->account->currency.' '.number_format($record->closing_balance, 2)),
                        TextEntry::make('reference')->placeholder('—'),
                    ])
                    ->columns(4)
                    ->columnSpanFull(),

                Section::make('Reconciled entries')
                    ->schema([
                        RepeatableEntry::make('transactions')
                            ->hiddenLabel()
                            ->schema([
                                TextEntry::make('date')->date(),
                                TextEntry::make('description'),
                                TextEntry::make('type')->badge(),
                                TextEntry::make('amount')->numeric(2),
                            ])
                            ->columns(4),
                    ])
                    ->columnSpanFull(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('account.name')
                    ->label('Account')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('closing_date')
                    ->date()
                    ->sortable(),
                TextColumn::make('closing_balance')
                    ->formatStateUsing(fn (Statement $record): string => $record->account->currency.' '.number_format($record->closing_balance, 2)),
                TextColumn::make('reference')
                    ->placeholder('—')
                    ->searchable(),
                TextColumn::make('transactions_count')
                    ->counts('transactions')
                    ->label('Entries'),
            ])
            ->filters([
                SelectFilter::make('account_id')
                    ->label('Account')
                    ->relationship('account', 'name', fn (Builder $query) => $query->where('user_id', auth()->id())),
            ])
            ->recordActions([
                ViewAction::make(),
                static::deleteAction(),
            ])
            ->defaultSort('closing_date', 'desc');
    }

    /**
     * Deleting a statement unreconciles its entries so they can be corrected and
     * reconciled again.
     */
    public static function deleteAction(): DeleteAction
    {
        return DeleteAction::make()
            ->modalDescription('Its entries become unreconciled again, so they can be edited and reconciled afresh.')
            ->using(fn (Statement $record): bool => $record->undo());
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->where('user_id', auth()->id())
            ->with('account');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListStatements::route('/'),
            'create' => CreateStatement::route('/create'),
            'view' => ViewStatement::route('/{record}'),
        ];
    }

    /**
     * @return array<int, string>
     */
    protected static function candidateOptions(Get $get): array
    {
        $account = static::selectedAccount($get);

        if (! $account || blank($get('closing_date'))) {
            return [];
        }

        return $account->allTransactions()
            ->where('user_id', auth()->id())
            ->where('is_reconciled', false)
            ->whereRaw($account->statement_date_basis->column().' <= ?', [Carbon::parse($get('closing_date'))->toDateString()])
            ->orderBy('date')
            ->get()
            ->mapWithKeys(fn (Transaction $transaction): array => [
                $transaction->id => sprintf(
                    '%s · %s · %s',
                    $transaction->date->toDateString(),
                    $transaction->description,
                    number_format($account->effectInCents($transaction) / 100, 2),
                ),
            ])
            ->all();
    }

    protected static function previewCheck(Get $get): ?string
    {
        $account = static::selectedAccount($get);

        if (! $account || blank($get('closing_date')) || ! is_numeric(str_replace(',', '', (string) $get('closing_balance')))) {
            return 'Pick an account, closing date and closing balance to check the statement.';
        }

        try {
            $result = app(StatementReconciliationService::class)->reconcile(
                $account,
                Carbon::parse($get('closing_date')),
                (float) str_replace(',', '', (string) $get('closing_balance')),
                filled($get('transaction_ids')) ? array_map('intval', $get('transaction_ids')) : null,
                dryRun: true,
            );
        } catch (InvalidArgumentException $exception) {
            return $exception->getMessage();
        }

        return static::describeChecks($result['checks'], $account->currency);
    }

    /**
     * @param  array<string, array<string, mixed>>  $checks
     */
    public static function describeChecks(array $checks, string $currency): string
    {
        $balance = $checks['balance'];
        $lines = [sprintf(
            '%s Bokku balance %s %s vs statement %s %s (difference %s).',
            $balance['passed'] ? '✓' : '✗',
            $currency, number_format($balance['bokku_balance'], 2),
            $currency, number_format($balance['statement_balance'], 2),
            number_format($balance['difference'], 2),
        )];

        if (isset($checks['continuity'])) {
            $continuity = $checks['continuity'];
            $lines[] = sprintf(
                '%s Previous statement %s closed at %s %s; plus these entries gives %s %s (difference %s).',
                $continuity['passed'] ? '✓' : '✗',
                $continuity['previous_closing_date'],
                $currency, number_format($continuity['previous_closing_balance'], 2),
                $currency, number_format($continuity['expected_balance'], 2),
                number_format($continuity['difference'], 2),
            );
        }

        return implode(' ', $lines);
    }

    protected static function selectedAccount(Get $get): ?Account
    {
        return filled($get('account_id'))
            ? Account::where('user_id', auth()->id())->find($get('account_id'))
            : null;
    }
}

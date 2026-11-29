<?php

namespace App\Filament\Resources\Accounts;

use App\Enums\AccountType;
use App\Enums\StatementDateBasis;
use App\Enums\TransactionType;
use App\Filament\Resources\Accounts\Pages\CreateAccount;
use App\Filament\Resources\Accounts\Pages\EditAccount;
use App\Filament\Resources\Accounts\Pages\ListAccounts;
use App\Filament\Resources\Accounts\RelationManagers\TransactionsRelationManager;
use App\Filament\Resources\Accounts\Widgets\NetWorthOverview;
use App\Models\Account;
use App\Models\Transaction;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\ColorPicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Livewire\Component;

class AccountResource extends Resource
{
    protected static ?string $model = Account::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-wallet';

    protected static string|\UnitEnum|null $navigationGroup = 'Finance';

    protected static ?int $navigationSort = 1;

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Account Information')
                    ->schema([
                        TextInput::make('name')
                            ->required()
                            ->maxLength(255)
                            ->placeholder('e.g., Main Checking Account'),

                        Select::make('type')
                            ->required()
                            ->options(AccountType::class)
                            ->native(false),

                        TextInput::make('initial_balance')
                            ->required(fn (Component $livewire) => ! $livewire instanceof EditAccount)
                            ->money()
                            ->dehydrated(fn (Component $livewire) => ! $livewire instanceof EditAccount)
                            ->default(0)
                            ->prefix('MYR')
                            ->label(fn (Get $get) => match ($get('type')) {
                                AccountType::Loan => 'Total Amount Owed',
                                AccountType::CreditCard => 'Outstanding Balance',
                                default => 'Initial Balance'
                            })
                            ->helperText(fn (Get $get, Component $livewire) => $livewire instanceof EditAccount
                                    ? 'Initial balance cannot be changed after account creation. Use the "Adjust Balance" button to make adjustments.'
                                    : match ($get('type')) {
                                        AccountType::Loan => 'Enter as positive amount (e.g., 60000 for MYR 60,000 loan)',
                                        AccountType::CreditCard => 'Enter as positive amount (e.g., 5000 for MYR 5,000 outstanding balance)',
                                        default => 'Starting balance for this account'
                                    }
                            )
                            ->disabled(fn (Component $livewire) => $livewire instanceof EditAccount)
                            ->afterContent(
                                Action::make('adjustBalance')
                                    ->label('Adjust Balance')
                                    ->icon(Heroicon::Calculator)
                                    ->color('primary')
                                    ->size('sm')
                                    ->visible(fn (Component $livewire) => $livewire instanceof EditAccount)
                                    ->schema([
                                        TextInput::make('current_balance')
                                            ->label('Current Balance')
                                            ->prefix('MYR')
                                            ->disabled()
                                            ->default(fn (Component $livewire) => number_format($livewire->record->balance, 2)),

                                        TextInput::make('new_balance')
                                            ->label('New Balance')
                                            ->prefix('MYR')
                                            ->money()
                                            ->required()
                                            ->default(fn (Component $livewire) => $livewire->record->balance),

                                        Textarea::make('adjustment_note')
                                            ->label('Reason for Adjustment')
                                            ->placeholder('e.g., Bank reconciliation, correction, initial import adjustment')
                                            ->maxLength(500),
                                    ])
                                    ->modalHeading('Adjust Account Balance')
                                    ->modalDescription('This will create a balance adjustment transaction to change your account balance.')
                                    ->action(function (array $data, Component $livewire): void {
                                        $currentBalance = $livewire->record->balance;
                                        $newBalance = (float) $data['new_balance'];
                                        $adjustmentAmount = $newBalance - $currentBalance;

                                        if ($adjustmentAmount == 0) {
                                            Notification::make()
                                                ->title('No adjustment needed')
                                                ->body('The new balance is the same as the current balance.')
                                                ->warning()
                                                ->send();

                                            return;
                                        }

                                        $isIncrease = $livewire->record->isLiability()
                                            ? $adjustmentAmount < 0
                                            : $adjustmentAmount > 0;

                                        // Create adjustment transaction
                                        Transaction::create([
                                            'user_id' => auth()->id(),
                                            'account_id' => $livewire->record->id,
                                            'type' => $isIncrease ? TransactionType::Income : TransactionType::Expense,
                                            'amount' => abs($adjustmentAmount),
                                            'description' => 'Balance Adjustment: '.($data['adjustment_note'] ?? 'Manual balance adjustment'),
                                            'date' => now(),
                                            'category_id' => null, // No category for adjustments
                                        ]);

                                        // Update the account balance
                                        $livewire->record->updateBalance();

                                        Notification::make()
                                            ->title('Balance adjusted successfully')
                                            ->body('Account balance changed from MYR '.number_format($currentBalance, 2).' to MYR '.number_format($newBalance, 2))
                                            ->success()
                                            ->send();

                                        // Refresh the form to show updated values
                                        $livewire->refreshFormData(['initial_balance', 'balance']);
                                    })
                            ),

                        TextInput::make('balance')
                            ->label(fn (?Account $record) => $record?->isLiability() ? 'Outstanding Balance' : 'Current Balance')
                            ->prefix(fn (?Account $record) => $record?->currency)
                            ->disabled()
                            ->dehydrated(false)
                            ->formatStateUsing(fn (?string $state) => filled($state) ? number_format((float) $state, 2) : null)
                            ->visible(fn (Component $livewire) => $livewire instanceof EditAccount),

                        Select::make('currency')
                            ->required()
                            ->options([
                                'MYR' => 'MYR - Malaysian Ringgit',
                                'USD' => 'USD - US Dollar',
                                'EUR' => 'EUR - Euro',
                                'GBP' => 'GBP - British Pound',
                                'JPY' => 'JPY - Japanese Yen',
                            ])
                            ->default('MYR')
                            ->native(false),
                    ])->columns(2),

                Section::make('Additional Details')
                    ->schema([
                        TextInput::make('account_number')
                            ->maxLength(255),

                        Select::make('parent_id')
                            ->label('Parent account')
                            ->helperText('Group this account under another, e.g. a savings Pocket under its main account')
                            ->options(fn (?Account $record): array => Account::where('user_id', auth()->id())
                                ->whereNull('parent_id')
                                ->when($record, fn (Builder $query) => $query->whereKeyNot($record->getKey()))
                                ->orderBy('name')
                                ->pluck('name', 'id')
                                ->all())
                            ->searchable()
                            ->rules([
                                fn (?Account $record, Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($record, $get): void {
                                    $account = $record ? clone $record : new Account(['user_id' => auth()->id()]);
                                    $account->type = $get('type') ?? $account->type;

                                    try {
                                        $account->assertValidParent(filled($value) ? (int) $value : null);
                                    } catch (InvalidArgumentException $exception) {
                                        $fail($exception->getMessage());
                                    }
                                },
                            ]),

                        Select::make('statement_date_basis')
                            ->label('Statement cycle runs on')
                            ->options(StatementDateBasis::class)
                            ->default(StatementDateBasis::TransactionDate)
                            ->required()
                            ->native(false)
                            ->helperText('Credit cards often close statements by posting date'),

                        ColorPicker::make('color')
                            ->required()
                            ->default('#3b82f6'),

                        Textarea::make('notes')
                            ->maxLength(65535)
                            ->columnSpanFull()
                            ->placeholder(fn (Get $get) => $get('type') === AccountType::Loan
                                ? 'e.g., Monthly payment: RM 1,200, Due on 15th of each month, Loan ref: HP123456'
                                : 'Additional notes about this account'),

                        Toggle::make('exclude_from_net_worth')
                            ->label('Held for someone else')
                            ->helperText('Balances still track normally, but the "Own only" view on Net Worth History skips this account (e.g. family loans you relay).'),

                        Toggle::make('is_active')
                            ->required()
                            ->default(true)
                            ->label('Active Account'),
                    ])->columns(2),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('type')
                    ->badge(),

                TextColumn::make('balance')
                    ->label('Balance/Outstanding')
                    ->money(fn (Account $record) => strtolower($record->currency))
                    ->sortable()
                    ->formatStateUsing(fn (Account $record) => $record->formatted_balance)
                    ->color(fn (Account $record) => $record->isLiability() ? 'danger' : ($record->balance >= 0 ? 'success' : 'danger')),

                TextColumn::make('group_balance')
                    ->label('Group total')
                    ->state(fn (Account $record): ?string => $record->children->isEmpty()
                        ? null
                        : $record->currency.' '.number_format($record->groupBalance(), 2))
                    ->placeholder('—')
                    ->toggleable(),

                TextColumn::make('parent.name')
                    ->label('Parent')
                    ->placeholder('—')
                    ->toggleable(),

                TextColumn::make('currency')
                    ->badge()
                    ->color('gray'),

                TextColumn::make('account_number')
                    ->searchable()
                    ->placeholder('—')
                    ->toggleable(),

                IconColumn::make('is_active')
                    ->boolean()
                    ->label('Active'),

                TextColumn::make('updated_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('type')
                    ->options(AccountType::class),

                TernaryFilter::make('is_active')
                    ->label('Active')
                    ->placeholder('All accounts')
                    ->trueLabel('Active only')
                    ->falseLabel('Inactive only')
                    ->default(true),
            ])
            ->recordActions([
                EditAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()
                        ->using(function (DeleteBulkAction $action, Collection $records): void {
                            [$protected, $deletable] = $records->partition(fn (Account $account): bool => $account->hasReconciledTransactions());

                            $deletable->each->delete();

                            if ($protected->isNotEmpty()) {
                                Notification::make()
                                    ->title("Skipped {$protected->count()} account(s) with reconciled transactions")
                                    ->body($protected->pluck('name')->implode(', '))
                                    ->warning()
                                    ->send();
                            }
                        }),
                ]),
            ])
            ->reorderable('sort_order')
            ->defaultSort('sort_order')
            ->modifyQueryUsing(fn (Builder $query) => $query->where('user_id', auth()->id())->with(['children', 'parent']));
    }

    /**
     * @return array<int, string>
     */
    public static function getGloballySearchableAttributes(): array
    {
        return ['name', 'account_number', 'notes'];
    }

    public static function getGlobalSearchResultTitle(Model $record): string
    {
        return $record->name;
    }

    /**
     * @param  Account  $record
     * @return array<string, string>
     */
    public static function getGlobalSearchResultDetails(Model $record): array
    {
        return array_filter([
            'Type' => $record->type->getLabel(),
            'Balance' => $record->formatted_balance,
            'Parent' => $record->parent?->name,
        ]);
    }

    public static function getGlobalSearchEloquentQuery(): Builder
    {
        return parent::getGlobalSearchEloquentQuery()
            ->where('user_id', auth()->id())
            ->with('parent')
            ->orderByDesc('is_active')
            ->orderBy('name');
    }

    public static function getRelations(): array
    {
        return [
            TransactionsRelationManager::class,
        ];
    }

    public static function getWidgets(): array
    {
        return [
            NetWorthOverview::class,
        ];
    }

    /**
     * Record pages, actions and global search only ever see the current user's data.
     */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('user_id', auth()->id());
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAccounts::route('/'),
            'create' => CreateAccount::route('/create'),
            'edit' => EditAccount::route('/{record}/edit'),
        ];
    }

    public static function getNavigationBadge(): ?string
    {
        return static::getModel()::where('user_id', auth()->id())->count();
    }
}

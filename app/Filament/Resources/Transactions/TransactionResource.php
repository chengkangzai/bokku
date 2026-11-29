<?php

namespace App\Filament\Resources\Transactions;

use App\Enums\TransactionType;
use App\Filament\Resources\Transactions\Pages\CreateTransaction;
use App\Filament\Resources\Transactions\Pages\EditTransaction;
use App\Filament\Resources\Transactions\Pages\ListTransactions;
use App\Models\Account;
use App\Models\Category;
use App\Models\Payee;
use App\Models\Transaction;
use App\Models\TransactionRule;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\ColorPicker;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;
use Filament\Forms\Components\SpatieTagsInput;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\SelectColumn;
use Filament\Tables\Columns\SpatieMediaLibraryImageColumn;
use Filament\Tables\Columns\SpatieTagsColumn;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Spatie\Tags\Tag;

class TransactionResource extends Resource
{
    protected static ?string $model = Transaction::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-arrows-right-left';

    protected static string|\UnitEnum|null $navigationGroup = 'Finance';

    protected static ?int $navigationSort = 2;

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->columns([
                'default' => 1,
                'lg' => 3,
            ])
            ->components([
                Grid::make(1)
                    ->schema([
                        Section::make('Transaction Details')
                            ->schema([
                                Toggle::make('force_edit')
                                    ->label('Edit reconciled amounts, dates and accounts')
                                    ->helperText('This transaction is reconciled against a statement, so these fields are locked.')
                                    ->dehydrated(false)
                                    ->live()
                                    ->visible(fn (?Transaction $record): bool => (bool) $record?->is_reconciled)
                                    ->columnSpanFull(),

                                Radio::make('type')
                                    ->disabled(fn (?Transaction $record, Get $get): bool => static::isLocked($record, $get))
                                    ->required()
                                    ->options(TransactionType::class)
                                    ->inline()
                                    ->default(TransactionType::Expense)
                                    ->inlineLabel(false)
                                    ->reactive()
                                    ->afterStateUpdated(fn (callable $set) => $set('category_id', null))
                                    ->columnSpanFull(),

                                TextInput::make('amount')
                                    ->disabled(fn (?Transaction $record, Get $get): bool => static::isLocked($record, $get))
                                    ->required()
                                    ->money()
                                    ->prefix('RM')
                                    ->minValue(0.01)
                                    ->reactive()
                                    ->helperText(function (Get $get, $state) {
                                        $accountId = $get('account_id');
                                        $type = $get('type');
                                        $amount = (float) $state;

                                        if (! $accountId || ! $type || ! $amount) {
                                            return null;
                                        }

                                        $account = Account::where('user_id', auth()->id())->find($accountId);

                                        if (! $account) {
                                            return null;
                                        }

                                        return $account->getBalanceWarningMessage($amount, $type);
                                    }),

                                DatePicker::make('date')
                                    ->disabled(fn (?Transaction $record, Get $get): bool => static::isLocked($record, $get))
                                    ->required()
                                    ->default(now())
                                    ->maxDate(now()),

                                Textarea::make('description')
                                    ->columnSpanFull()
                                    ->required()
                                    ->maxLength(255)
                                    ->placeholder('e.g., Grocery shopping at Walmart'),
                            ])->columns([
                                'default' => 1,
                                'sm' => 2,
                            ]),

                        Section::make('Accounts & Category')
                            ->schema([
                                Select::make('account_id')
                                    ->disabled(fn (?Transaction $record, Get $get): bool => static::isLocked($record, $get))
                                    ->label(fn (Get $get) => match ($get('type')) {
                                        TransactionType::Income => 'To Account',
                                        TransactionType::Expense, TransactionType::Transfer => 'From Account',
                                        default => 'Account'
                                    })
                                    ->relationship(
                                        'account',
                                        'name',
                                        fn (Builder $query) => $query->where('user_id', auth()->id())->where('is_active', true)
                                    )
                                    ->required()
                                    ->native(false)
                                    ->reactive()
                                    ->visible(fn (Get $get) => ! empty($get('type')) && in_array($get('type'), [TransactionType::Income, TransactionType::Expense, TransactionType::Transfer]))
                                    ->helperText(fn (Get $get) => empty($get('type')) ? 'Please select a transaction type first' : null
                                    ),

                                Select::make('to_account_id')
                                    ->disabled(fn (?Transaction $record, Get $get): bool => static::isLocked($record, $get))
                                    ->label('To Account')
                                    ->relationship(
                                        'toAccount',
                                        'name',
                                        fn (Builder $query) => $query->where('user_id', auth()->id())->where('is_active', true)
                                    )
                                    ->required()
                                    ->native(false)
                                    ->visible(fn (Get $get) => $get('type') === TransactionType::Transfer),

                                Select::make('category_id')
                                    ->relationship(
                                        'category',
                                        'name',
                                        fn (Builder $query, Get $get) => $query->where('user_id', auth()->id())
                                            ->when($get('type'), fn ($q, $type) => $q->where('type', $type))
                                    )
                                    ->native(false)
                                    ->searchable()
                                    ->preload()
                                    ->reactive()
                                    ->getOptionLabelFromRecordUsing(fn ($record) => $record->name)
                                    ->helperText(function (Get $get, $state) {
                                        $categoryId = $state;
                                        $amount = (float) $get('amount');
                                        $type = $get('type');

                                        if (! $categoryId || ! $amount || $type !== TransactionType::Expense) {
                                            return null;
                                        }

                                        $category = Category::where('user_id', auth()->id())->find($categoryId);

                                        if (! $category) {
                                            return null;
                                        }

                                        return $category->getBudgetWarning($amount);
                                    })
                                    ->createOptionForm(fn (Get $get) => [
                                        TextInput::make('name')
                                            ->required()
                                            ->maxLength(255)
                                            ->placeholder('e.g., Groceries, Salary'),
                                        Select::make('type')
                                            ->required()
                                            ->options([
                                                TransactionType::Income->value => 'Income',
                                                TransactionType::Expense->value => 'Expense',
                                            ])
                                            ->default($get('type'))
                                            ->disabled()
                                            ->dehydrated(),
                                        ColorPicker::make('color')
                                            ->required()
                                            ->default('#6b7280'),
                                        Hidden::make('user_id')
                                            ->default(auth()->id()),
                                        Hidden::make('sort_order')
                                            ->default(0),
                                    ])
                                    ->createOptionUsing(function (array $data, Get $get) {
                                        $data['user_id'] = auth()->id();
                                        $data['type'] = $get('type');

                                        return Category::create($data)->getKey();
                                    })
                                    ->createOptionModalHeading('Create New Category')
                                    ->visible(fn (Get $get) => ! empty($get('type')) && in_array($get('type'), [TransactionType::Income, TransactionType::Expense])),

                                Select::make('payee_id')
                                    ->label('Payee')
                                    ->relationship(
                                        'payee',
                                        'name',
                                        fn (Builder $query) => $query->where('user_id', auth()->id())->where('is_active', true)
                                    )
                                    ->native(false)
                                    ->searchable()
                                    ->preload()
                                    ->reactive()
                                    ->afterStateUpdated(function ($state, Set $set, Get $get) {
                                        if (! $state || $get('category_id')) {
                                            return;
                                        }

                                        $payee = Payee::where('user_id', auth()->id())->find($state);

                                        if ($payee && $payee->default_category_id) {
                                            $set('category_id', $payee->default_category_id);
                                        }
                                    })
                                    ->helperText('Selecting a payee with a default category will auto-fill the category')
                                    ->visible(fn (Get $get) => ! empty($get('type')) && in_array($get('type'), [TransactionType::Income, TransactionType::Expense])),
                            ])
                            ->columns(2)
                            ->description(fn (Get $get) => empty($get('type')) ? 'Select a transaction type to see available options' : null),

                    ])
                    ->columnSpan([
                        'default' => 1,
                        'lg' => 2,
                    ]),

                Grid::make(1)
                    ->schema([
                        Section::make('Attachments')
                            ->schema([
                                SpatieMediaLibraryFileUpload::make('receipts')
                                    ->collection('receipts')
                                    ->multiple()
                                    ->reorderable()
                                    ->maxFiles(5)
                                    ->openable()
                                    ->downloadable()
                                    ->optimize('webp', 100)
                                    ->acceptedFileTypes([
                                        'image/jpeg',
                                        'image/png',
                                        'image/gif',
                                        'image/webp',
                                        'application/pdf',
                                    ])
                                    ->maxSize(12288) // 12MB in KB
                                    ->label('Upload Receipts')
                                    ->helperText('Upload receipts, invoices, or related documents (max 5 files, 12MB each)')
                                    ->columnSpanFull(),
                            ]),

                        Section::make('Additional Information')
                            ->schema([
                                TextInput::make('reference')
                                    ->maxLength(255)
                                    ->placeholder('Check number, invoice #, etc.'),

                                DatePicker::make('posting_date')
                                    ->disabled(fn (?Transaction $record, Get $get): bool => static::isLocked($record, $get))
                                    ->helperText('When the bank posted it, if different from the transaction date'),

                                Grid::make(2)
                                    ->schema([
                                        TextInput::make('original_amount')
                                            ->label('Original amount')
                                            ->money(),

                                        TextInput::make('original_currency')
                                            ->label('Original currency')
                                            ->length(3)
                                            ->placeholder('USD')
                                            ->dehydrateStateUsing(fn (?string $state): ?string => $state ? strtoupper($state) : null),
                                    ]),

                                Select::make('refund_of_id')
                                    ->label('Refund of')
                                    ->relationship(
                                        'refundOf',
                                        'description',
                                        fn (Builder $query, ?Transaction $record) => $query->where('user_id', auth()->id())
                                            ->when($record, fn (Builder $q) => $q->whereKeyNot($record->getKey()))
                                    )
                                    ->getOptionLabelFromRecordUsing(fn (Transaction $transaction): string => "{$transaction->date->toDateString()} · {$transaction->description} · ".number_format($transaction->amount, 2))
                                    ->searchable(['description'])
                                    ->helperText('Link a refund to the charge it reverses'),

                                Textarea::make('notes')
                                    ->maxLength(65535)
                                    ->columnSpanFull(),

                                SpatieTagsInput::make('tags')
                                    ->type(fn () => 'user_'.auth()->id())
                                    ->suggestions(function () {
                                        return Tag::getWithType('user_'.auth()->id())->pluck('name');
                                    })
                                    ->columnSpanFull()
                                    ->placeholder('Add tags to organize transactions'),

                                Toggle::make('is_reconciled')
                                    ->label('Reconciled')
                                    ->helperText('Mark as reconciled when verified against bank statement'),
                            ]),

                        Section::make('Automation')
                            ->schema([
                                TextEntry::make('matching_rules')
                                    ->label('Matching Rules')
                                    ->state(function ($get) {
                                        $description = $get('description');
                                        $amount = $get('amount');
                                        $type = $get('type');

                                        if (! $description && ! $amount) {
                                            return 'Enter description or amount to see matching rules';
                                        }

                                        // Find matching rules
                                        $rules = TransactionRule::where('user_id', auth()->id())
                                            ->where('is_active', true)
                                            ->where(function ($query) use ($type) {
                                                $query->where('apply_to', 'all')
                                                    ->orWhere('apply_to', $type->value);
                                            })
                                            ->orderBy('priority', 'desc')
                                            ->get();

                                        $matchingRules = [];
                                        foreach ($rules as $rule) {
                                            // Create a temporary transaction object for matching
                                            $tempTransaction = new Transaction([
                                                'description' => $description ?? '',
                                                'amount' => $amount ?? 0,
                                                'type' => $type ?? TransactionType::Expense,
                                                'category_id' => $get('category_id'),
                                                'user_id' => auth()->id(),
                                            ]);

                                            if ($rule->matches($tempTransaction)) {
                                                $matchingRules[] = $rule->name;
                                            }
                                        }

                                        if (empty($matchingRules)) {
                                            return 'No matching rules found';
                                        }

                                        return '✓ Will apply: '.implode(', ', $matchingRules);
                                    })
                                    ->helperText('Rules will apply automatically when saving')
                                    ->visible(fn ($operation) => $operation === 'create'),
                            ])
                            ->visible(fn ($operation) => $operation === 'create'),
                    ])
                    ->columnSpan([
                        'default' => 1,
                        'lg' => 1,
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('date')
                    ->date()
                    ->sortable()
                    ->searchable(),

                TextColumn::make('type')
                    ->badge(),

                TextColumn::make('description')
                    ->searchable()
                    ->limit(30),

                TextColumn::make('amount')
                    ->money('myr')
                    ->sortable()
                    ->color(fn (Transaction $record) => $record->type->getColor())
                    ->summarize(Sum::make()->money('MYR', divideBy: 100)),

                TextColumn::make('account.name')
                    ->label('Account')
                    ->sortable()
                    ->visible(fn () => true),

                SelectColumn::make('category_id')
                    ->label('Category')
                    ->options(fn (Transaction $record): array => static::categoryOptionsFor($record->type))
                    ->selectablePlaceholder(true)
                    ->placeholder('— uncategorized —')
                    ->disabled(fn (Transaction $record): bool => $record->type === TransactionType::Transfer)
                    ->sortable(),

                TextColumn::make('payee.name')
                    ->label('Payee')
                    ->placeholder('—')
                    ->searchable()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('toAccount.name')
                    ->label('To')
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),

                IconColumn::make('is_reconciled')
                    ->boolean()
                    ->label('✓'),

                TextColumn::make('reference')
                    ->searchable()
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('appliedRule.name')
                    ->label('Applied Rule')
                    ->badge()
                    ->color('info')
                    ->toggleable(isToggledHiddenByDefault: true),

                SpatieTagsColumn::make('tags')
                    ->type(fn () => 'user_'.auth()->id())
                    ->toggleable(isToggledHiddenByDefault: true),

                SpatieMediaLibraryImageColumn::make('receipts')
                    ->collection('receipts')
                    ->label('Attachments')
                    ->circular()
                    ->stacked()
                    ->limit(3)
                    ->limitedRemainingText()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('type')
                    ->options(TransactionType::class),

                SelectFilter::make('account_id')
                    ->label('Account')
                    ->relationship(
                        'account',
                        'name',
                        fn (Builder $query) => $query->where('user_id', auth()->id())
                    ),

                SelectFilter::make('category_id')
                    ->label('Category')
                    ->relationship(
                        'category',
                        'name',
                        fn (Builder $query) => $query->where('user_id', auth()->id())
                    ),

                SelectFilter::make('payee_id')
                    ->label('Payee')
                    ->relationship(
                        'payee',
                        'name',
                        fn (Builder $query) => $query->where('user_id', auth()->id())
                    ),

                Filter::make('uncategorized')
                    ->label('Uncategorized only')
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query->whereNull('category_id')),

                Filter::make('date')
                    ->schema([
                        DatePicker::make('from'),
                        DatePicker::make('until'),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['from'] ?? null, fn (Builder $query, string $date) => $query->whereDate('date', '>=', $date))
                        ->when($data['until'] ?? null, fn (Builder $query, string $date) => $query->whereDate('date', '<=', $date))),

                TernaryFilter::make('is_reconciled')
                    ->label('Reconciled')
                    ->placeholder('All transactions')
                    ->trueLabel('Reconciled only')
                    ->falseLabel('Unreconciled only'),
            ])
            ->recordActions([
                Action::make('apply_rules')
                    ->label('Apply Rules')
                    ->icon('heroicon-o-sparkles')
                    ->color('info')
                    ->requiresConfirmation()
                    ->modalHeading('Apply Rules')
                    ->modalDescription('This will apply matching automation rules to this transaction.')
                    ->action(function ($record) {
                        TransactionRule::applyRules($record);
                        $record->refresh();

                        if ($record->applied_rule_id) {
                            Notification::make()
                                ->title('Rules Applied')
                                ->success()
                                ->body("Applied rule: {$record->appliedRule->name}")
                                ->send();
                        } else {
                            Notification::make()
                                ->title('No Rules Applied')
                                ->warning()
                                ->body('No matching rules found for this transaction.')
                                ->send();
                        }
                    })
                    ->visible(fn ($record) => ! $record->applied_rule_id),
                EditAction::make(),
                static::deleteAction(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    BulkAction::make('apply_rules_bulk')
                        ->label('Apply Rules')
                        ->icon('heroicon-o-sparkles')
                        ->color('info')
                        ->requiresConfirmation()
                        ->modalHeading('Apply Rules to Selected Transactions')
                        ->modalDescription('This will apply matching automation rules to all selected transactions.')
                        ->action(function ($records) {
                            $applied = 0;
                            $skipped = 0;

                            foreach ($records as $transaction) {
                                if (! $transaction->applied_rule_id) {
                                    TransactionRule::applyRules($transaction);
                                    $transaction->refresh();

                                    if ($transaction->applied_rule_id) {
                                        $applied++;
                                    } else {
                                        $skipped++;
                                    }
                                } else {
                                    $skipped++;
                                }
                            }

                            Notification::make()
                                ->title('Rules Applied')
                                ->success()
                                ->body("Applied rules to {$applied} transaction(s). Skipped {$skipped}.")
                                ->send();
                        })
                        ->deselectRecordsAfterCompletion(),
                    BulkAction::make('bulk_update')
                        ->label('Update selected')
                        ->icon('heroicon-o-pencil-square')
                        ->schema([
                            Select::make('category_id')
                                ->label('Category')
                                ->options(fn (): array => Category::where('user_id', auth()->id())->orderBy('name')->pluck('name', 'id')->all())
                                ->searchable(),
                            Select::make('payee_id')
                                ->label('Payee')
                                ->options(fn (): array => Payee::where('user_id', auth()->id())->orderBy('name')->pluck('name', 'id')->all())
                                ->searchable(),
                            Textarea::make('notes')
                                ->helperText('Leave empty to keep each transaction\'s notes'),
                            TagsInput::make('add_tags')
                                ->label('Add tags'),
                        ])
                        ->action(function (Collection $records, array $data): void {
                            $updates = array_filter(
                                Arr::only($data, ['category_id', 'payee_id', 'notes']),
                                fn (mixed $value): bool => filled($value),
                            );

                            $records->each(function (Transaction $transaction) use ($updates, $data): void {
                                if ($updates !== []) {
                                    $transaction->update($updates);
                                }

                                if (filled($data['add_tags'] ?? null)) {
                                    $transaction->attachUserTag($data['add_tags']);
                                }
                            });

                            Notification::make()
                                ->title("Updated {$records->count()} transaction(s)")
                                ->success()
                                ->send();
                        })
                        ->deselectRecordsAfterCompletion(),
                    BulkAction::make('reconcile')
                        ->label('Mark reconciled')
                        ->icon('heroicon-o-check-badge')
                        ->color('success')
                        ->action(fn (Collection $records) => $records->each->update(['is_reconciled' => true]))
                        ->deselectRecordsAfterCompletion(),
                    BulkAction::make('unreconcile')
                        ->label('Mark unreconciled')
                        ->icon('heroicon-o-x-circle')
                        ->color('gray')
                        ->action(fn (Collection $records) => $records->each->update(['is_reconciled' => false]))
                        ->deselectRecordsAfterCompletion(),
                    BulkAction::make('delete_selected')
                        ->label('Delete selected')
                        ->icon('heroicon-o-trash')
                        ->color('danger')
                        ->requiresConfirmation()
                        ->schema([
                            Checkbox::make('include_reconciled')
                                ->label('Also delete reconciled transactions')
                                ->helperText('Reconciled transactions are skipped unless you tick this.'),
                        ])
                        ->action(function (Collection $records, array $data): void {
                            $includeReconciled = (bool) ($data['include_reconciled'] ?? false);
                            [$toDelete, $skipped] = $records->partition(
                                fn (Transaction $transaction): bool => $includeReconciled || ! $transaction->is_reconciled
                            );

                            DB::transaction(fn () => $toDelete->each(
                                fn (Transaction $transaction) => $transaction->withoutReconciliationLock()->delete()
                            ));

                            Notification::make()
                                ->title("Deleted {$toDelete->count()} transaction(s)")
                                ->body($skipped->isNotEmpty() ? "Skipped {$skipped->count()} reconciled transaction(s)." : null)
                                ->success()
                                ->send();
                        })
                        ->deselectRecordsAfterCompletion(),
                ]),
            ])
            ->defaultSort('date', 'desc')
            ->modifyQueryUsing(fn (Builder $query) => $query->where('user_id', auth()->id()));
    }

    /**
     * @return array<int, string>
     */
    public static function getGloballySearchableAttributes(): array
    {
        return ['description', 'reference', 'notes', 'payee.name'];
    }

    public static function getGlobalSearchResultTitle(Model $record): string
    {
        return $record->description;
    }

    /**
     * @param  Transaction  $record
     * @return array<string, string>
     */
    public static function getGlobalSearchResultDetails(Model $record): array
    {
        return array_filter([
            'Date' => $record->date->toDateString(),
            'Amount' => ($record->account?->currency ?? 'MYR').' '.number_format($record->amount, 2),
            'Account' => $record->type === TransactionType::Transfer
                ? "{$record->fromAccount?->name} → {$record->toAccount?->name}"
                : $record->account?->name,
            'Payee' => $record->payee?->name,
        ]);
    }

    public static function getGlobalSearchEloquentQuery(): Builder
    {
        return parent::getGlobalSearchEloquentQuery()
            ->where('user_id', auth()->id())
            ->with(['account', 'fromAccount', 'toAccount', 'payee'])
            ->orderByDesc('date')
            ->orderByDesc('id');
    }

    /**
     * A search that reads as an amount ("2342", "2,342.00", "RM 2342") also
     * matches transactions of exactly that amount.
     */
    protected static function applyGlobalSearchAttributeConstraints(Builder $query, string $search): void
    {
        $amount = preg_replace('/^\s*(rm|myr)\s*/i', '', str_replace(',', '', $search));

        if (! preg_match('/^\d+(\.\d{1,2})?$/', trim($amount))) {
            parent::applyGlobalSearchAttributeConstraints($query, $search);

            return;
        }

        $cents = (int) round((float) $amount * 100);

        $query->where(function (Builder $query) use ($cents, $search): void {
            $query->where('amount', $cents)
                ->orWhere(fn (Builder $text) => parent::applyGlobalSearchAttributeConstraints($text, $search));
        });
    }

    /**
     * Whether locked fields should be read-only: the transaction is reconciled and
     * the user has not switched on force edit.
     */
    public static function isLocked(?Transaction $record, Get $get): bool
    {
        return (bool) $record?->is_reconciled && ! $get('force_edit');
    }

    /**
     * Delete action that asks for explicit confirmation before deleting a
     * reconciled transaction, which bypasses the reconciliation lock.
     */
    public static function deleteAction(): DeleteAction
    {
        return DeleteAction::make()
            ->schema(fn (?Transaction $record): array => $record?->is_reconciled ? [
                Checkbox::make('confirm_reconciled')
                    ->label('This transaction is reconciled against a statement. Delete it anyway.')
                    ->accepted(),
            ] : [])
            ->using(function (Transaction $record, array $data): bool {
                if ($data['confirm_reconciled'] ?? false) {
                    $record->withoutReconciliationLock();
                }

                return (bool) $record->delete();
            });
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    /**
     * @return array<int, string>
     */
    protected static function categoryOptionsFor(TransactionType $type): array
    {
        if ($type === TransactionType::Transfer) {
            return [];
        }

        return static::userCategoryOptions(auth()->id(), $type);
    }

    /**
     * Memoized for the current request only, so new categories show up on the next one.
     *
     * @return array<int, string>
     */
    protected static function userCategoryOptions(?int $userId, TransactionType $type): array
    {
        return once(fn (): array => Category::query()
            ->where('user_id', $userId)
            ->where('type', $type->value)
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all());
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
            'index' => ListTransactions::route('/'),
            'create' => CreateTransaction::route('/create'),
            'edit' => EditTransaction::route('/{record}/edit'),
        ];
    }

    public static function getNavigationBadge(): ?string
    {
        $count = static::getModel()::where('user_id', auth()->id())
            ->whereDate('date', today())
            ->count();

        return $count > 0 ? $count : null;
    }
}

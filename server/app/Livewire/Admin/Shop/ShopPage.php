<?php

declare(strict_types=1);

namespace App\Livewire\Admin\Shop;

use App\Actions\IssuePairingCode;
use App\Enums\PaymentMode;
use App\Events\ShopChanged;
use App\Models\Machine;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Actions\CreateAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Livewire\Component;

class ShopPage extends Component implements HasActions, HasForms, HasTable
{
    use InteractsWithActions, InteractsWithForms, InteractsWithTable;

    public function table(Table $table): Table
    {
        return $table
            ->query(Machine::query()->withCount('printers'))
            ->heading('Shops')
            ->poll('10s')
            ->columns([
                TextColumn::make('business_name')->label('Shop')->searchable()->sortable()
                    ->description(fn (Machine $record): ?string => $record->branch_tag),
                TextColumn::make('status')->state(fn (Machine $record): string => $record->statusLabel())
                    ->badge()->color(fn (string $state): string => str_starts_with($state, 'Signed in') ? 'success' : 'gray'),
                IconColumn::make('online')->state(fn (Machine $record): bool => $record->isOnline())->boolean(),
                IconColumn::make('open')->boolean(),
                IconColumn::make('auto_paid')->label('Auto-paid')->boolean(),
                IconColumn::make('free_printing')->label('Free')->boolean(),
                TextColumn::make('payment_mode')->label('Payment')->formatStateUsing(fn (PaymentMode $state): string => $state->label()),
                TextColumn::make('printers_count')->label('Printers'),
            ])
            ->headerActions([
                CreateAction::make()
                    ->model(Machine::class)
                    ->schema($this->shopForm())
                    ->after(fn (Machine $record) => $this->showCode($record, app(IssuePairingCode::class)($record)))
                    ->createAnother(false)
                    ->visible(auth()->user()->can('admin:shops:create')),
            ])
            ->recordActions([
                EditAction::make()
                    ->schema($this->shopForm())
                    ->after(fn (Machine $record) => ShopChanged::dispatch($record->id))
                    ->visible(auth()->user()->can('admin:shops:update')),
                Action::make('makeCode')
                    ->label('Make code')
                    ->icon('heroicon-o-key')
                    ->requiresConfirmation()
                    ->modalDescription('Issues a new 6-digit pairing code and signs out the PC currently paired to this shop.')
                    ->action(fn (Machine $record) => $this->showCode($record, app(IssuePairingCode::class)($record)))
                    ->visible(auth()->user()->can('admin:shops:update')),
                Action::make('poster')
                    ->icon('heroicon-o-qr-code')
                    ->url(fn (Machine $record): string => route('shop.poster', $record))
                    ->openUrlInNewTab(),
            ]);
    }

    /** @return list<mixed> */
    private function shopForm(): array
    {
        return [
            Grid::make()->schema([
                TextInput::make('business_name')->label('Business name')->required()->maxLength(120),
                TextInput::make('branch_tag')->label('Branch / counter')->maxLength(60),
                TextInput::make('address')->maxLength(255),
                TextInput::make('phone')->tel()->maxLength(20),
            ]),
            Toggle::make('free_printing')
                ->label('Free printing')
                ->helperText('Customers see no prices; orders print as soon as they are placed.')
                ->live(),
            Section::make('Price per page (₹, A4)')->schema([
                Grid::make(4)->schema(collect(Machine::PRICE_KEYS)->map(fn (string $key) => $this->priceInput($key))->all()),
            ])->hidden(fn (Get $get): bool => (bool) $get('free_printing')),
            Select::make('payment_mode')
                ->label('Payment')
                ->options(collect(PaymentMode::cases())->mapWithKeys(fn (PaymentMode $mode): array => [$mode->value => $mode->label()]))
                ->default(PaymentMode::Counter->value)
                ->required()
                ->live()
                ->helperText('Online payments go through Razorpay. Refunds are made from the Razorpay dashboard.')
                ->hidden(fn (Get $get): bool => (bool) $get('free_printing')),
            Toggle::make('auto_paid')
                ->label('Auto-paid')
                ->helperText('For counter payment. On: orders print as soon as they are placed. Off: staff tap "Mark paid" after the customer pays.')
                ->hidden(fn (Get $get): bool => (bool) $get('free_printing') || in_array($get('payment_mode'), [PaymentMode::Online, PaymentMode::Online->value], true)),
            Section::make('Separator sheets')
                ->description('Blank sheets around each printed document, so staff can tell customers\' prints apart. A double-sided separator is a whole sheet.')
                ->schema([
                    Grid::make(2)->schema([
                        $this->separatorSelect('separators_before', 'Before each document'),
                        $this->separatorSelect('separators_after', 'After each document'),
                    ]),
                ]),
        ];
    }

    private function separatorSelect(string $name, string $label): Select
    {
        return Select::make($name)->label($label)->options([0 => '0', 1 => '1', 2 => '2', 3 => '3'])->default(1)->required();
    }

    private function priceInput(string $key): TextInput
    {
        return TextInput::make("pricing.{$key}")
            ->label(str($key)->replace('_', ' ')->replace('bw', 'B&W')->ucfirst()->toString())
            ->numeric()->minValue(0)->step(0.01)->required()
            ->formatStateUsing(fn ($state) => $state === null ? null : $state / 100)
            ->dehydrateStateUsing(fn ($state): int => (int) round(((float) $state) * 100));
    }

    private function showCode(Machine $machine, string $code): void
    {
        Notification::make()
            ->success()
            ->title("Pairing code for {$machine->business_name}: {$code}")
            ->body('Type it into "Pair this PC" on the shop computer. It works once, for 30 minutes.')
            ->persistent()
            ->send();
    }

    public function render(): View
    {
        return view('livewire.base-page');
    }
}

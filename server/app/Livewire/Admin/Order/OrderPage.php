<?php

declare(strict_types=1);

namespace App\Livewire\Admin\Order;

use App\Actions\CancelOrder;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Models\Document;
use App\Models\Order;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Livewire\Component;

class OrderPage extends Component implements HasActions, HasForms, HasTable
{
    use InteractsWithActions, InteractsWithForms, InteractsWithTable;

    public function table(Table $table): Table
    {
        return $table
            ->query(Order::query()->with(['machine', 'documents'])->latest())
            ->heading('Orders')
            ->poll('10s')
            ->columns([
                TextColumn::make('created_at')->label('Placed')->since()->sortable(),
                TextColumn::make('machine.business_name')->label('Shop')->searchable(),
                TextColumn::make('pickup_code')->label('Pickup')->searchable(),
                TextColumn::make('status')->badge()->formatStateUsing(fn (OrderStatus $state): string => str($state->value)->replace('_', ' ')->ucfirst()->toString()),
                TextColumn::make('total_paise')->label('Total')->money('INR', divideBy: 100),
                TextColumn::make('payment_method')->label('Payment')
                    ->formatStateUsing(fn (PaymentMethod $state): string => $state->label())
                    ->description(fn (Order $record): ?string => $record->razorpay_payment_id)
                    ->url(fn (Order $record): ?string => $record->razorpay_payment_id
                        ? "https://dashboard.razorpay.com/app/payments/{$record->razorpay_payment_id}" : null, shouldOpenInNewTab: true),
                TextColumn::make('documents')
                    ->state(fn (Order $record): array => $record->documents->map(fn (Document $document): string => $this->describe($document))->all())
                    ->listWithLineBreaks(),
            ])
            ->filters([
                SelectFilter::make('status')->options(collect(OrderStatus::cases())->mapWithKeys(fn (OrderStatus $s) => [$s->value => $s->value])),
                SelectFilter::make('machine')->relationship('machine', 'business_name')->label('Shop'),
            ])
            ->recordActions([
                Action::make('cancel')
                    ->color('danger')
                    ->icon('heroicon-o-x-circle')
                    ->requiresConfirmation()
                    ->modalDescription(fn (Order $record): string => 'Cancels the order, stops any unprinted documents and deletes the uploaded files.'
                        .($record->razorpay_payment_id ? " Paid online ({$record->razorpay_payment_id}): refund it from the Razorpay dashboard." : ''))
                    ->action(fn (Order $record) => app(CancelOrder::class)($record))
                    ->visible(fn (Order $record): bool => $record->status->isOpen() && auth()->user()->can('admin:orders:update')),
            ]);
    }

    private function describe(Document $document): string
    {
        $pages = $document->printed_pages !== null ? " · {$document->printed_pages} pages" : '';
        $reason = $document->reason ? " ({$document->reason})" : '';

        return "{$document->name}: {$document->state->label()}{$pages}{$reason}";
    }

    public function render(): View
    {
        return view('livewire.base-page');
    }
}

<?php

declare(strict_types=1);

namespace App\Features\Sales\EntryPoints\Filament;

use App\Features\Identity\Api\ListsParties;
use App\Features\Identity\Api\ResolvesParties;
use App\Features\Sales\EntryPoints\Filament\BookingResource\Pages;
use App\Features\Sales\Models\Booking;
use App\Shared\Filament\HasResourcePermissions;
use App\Shared\Filament\PageRecordLabels;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class BookingResource extends Resource
{
    use HasResourcePermissions;

    protected static string $permission = 'quotes.manage';

    protected static ?string $model = Booking::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-calendar-days';

    protected static string|\UnitEnum|null $navigationGroup = 'Sales Pipeline';

    protected static ?int $navigationSort = 10;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('order_id')->relationship('order', 'order_number')->disabled()->dehydrated(false),
            Select::make('quote_id')->relationship('quote', 'quote_number')->searchable()->preload()->disabled(fn (?Booking $record): bool => $record !== null && $record->order_id !== null),
            Select::make('buyer_party_id')->searchable()->getSearchResultsUsing(fn (string $search): array => app(ListsParties::class)->searchOptions($search))->getOptionLabelUsing(fn (mixed $value): ?string => is_string($value) ? app(ListsParties::class)->optionLabel($value) : null)->required()->disabled(fn (?Booking $record): bool => $record !== null && $record->order_id !== null),
            Select::make('seller_party_id')->searchable()->getSearchResultsUsing(fn (string $search): array => app(ListsParties::class)->searchOptions($search))->getOptionLabelUsing(fn (mixed $value): ?string => is_string($value) ? app(ListsParties::class)->optionLabel($value) : null)->required()->disabled(fn (?Booking $record): bool => $record !== null && $record->order_id !== null),
            TextInput::make('booking_number')->required()->maxLength(255)->disabled(fn (?Booking $record): bool => $record !== null && $record->order_id !== null),
            Select::make('status')->options(['pending' => 'pending', 'confirmed' => 'confirmed', 'cancelled' => 'cancelled', 'completed' => 'completed'])->required(),
            TextInput::make('currency_code')->maxLength(3)->default('MYR')->disabled(fn (?Booking $record): bool => $record !== null && $record->order_id !== null),
            TextInput::make('net_amount')->numeric()->prefix('RM')->minValue(0)->disabled(fn (?Booking $record): bool => $record !== null && $record->order_id !== null),
            DateTimePicker::make('booked_at')->disabled(fn (?Booking $record): bool => $record !== null && $record->order_id !== null),
            DateTimePicker::make('confirmed_at'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('booking_number')->sortable()->searchable(),
            TextColumn::make('order.order_number')->label('Order')->sortable()->searchable(),
            TextColumn::make('buyer_name')->label('Buyer')->state(PageRecordLabels::using('buyer_party_id', fn (string ...$ids): array => app(ResolvesParties::class)->displayNamesByIds(...$ids))),
            TextColumn::make('status')->sortable()->searchable(),
            TextColumn::make('net_amount')->sortable(),
            TextColumn::make('booked_at')->dateTime()->sortable(),
        ])->recordActions([EditAction::make()])->defaultSort('created_at', 'desc');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListBookings::route('/'),
            'create' => Pages\CreateBooking::route('/create'),
            'edit' => Pages\EditBooking::route('/{record}/edit'),
        ];
    }
}

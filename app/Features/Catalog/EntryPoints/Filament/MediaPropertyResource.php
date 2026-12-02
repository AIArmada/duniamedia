<?php

declare(strict_types=1);

namespace App\Features\Catalog\EntryPoints\Filament;

use App\Features\Catalog\EntryPoints\Filament\MediaPropertyResource\Pages;
use App\Features\Catalog\Models\MediaProperty;
use App\Features\Identity\Api\ListsParties;
use App\Features\Identity\Api\ResolvesParties;
use App\Shared\Filament\HasResourcePermissions;
use App\Shared\Filament\PageRecordLabels;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class MediaPropertyResource extends Resource
{
    use HasResourcePermissions;

    protected static string $permission = 'media.manage';

    protected static ?string $model = MediaProperty::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-building-office-2';

    protected static string|\UnitEnum|null $navigationGroup = 'Inventory';

    protected static ?int $navigationSort = 2;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('owner_party_id')->label('Owner')->searchable()->getSearchResultsUsing(fn (string $search): array => app(ListsParties::class)->searchOptions($search))->getOptionLabelUsing(fn (mixed $value): ?string => is_string($value) ? app(ListsParties::class)->optionLabel($value) : null),
            Select::make('property_type')->options(['channel' => 'channel', 'publication' => 'publication', 'website' => 'website', 'social_account' => 'social_account', 'network' => 'network', 'prospect' => 'prospect'])->required(),
            TextInput::make('name')->required()->maxLength(255),
            TextInput::make('slug')->required()->maxLength(255),
            TextInput::make('url')->maxLength(255),
            Select::make('status')->options(['active' => 'active', 'inactive' => 'inactive', 'prospect' => 'prospect', 'archived' => 'archived'])->required(),
            Textarea::make('description')->rows(4)->columnSpanFull(),
            SpatieMediaLibraryFileUpload::make('logo')->collection('logo')->image(),
            TextInput::make('brand_mark')->maxLength(255),
            TextInput::make('accent_color')->maxLength(16),
            TextInput::make('sort_order')->numeric(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('name')->sortable()->searchable(),
            TextColumn::make('owner_name')->label('Owner')->state(PageRecordLabels::using('owner_party_id', fn (string ...$ids): array => app(ResolvesParties::class)->displayNamesByIds(...$ids))),
            TextColumn::make('property_type')->sortable()->searchable(),
            TextColumn::make('status')->sortable()->searchable(),
        ])->recordActions([EditAction::make()])->defaultSort('sort_order');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListRecords::route('/'),
            'create' => Pages\CreateRecord::route('/create'),
            'edit' => Pages\EditRecord::route('/{record}'),
        ];
    }
}

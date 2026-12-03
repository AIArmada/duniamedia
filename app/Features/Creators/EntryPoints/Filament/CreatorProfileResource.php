<?php

declare(strict_types=1);

namespace App\Features\Creators\EntryPoints\Filament;

use App\Features\Creators\EntryPoints\Filament\CreatorProfileResource\Pages;
use App\Features\Creators\Models\CreatorProfile;
use App\Features\Identity\Api\ListsParties;
use App\Features\Identity\Api\ResolvesParties;
use App\Shared\Filament\HasResourcePermissions;
use App\Shared\Filament\PageRecordLabels;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class CreatorProfileResource extends Resource
{
    use HasResourcePermissions;

    protected static string $permission = 'media.manage';

    protected static ?string $model = CreatorProfile::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-user-group';

    protected static string|\UnitEnum|null $navigationGroup = 'Creator Network';

    protected static ?int $navigationSort = 2;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('creator_party_id')->searchable()->getSearchResultsUsing(fn (string $search): array => app(ListsParties::class)->searchOptions($search))->getOptionLabelUsing(fn (mixed $value): ?string => is_string($value) ? app(ListsParties::class)->optionLabel($value) : null)->required(),
            Select::make('managed_by_party_id')->searchable()->getSearchResultsUsing(fn (string $search): array => app(ListsParties::class)->searchOptions($search))->getOptionLabelUsing(fn (mixed $value): ?string => is_string($value) ? app(ListsParties::class)->optionLabel($value) : null),
            TextInput::make('creator_type')->default('creator')->required(),
            TextInput::make('slug')->required()->maxLength(255),
            TextInput::make('primary_niche')->maxLength(100),
            Select::make('social_platform')->options(['TikTok' => 'TikTok', 'Instagram' => 'Instagram', 'YouTube' => 'YouTube', 'Facebook' => 'Facebook', 'Podcast' => 'Podcast', 'Other' => 'Other']),
            TextInput::make('handle')->maxLength(255),
            Textarea::make('bio')->rows(4)->columnSpanFull(),
            TextInput::make('country_code')->maxLength(2)->default('MY'),
            TextInput::make('location_label')->maxLength(255),
            Select::make('verification_status')->options(['pending' => 'pending', 'verified' => 'verified', 'rejected' => 'rejected']),
            Select::make('status')->options(['pending' => 'pending', 'active' => 'active', 'paused' => 'paused', 'rejected' => 'rejected']),
            DateTimePicker::make('verified_at'),
            Toggle::make('is_featured'),
            SpatieMediaLibraryFileUpload::make('image')->collection('image')->image(),
            SpatieMediaLibraryFileUpload::make('gallery')->collection('gallery')->image()->multiple()->maxFiles(6)->reorderable()->columnSpanFull(),
            Select::make('pricing_mode')->options(['on_request' => 'on_request', 'indicative' => 'indicative', 'fixed' => 'fixed', 'negotiated' => 'negotiated']),
            TextInput::make('rate_from')->numeric()->prefix('RM')->minValue(0),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('creator_party_id')->label('Creator')->state(PageRecordLabels::using('creator_party_id', fn (string ...$ids): array => app(ResolvesParties::class)->displayNamesByIds(...$ids), '—'))
                ->searchable(query: fn (Builder $query, string $search): Builder => $query->whereIn('creator_party_id', app(ResolvesParties::class)->searchIdQuery('%'.$search.'%'))),
            TextColumn::make('social_platform')->sortable()->searchable(),
            TextColumn::make('primary_niche')->sortable()->searchable(),
            TextColumn::make('verification_status')->sortable()->searchable(),
            TextColumn::make('status')->sortable()->searchable(),
            TextColumn::make('is_featured')->sortable(),
        ])->recordActions([EditAction::make()])->defaultSort('created_at', 'desc');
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

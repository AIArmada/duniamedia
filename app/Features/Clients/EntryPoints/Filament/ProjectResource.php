<?php

declare(strict_types=1);

namespace App\Features\Clients\EntryPoints\Filament;

use App\Features\Clients\EntryPoints\Filament\ProjectResource\Pages;
use App\Features\Clients\Models\Project;
use App\Features\Identity\Api\ListsParties;
use App\Features\Identity\Api\ResolvesParties;
use App\Shared\Filament\HasResourcePermissions;
use App\Shared\Filament\PageRecordLabels;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class ProjectResource extends Resource
{
    use HasResourcePermissions;

    protected static string $permission = 'content.manage';

    protected static ?string $model = Project::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-photo';

    protected static string|\UnitEnum|null $navigationGroup = 'Content';

    protected static ?int $navigationSort = 4;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('client_party_id')->searchable()->getSearchResultsUsing(fn (string $search): array => app(ListsParties::class)->searchOptions($search))->getOptionLabelUsing(fn (mixed $value): ?string => is_string($value) ? app(ListsParties::class)->optionLabel($value) : null),
            TextInput::make('project_name')->required()->maxLength(255),
            TextInput::make('project_code')->required()->maxLength(255),
            TextInput::make('slug')->required()->maxLength(255),
            TextInput::make('category')->maxLength(255),
            Textarea::make('summary')->rows(4)->columnSpanFull(),
            Textarea::make('brief')->rows(4)->columnSpanFull(),
            Select::make('status')->options(['active' => 'active', 'concept' => 'concept', 'completed' => 'completed', 'archived' => 'archived'])->required(),
            DatePicker::make('starts_on'),
            DatePicker::make('ends_on'),
            SpatieMediaLibraryFileUpload::make('image')->collection('image')->image(),
            TextInput::make('sort_order')->numeric(),
            DateTimePicker::make('published_at'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('project_name')->sortable()->searchable(),
            TextColumn::make('client_party_id')->label('Client')
                ->state(PageRecordLabels::using('client_party_id', fn (string ...$ids): array => app(ResolvesParties::class)->displayNamesByIds(...$ids), '—'))
                ->searchable(query: fn (Builder $query, string $search): Builder => $query->whereIn('client_party_id', app(ResolvesParties::class)->searchIdQuery('%'.$search.'%'))),
            TextColumn::make('category')->sortable()->searchable(),
            TextColumn::make('status')->sortable()->searchable(),
            TextColumn::make('sort_order')->sortable(),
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

<?php

declare(strict_types=1);

namespace App\Shared\Filament;

use Closure;
use Filament\Tables\Contracts\HasTable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

final class PageRecordLabels
{
    public static function using(string $attribute, Closure $load, ?string $missing = null): Closure
    {
        $page = null;
        $labels = [];

        return static function (Model $record, HasTable $livewire) use ($attribute, $load, $missing, &$page, &$labels): ?string {
            $records = $livewire->getTableRecords();

            if ($page !== $records) {
                $ids = [];

                foreach ($records instanceof Collection ? $records : $records->items() as $row) {
                    if ($row instanceof Model && is_string($id = $row->getAttribute($attribute))) {
                        $ids[$id] = $id;
                    }
                }

                $labels = $ids === [] ? [] : $load(...array_values($ids));
                $page = $records;
            }

            $id = $record->getAttribute($attribute);

            return is_string($id) ? ($labels[$id] ?? $missing) : $missing;
        };
    }
}

<?php

declare(strict_types=1);

namespace App\Features\Identity\Queries;

use App\Features\Identity\Api\ListsParties;
use App\Features\Identity\Models\Party;
use Illuminate\Support\Str;

final readonly class ListParties implements ListsParties
{
    /**
     * @return array<string, string>
     */
    public function options(): array
    {
        return Party::query()->orderBy('display_name')->pluck('display_name', 'id')->all();
    }

    /** @return array<string, string> */
    public function searchOptions(string $search): array
    {
        return Party::query()
            ->whereLike('display_name', '%'.trim($search).'%')
            ->orderBy('display_name')
            ->orderBy('id')
            ->limit(50)
            ->pluck('display_name', 'id')
            ->all();
    }

    public function optionLabel(string $id): ?string
    {
        return Str::isUuid($id) ? Party::query()->whereKey($id)->value('display_name') : null;
    }
}

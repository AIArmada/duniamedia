<?php

declare(strict_types=1);

namespace App\Features\Identity\Queries;

use App\Features\Identity\Api\PartySummary;
use App\Features\Identity\Api\ResolvesParties;
use App\Features\Identity\Models\Party;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;

final readonly class FindParties implements ResolvesParties
{
    /**
     * @return array<string, PartySummary>
     */
    public function summariesByIds(string ...$ids): array
    {
        $ids = array_values(array_unique(array_filter($ids, Str::isUuid(...))));

        if ($ids === []) {
            return [];
        }

        return Party::query()
            ->with(['organization', 'media'])
            ->whereKey($ids)
            ->get()
            ->mapWithKeys(fn (Party $party): array => [$party->id => $this->summarise($party)])
            ->all();
    }

    /**
     * @return list<PartySummary>
     */
    public function byIds(string ...$ids): array
    {
        return array_values($this->summariesByIds(...$ids));
    }

    public function bySlug(string $slug): ?PartySummary
    {
        $party = Party::query()->with(['organization', 'media'])->where('slug', $slug)->first();

        return $party === null ? null : $this->summarise($party);
    }

    public function idForSlug(string $slug): ?string
    {
        return Party::query()->where('slug', $slug)->value('id');
    }

    /** @return array<string, string> */
    public function idsBySlugs(string ...$slugs): array
    {
        return $slugs === [] ? [] : Party::query()->whereIn('slug', array_values(array_unique($slugs)))->pluck('id', 'slug')->all();
    }

    public function displayName(string $id): ?string
    {
        return Str::isUuid($id) ? Party::query()->whereKey($id)->value('display_name') : null;
    }

    /** @return array<string, string> */
    public function displayNamesByIds(string ...$ids): array
    {
        $ids = array_values(array_unique(array_filter($ids, Str::isUuid(...))));

        if ($ids === []) {
            return [];
        }

        return Party::query()->whereKey($ids)->pluck('display_name', 'id')->all();
    }

    public function logoUrl(string $id): ?string
    {
        if (! Str::isUuid($id)) {
            return null;
        }

        $url = Party::query()->find($id)?->displayLogo();

        return $url === '' ? null : $url;
    }

    public function searchIdQuery(string $like): Builder
    {
        return Party::query()
            ->select('id')
            ->whereLike('display_name', $like)
            ->toBase();
    }

    private function summarise(Party $party): PartySummary
    {
        $logo = $party->displayLogo();

        return new PartySummary(
            id: $party->id,
            displayName: $party->display_name,
            slug: $party->slug,
            partyType: $party->party_type,
            sector: $party->organization?->organization_type ?? 'business',
            industry: $party->organization?->industry,
            logoUrl: $logo === '' ? null : $logo,
            notes: $party->notes,
        );
    }
}

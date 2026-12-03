<?php

declare(strict_types=1);

namespace App\Features\Creators\Queries;

use App\Features\Creators\Api\CreatorSummary;
use App\Features\Creators\Api\ListsCreators;
use App\Features\Creators\Models\CreatorProfile;
use App\Features\Identity\Api\ResolvesParties;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;

final readonly class SearchCreators implements ListsCreators
{
    public function __construct(private ResolvesParties $parties) {}

    /** @return list<CreatorSummary> */
    public function search(string $query, int $limit = 8): array
    {
        if ($limit <= 0) {
            return [];
        }

        $like = '%'.$query.'%';
        $partyIds = $this->parties->searchIdQuery($like);

        $profiles = CreatorProfile::query()
            ->publiclyListed()
            ->where(function ($sub) use ($like, $partyIds): void {
                $sub->whereLike('bio', $like)
                    ->orWhereLike('primary_niche', $like)
                    ->orWhereLike('social_platform', $like)
                    ->orWhereLike('handle', $like)
                    ->orWhereLike('slug', $like)
                    ->orWhereIn('creator_party_id', $partyIds);
            })
            ->orderByDesc('is_featured')
            ->orderBy('slug')
            ->orderBy('id')
            ->limit($limit)
            ->with('media')
            ->get(['id', 'creator_party_id', 'slug', 'primary_niche', 'social_platform', 'handle', 'bio', 'is_featured']);

        return $this->summaries($profiles);
    }

    /** @return list<CreatorSummary> */
    public function active(int $limit = 12): array
    {
        if ($limit <= 0) {
            return [];
        }

        $profiles = CreatorProfile::query()
            ->publiclyListed()
            ->orderByDesc('is_featured')
            ->orderBy('slug')
            ->orderBy('id')
            ->limit($limit)
            ->with('media')
            ->get(['id', 'creator_party_id', 'slug', 'primary_niche', 'social_platform', 'handle', 'bio', 'is_featured']);

        return $this->summaries($profiles);
    }

    /** @return list<array{id: string, name: string}> */
    public function options(): array
    {
        $profiles = CreatorProfile::query()
            ->publiclyListed()
            ->orderBy('slug')
            ->orderBy('id')
            ->get(['id', 'creator_party_id', 'slug']);

        $names = $this->names($profiles);

        return $profiles->map(fn (CreatorProfile $profile): array => [
            'id' => $profile->id,
            'name' => $names[$profile->creator_party_id] ?? $profile->slug,
        ])->all();
    }

    /**
     * @param Collection<int, CreatorProfile> $profiles
     * @return array<string, string>
     */
    private function names(Collection $profiles): array
    {
        $ids = $profiles->pluck('creator_party_id')->filter()->unique()->values()->all();

        return $this->parties->displayNamesByIds(...$ids);
    }

    /**
     * @param Collection<int, CreatorProfile> $profiles
     * @return list<CreatorSummary>
     */
    private function summaries(Collection $profiles): array
    {
        $names = $this->names($profiles);

        return $profiles->map(fn (CreatorProfile $profile): CreatorSummary => new CreatorSummary(
            id: $profile->id,
            name: $names[$profile->creator_party_id] ?? $profile->slug,
            slug: $profile->slug,
            niche: $profile->primary_niche,
            socialPlatform: $profile->social_platform,
            handle: $profile->handle,
            bio: $profile->bio,
            isFeatured: (bool) $profile->is_featured,
            imageUrl: $profile->displayImage(),
        ))->all();
    }

    /** @return array<string, string> */
    public function searchOptions(string $search): array
    {
        $like = '%'.trim($search).'%';
        $partyIds = $this->parties->searchIdQuery($like);

        $profiles = CreatorProfile::query()
            ->publiclyListed()
            ->where(fn ($query) => $query->whereLike('slug', $like)->orWhereIn('creator_party_id', $partyIds))
            ->orderBy('slug')
            ->orderBy('id')
            ->limit(50)
            ->get(['id', 'creator_party_id', 'slug']);
        $names = $this->names($profiles);

        return $profiles->mapWithKeys(fn (CreatorProfile $profile): array => [
            $profile->id => $names[$profile->creator_party_id] ?? $profile->slug,
        ])->all();
    }

    public function optionLabel(string $id): ?string
    {
        if (! Str::isUuid($id)) {
            return null;
        }

        $profile = CreatorProfile::query()->publiclyListed()->find($id, ['id', 'creator_party_id', 'slug']);

        return $profile?->displayName();
    }
}

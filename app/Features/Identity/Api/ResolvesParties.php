<?php

declare(strict_types=1);

namespace App\Features\Identity\Api;

use Illuminate\Database\Query\Builder;

interface ResolvesParties
{
    /**
     * @return array<string, PartySummary> keyed by party id
     */
    public function summariesByIds(string ...$ids): array;

    /**
     * @return list<PartySummary>
     */
    public function byIds(string ...$ids): array;

    public function bySlug(string $slug): ?PartySummary;

    public function idForSlug(string $slug): ?string;

    /** @return array<string, string> */
    public function idsBySlugs(string ...$slugs): array;

    public function displayName(string $id): ?string;

    /** @return array<string, string> */
    public function displayNamesByIds(string ...$ids): array;

    public function logoUrl(string $id): ?string;

    public function searchIdQuery(string $like): Builder;
}

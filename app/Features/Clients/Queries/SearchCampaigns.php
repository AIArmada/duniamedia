<?php

declare(strict_types=1);

namespace App\Features\Clients\Queries;

use App\Features\Clients\Api\ListsCampaigns;
use App\Features\Clients\Models\Campaign;
use App\Features\Identity\Api\ResolvesParties;
use Illuminate\Support\Str;

final readonly class SearchCampaigns implements ListsCampaigns
{
    public function __construct(private ResolvesParties $parties) {}

    /**
     * @return list<array{
     *     id: string, title: string, description: ?string, medium: ?string,
     *     channel: ?string, date: ?string, year: int, client_id: ?string
     * }>
     */
    public function search(string $query, int $limit = 8): array
    {
        if ($limit <= 0) {
            return [];
        }

        $like = '%'.$query.'%';
        $clientIds = $this->parties->searchIds($like);

        return Campaign::query()
            ->published()
            ->where(function ($sub) use ($like, $clientIds): void {
                $sub->whereLike('name', $like)
                    ->orWhereLike('summary', $like)
                    ->orWhereLike('medium', $like)
                    ->orWhereLike('channel_label', $like)
                    ->when($clientIds !== [], fn ($clientQuery) => $clientQuery->orWhereIn('client_party_id', $clientIds));
            })
            ->orderByDesc('starts_on')
            ->orderBy('id')
            ->limit($limit)
            ->get(['id', 'name', 'summary', 'medium', 'channel_label', 'starts_on', 'client_party_id'])
            ->map(fn (Campaign $campaign): array => [
                'id' => $campaign->id,
                'title' => $campaign->name,
                'description' => $campaign->summary,
                'medium' => $campaign->medium,
                'channel' => $campaign->channel_label,
                'date' => $campaign->starts_on?->format('d M Y'),
                'year' => (int) $campaign->starts_on?->format('Y'),
                'client_id' => $campaign->client_party_id,
            ])
            ->all();
    }

    /**
     * @return list<array{
     *     id: string, title: string, description: ?string, medium: ?string,
     *     channel: ?string, date: ?string, year: int, client_id: ?string
     * }>
     */
    public function recent(int $limit = 12): array
    {
        if ($limit <= 0) {
            return [];
        }

        $campaigns = Campaign::query()
            ->published()
            ->orderByDesc('starts_on')
            ->orderBy('id')
            ->limit($limit)
            ->get(['id', 'name', 'summary', 'medium', 'channel_label', 'starts_on', 'client_party_id']);

        $recent = [];

        foreach ($campaigns as $campaign) {
            $date = (string) $campaign->starts_on;

            $recent[] = [
                'id' => $campaign->id,
                'title' => $campaign->name,
                'description' => $campaign->summary,
                'medium' => $campaign->medium,
                'channel' => $campaign->channel_label,
                'date' => $date,
                'year' => (int) mb_substr($date, 0, 4),
                'client_id' => $campaign->client_party_id,
            ];
        }

        return $recent;
    }

    /**
     * @return array<string, string>
     */
    public function options(): array
    {
        return Campaign::query()->orderBy('name')->pluck('name', 'id')->all();
    }

    /** @return array<string, string> */
    public function searchOptions(string $search): array
    {
        return Campaign::query()
            ->whereLike('name', '%'.trim($search).'%')
            ->orderBy('name')
            ->orderBy('id')
            ->limit(50)
            ->pluck('name', 'id')
            ->all();
    }

    public function optionLabel(string $id): ?string
    {
        return Str::isUuid($id) ? Campaign::query()->whereKey($id)->value('name') : null;
    }
}

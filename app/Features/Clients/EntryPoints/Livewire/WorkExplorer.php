<?php

declare(strict_types=1);

namespace App\Features\Clients\EntryPoints\Livewire;

use App\Features\Clients\Api\ListsClientParties;
use App\Features\Clients\Models\Campaign;
use App\Features\Clients\Models\Service;
use App\Features\Clients\Support\ClientWork;
use App\Features\Identity\Api\ResolvesParties;
use Illuminate\Support\Collection;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

class WorkExplorer extends Component
{
    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(except: 'all')]
    public string $sector = 'all';

    #[Url(except: 'all')]
    public string $service = 'all';

    #[Url(except: 'all')]
    public string $medium = 'all';

    #[Url(except: 'all')]
    public string $channel = 'all';

    #[Url(except: 'all')]
    public string $year = 'all';

    #[Url(except: 'all')]
    public string $client = 'all';

    #[Locked]
    public int $limit = 9;

    public function updated(string $property): void
    {
        if (in_array($property, ['search', 'sector', 'service', 'medium', 'channel', 'year', 'client'], true)) {
            $this->limit = 9;
        }
    }

    public function loadMore(): void
    {
        $this->limit += 9;
    }

    public function clearFilters(): void
    {
        $this->reset(['search', 'sector', 'service', 'medium', 'channel', 'year', 'client']);
        $this->limit = 9;
    }

    private function archiveMedia(?array $entry, Collection $media, string $title, ?string $client): array
    {
        if ($entry === null || $entry['title'] !== $title || $entry['client'] !== $client) {
            return [];
        }

        return collect($entry['media'] ?? [])->map(fn (string $key) => $media->get($key))->filter()->values()->all();
    }

    public function render()
    {
        $directory = app(ResolvesParties::class);
        $clientParties = collect(app(ListsClientParties::class)->clientParties());
        $activeClient = $this->client !== 'all' ? $directory->bySlug($this->client) : null;

        $query = Campaign::query()
            ->published()
            ->with('service:id,name')
            ->when(trim($this->search) !== '', function ($query) {
                $search = '%'.trim($this->search).'%';
                $clientIds = app(ResolvesParties::class)->searchIds($search);

                $query->where(function ($sub) use ($search, $clientIds) {
                    $sub->whereLike('name', $search)
                        ->orWhereLike('summary', $search)
                        ->orWhereLike('medium', $search)
                        ->orWhereLike('channel_label', $search)
                        ->when($clientIds !== [], fn ($clientQuery) => $clientQuery->orWhereIn('client_party_id', $clientIds));
                });
            })
            ->when($this->sector !== 'all', function ($query) use ($clientParties) {
                $clientIds = $clientParties
                    ->where('sector', $this->sector)
                    ->pluck('id')
                    ->all();

                $query->whereIn('client_party_id', $clientIds);
            })
            ->when($this->service !== 'all', fn ($query) => $query->whereHas('service', fn ($service) => $service->where('name', $this->service)))
            ->when($this->medium !== 'all', fn ($query) => $query->where('medium', $this->medium))
            ->when($this->channel !== 'all', fn ($query) => $query->where('channel_label', $this->channel))
            ->when($this->year !== 'all', function ($query) {
                if (! preg_match('/^[1-9][0-9]{3}$/D', $this->year)) {
                    return $query->whereIn('id', []);
                }

                return $query
                    ->where('starts_on', '>=', $this->year.'-01-01')
                    ->where('starts_on', '<=', $this->year.'-12-31 23:59:59.999999');
            })
            ->when($this->client !== 'all', fn ($query) => $query->whereIn('client_party_id', $activeClient === null ? [] : [$activeClient->id]))
            ->orderByDesc('starts_on')
            ->orderBy('id');

        $total = $query->count();
        $records = $total === 0 ? (new Campaign)->newCollection() : $query->take($this->limit)->get(['id', 'client_party_id', 'service_id', 'name', 'summary', 'medium', 'channel_label', 'starts_on', 'is_featured', 'campaign_code']);

        $clients = $directory->summariesByIds(...$records->pluck('client_party_id')->filter()->unique()->all());

        $archiveMedia = collect(ClientWork::media())->keyBy('key');
        $archiveCampaigns = collect(ClientWork::data()['campaigns'])->mapWithKeys(fn (array $entry, int $index): array => ['work-'.str_pad((string) ($index + 1), 3, '0', STR_PAD_LEFT) => $entry]);

        $campaigns = $records->map(fn (Campaign $campaign): array => [
            'id' => $campaign->id,
            'client' => $clients[$campaign->client_party_id]->slug ?? null,
            'client_name' => $clients[$campaign->client_party_id]->displayName ?? 'Client',
            'client_short_name' => $clients[$campaign->client_party_id]->displayName ?? 'Client',
            'client_logo' => $clients[$campaign->client_party_id]->logoUrl ?? '',
            'client_sector' => $clients[$campaign->client_party_id]->sector ?? null,
            'title' => $campaign->name,
            'description' => $campaign->summary,
            'medium' => $campaign->medium,
            'service' => $campaign->service?->name,
            'channel' => $campaign->channel_label,
            'date' => $campaign->starts_on?->format('d M Y'),
            'year' => (int) $campaign->starts_on?->format('Y'),
            'featured' => $campaign->is_featured,
            'media' => $this->archiveMedia($archiveCampaigns->get($campaign->campaign_code), $archiveMedia, $campaign->name, $clients[$campaign->client_party_id]->slug ?? null),
        ]);

        return view('livewire.work-explorer', [
            'campaigns' => $campaigns,
            'total' => $total,
            'hasMore' => $total > $campaigns->count(),
            'activeClient' => $activeClient !== null ? ['name' => $activeClient->displayName, 'slug' => $activeClient->slug] : null,
            'years' => Campaign::query()->published()->whereNotNull('starts_on')->selectRaw('SUBSTRING(CAST(starts_on AS TEXT), 1, 4) AS archive_year')->distinct()->orderByDesc('archive_year')->pluck('archive_year')->map(fn ($year) => (int) $year)->values(),
            'services' => Service::query()->orderBy('name')->pluck('name'),
            'mediums' => Campaign::query()->published()->whereNotNull('medium')->distinct()->orderBy('medium')->pluck('medium'),
            'channels' => Campaign::query()->published()->whereNotNull('channel_label')->distinct()->orderBy('channel_label')->pluck('channel_label'),
            'clients' => $clientParties->map(fn ($p): array => ['id' => $p->id, 'slug' => $p->slug, 'display_name' => $p->displayName])->values(),
        ]);
    }
}

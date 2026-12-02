<?php

declare(strict_types=1);

namespace App\Features\Catalog\EntryPoints\Livewire;

use AIArmada\Products\Models\Product;
use App\Features\Catalog\Models\AdFormat;
use App\Features\Catalog\Models\MediaProfile;
use App\Features\Catalog\Queries\PresentMedia;
use App\Features\Identity\Api\ResolvesParties;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

class MediaExplorer extends Component
{
    use WithPagination;

    private const TRADITIONAL_MEDIA = ['TV & Broadcast', 'Radio', 'Outdoor', 'Indoor', 'Print', 'Podcast'];

    private const DIGITAL_MEDIA = ['Digital', 'Creators'];

    #[Url(as: 'q')]
    public string $search = '';

    #[Url]
    public string $platform = 'all';

    #[Url]
    public string $medium = 'all';

    #[Url]
    public string $format = 'all';

    #[Url]
    public string $owner = 'all';

    #[Url]
    public string $channel = 'all';

    #[Url]
    public string $location = 'all';

    #[Url]
    public string $availability = 'all';

    #[Url]
    public string $budget = 'any';

    #[Url]
    public string $sort = 'recommended';

    public function updated($property): void
    {
        if (in_array($property, ['search', 'platform', 'medium', 'format', 'owner', 'channel', 'location', 'availability', 'budget', 'sort'], true)) {
            $this->resetPage();
        }
    }

    public function clearFilters(): void
    {
        $this->reset(['search', 'platform', 'medium', 'format', 'owner', 'channel', 'location', 'availability', 'budget']);
        $this->platform = 'all';
        $this->medium = 'all';
        $this->format = 'all';
        $this->owner = 'all';
        $this->channel = 'all';
        $this->location = 'all';
        $this->availability = 'all';
        $this->budget = 'any';
        $this->resetPage();
    }

    /**
     * @return list<string>
     */
    private function ownerIdsMatching(string $like): array
    {
        return app(ResolvesParties::class)->searchIds($like);
    }

    private function ownerIdForSlug(): ?string
    {
        return app(ResolvesParties::class)->idForSlug($this->owner);
    }

    public function render()
    {
        $profiles = MediaProfile::query()
            ->select('product_id')
            ->when($this->platform === 'traditional', fn ($query) => $query->whereIn('medium', self::TRADITIONAL_MEDIA))
            ->when($this->platform === 'digital', fn ($query) => $query->whereIn('medium', self::DIGITAL_MEDIA))
            ->when($this->medium !== 'all', fn ($query) => $query->where('medium', $this->medium))
            ->when($this->format !== 'all', fn ($query) => $query->whereHas('placement.formats', fn ($format) => $format->where('format_code', $this->format)))
            ->when($this->owner !== 'all', function ($query) {
                $ownerId = $this->ownerIdForSlug();

                return $query->whereIn('media_owner_party_id', $ownerId === null ? [] : [$ownerId]);
            })
            ->when($this->channel !== 'all', fn ($query) => $query->where('channel_label', $this->channel))
            ->when($this->location !== 'all', fn ($query) => $query->where('location_label', $this->location))
            ->when($this->availability !== 'all', fn ($query) => $query->where('availability_status', $this->availability))
            ->when($this->budget !== 'any', fn ($query) => $query->where(fn ($profile) => $profile->whereNull('price_from')->orWhere('price_from', '<=', (int) $this->budget)));

        $query = Product::query()
            ->where('status', 'active')
            ->where('slug', 'not like', 'demo-creator-%')
            ->whereIn('id', $profiles)
            ->with('media')
            ->when($this->search !== '', function ($query) {
                $search = '%'.$this->search.'%';
                $ownerIds = $this->ownerIdsMatching($search);
                $matchingProfiles = MediaProfile::query()
                    ->select('product_id')
                    ->where(fn ($profile) => $profile
                        ->whereLike('channel_label', $search)
                        ->orWhereLike('audience_label', $search)
                        ->orWhereLike('location_label', $search)
                        ->orWhereIn('media_owner_party_id', $ownerIds)
                        ->orWhereHas('placement.formats', fn ($format) => $format->whereLike('name', $search)));

                return $query->where(fn ($sub) => $sub
                    ->whereLike('name', $search)
                    ->orWhereLike('short_description', $search)
                    ->orWhereLike('description', $search)
                    ->orWhereIn('id', $matchingProfiles));
            });

        if ($this->sort === 'az') {
            $query->orderBy('name');
        } elseif ($this->sort === 'new') {
            $query->latest('published_at');
        } else {
            $query->orderByDesc('is_featured')->latest('published_at');
        }

        $query->orderBy('id');

        $activeProfiles = MediaProfile::query()->whereIn('product_id', Product::query()
            ->where('status', 'active')
            ->where('slug', 'not like', 'demo-creator-%')
            ->select('id'));

        $channels = (clone $activeProfiles)
            ->whereNotNull('channel_label')
            ->distinct()
            ->orderBy('channel_label')
            ->pluck('channel_label');

        $locations = (clone $activeProfiles)
            ->whereNotNull('location_label')
            ->distinct()
            ->orderBy('location_label')
            ->pluck('location_label');

        $ownerIds = (clone $activeProfiles)
            ->whereNotNull('media_owner_party_id')
            ->distinct()
            ->pluck('media_owner_party_id')
            ->all();

        $owners = collect(app(ResolvesParties::class)->byIds(...$ownerIds))
            ->map(fn ($party): array => ['id' => $party->id, 'slug' => $party->slug, 'display_name' => $party->displayName])
            ->sortBy('display_name')
            ->values();

        $offerings = $query->paginate(9);
        $offerings->setCollection(collect(app(PresentMedia::class)->presentMany($offerings->items())));

        return view('livewire.media-explorer', [
            'offerings' => $offerings,
            'channels' => $channels,
            'locations' => $locations,
            'owners' => $owners,
            'formats' => AdFormat::query()->orderBy('name')->get(['id', 'format_code', 'name']),
        ])->layout('layouts.app', ['pageTitle' => 'Explore Media Opportunities | Dunia Media', 'metaDescription' => 'Browse media by platform, medium, owner, format and location. Rates are indicative and verified with the media owner before booking.']);
    }
}

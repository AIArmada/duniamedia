<?php

declare(strict_types=1);

namespace App\Features\Creators\EntryPoints\Livewire;

use App\Features\Creators\Models\CreatorProfile;
use App\Features\Identity\Api\ResolvesParties;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

class CreatorExplorer extends Component
{
    use WithPagination;

    #[Url]
    public string $niche = 'all';

    #[Url(as: 'social_platform')]
    public string $socialPlatform = 'all';

    #[Url]
    public string $search = '';

    public function updated(): void
    {
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->reset(['search', 'niche', 'socialPlatform']);
        $this->niche = 'all';
        $this->socialPlatform = 'all';
        $this->resetPage();
    }

    public function render()
    {
        $base = CreatorProfile::query()
            ->publiclyListed();

        $query = (clone $base)
            ->when($this->niche !== 'all', fn ($query) => $query->where('primary_niche', $this->niche))
            ->when($this->socialPlatform !== 'all', fn ($query) => $query->where('social_platform', $this->socialPlatform))
            ->when($this->search !== '', fn ($query) => $query->where(function ($sub) {
                $sub->where('bio', 'like', '%'.$this->search.'%')
                    ->orWhere('slug', 'like', '%'.$this->search.'%')
                    ->orWhere('handle', 'like', '%'.$this->search.'%')
                    ->orWhere('primary_niche', 'like', '%'.$this->search.'%')
                    ->orWhere('social_platform', 'like', '%'.$this->search.'%')
                    ->orWhereIn('creator_party_id', app(ResolvesParties::class)->searchIds('%'.$this->search.'%'));
            }));

        $creators = $query->with('media')->orderByDesc('is_featured')->orderBy('slug')->paginate(9);
        $partyIds = $creators->getCollection()->pluck('creator_party_id')->filter()->unique()->values()->all();
        $creatorNames = app(ResolvesParties::class)->displayNamesByIds(...$partyIds);

        return view('livewire.creator-explorer', [
            'creators' => $creators,
            'creatorNames' => $creatorNames,
            'niches' => (clone $base)->whereNotNull('primary_niche')->distinct()->orderBy('primary_niche')->pluck('primary_niche'),
            'socialPlatforms' => (clone $base)->whereNotNull('social_platform')->distinct()->orderBy('social_platform')->pluck('social_platform'),
        ])->layout('layouts.app', ['pageTitle' => 'Creator Network | Dunia Media', 'metaDescription' => 'A curated network connecting brands with creators and creators with brand collaborations, production support and practical growth.']);
    }
}

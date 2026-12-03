<?php

declare(strict_types=1);

namespace App\Features\Catalog\Persistence;

use App\Features\Catalog\Models\MediaProfile;
use App\Features\Inventory\Api\ListsInventoryWindows;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

final readonly class WriteMediaProfiles
{
    public function __construct(private ListsInventoryWindows $windows) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function create(array $attributes): MediaProfile
    {
        return $this->save(new MediaProfile($attributes));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function update(Model $record, array $attributes): MediaProfile
    {
        $profile = MediaProfile::query()->findOrFail($record->getKey());
        $profile->fill($attributes);

        return $this->save($profile);
    }

    /**
     * @param  array<string, mixed>  $keys
     * @param  array<string, mixed>  $attributes
     */
    public function upsert(array $keys, array $attributes): MediaProfile
    {
        $profile = MediaProfile::query()->firstOrNew($keys);
        $profile->fill($attributes);

        return $this->save($profile);
    }

    public function save(MediaProfile $profile): MediaProfile
    {
        if ($profile->inventory_window_id !== null
            && (! $profile->exists || $profile->isDirty(['inventory_window_id', 'placement_id']))
            && ($profile->placement_id === null || ! $this->windows->belongsToPlacement($profile->inventory_window_id, $profile->placement_id))) {
            throw new InvalidArgumentException('A media profile inventory window must belong to its placement.');
        }

        $profile->save();

        return $profile;
    }

    public function delete(Model $record): void
    {
        $record->delete();
    }
}

<?php

declare(strict_types=1);

namespace App\Features\Identity\Queries;

use App\Features\Identity\Api\AuthorizesActors;
use App\Features\Identity\Models\Party;
use App\Features\Identity\Models\PartyRole;
use App\Features\Identity\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;

final readonly class AuthorizeActors implements AuthorizesActors
{
    private const MANAGER_ROLES = ['seller', 'admin', 'staff'];

    public function assertCanManageSales(string $actorPartyId): void
    {
        if (! Str::isUuid($actorPartyId) || ! Party::query()->whereKey($actorPartyId)->where('status', 'active')->exists()) {
            throw new AuthorizationException('This actor is not permitted to manage sales.');
        }

        $today = now()->toDateString();
        $holdsRole = PartyRole::query()
            ->where('party_id', $actorPartyId)
            ->whereIn('role_code', self::MANAGER_ROLES)
            ->where(fn ($query) => $query->whereNull('valid_from')->orWhere('valid_from', '<=', $today))
            ->where(fn ($query) => $query->whereNull('valid_to')->orWhere('valid_to', '>=', $today))
            ->exists();

        if ($holdsRole) {
            return;
        }

        $holdsPermission = User::query()
            ->where('party_id', $actorPartyId)
            ->cursor()
            ->contains(fn (User $user): bool => $user->can('quotes.manage'));

        if ($holdsPermission) {
            return;
        }

        throw new AuthorizationException('This actor is not permitted to manage sales.');
    }
}

# AIArmada Commerce integration

DuniaMedia requires PHP 8.6 and PostgreSQL 19. Composer installs Commerce packages from the sibling `../commerce/packages/*` path repository. Check out the exact Commerce revision pinned in `.github/workflows/quality.yml`, then run `composer install` using the committed lockfile.

## Direct package dependencies

- `aiarmada/addressing`
- `aiarmada/authz`
- `aiarmada/cart`
- `aiarmada/cashier`
- `aiarmada/checkout`
- `aiarmada/commerce-support`
- `aiarmada/contacting`
- `aiarmada/filament-cashier`
- `aiarmada/filament-inventory`
- `aiarmada/filament-orders`
- `aiarmada/filament-pricing`
- `aiarmada/filament-products`
- `aiarmada/filament-promotions`
- `aiarmada/filament-tax`
- `aiarmada/filament-vouchers`
- `aiarmada/inventory`
- `aiarmada/orders`
- `aiarmada/persons`
- `aiarmada/pricing`
- `aiarmada/products`
- `aiarmada/promotions`
- `aiarmada/signals`
- `aiarmada/tax`
- `aiarmada/vouchers`

The lockfile also resolves transitive package dependencies. Commerce owns its package schemas and domain writers. DuniaMedia owns its media-specific parties, placements, inventory windows, quotes and bookings. Use the installed package contracts directly; do not duplicate Commerce tables or introduce compatibility adapters for superseded contracts.

## Integration boundaries

- Catalogue pricing uses `PriceCalculatorInterface`; scoped capacity uses `ScopedCapacityReservationServiceInterface`.
- Quote acceptance uses the Commerce `CreateOrder` action and creates the media booking and associated capacity reservation.
- Order payments use `RegisterOrderPayment`; cancellation releases reserved capacity and cancels the booking.
- Cart stores campaign plans; Signals provides website analytics; Authz governs administrative access.

Run `composer arch:boundaries`, `composer arch:writes`, `composer analyse`, and `php artisan test` to verify integration. See `docs/ARCHITECTURE.md` for application domain boundaries.

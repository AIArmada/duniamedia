<?php

declare(strict_types=1);

namespace App\Features\Sales\Persistence;

use App\Features\Sales\Models\Booking;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final readonly class WriteBookings
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function create(array $attributes): Booking
    {
        if (($attributes['order_id'] ?? null) !== null) {
            throw new RuntimeException('Order-linked bookings must be created through quote acceptance.');
        }

        return Booking::query()->create($attributes);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function update(Model $record, array $attributes): Booking
    {
        return $record->getConnection()->transaction(function () use ($record, $attributes): Booking {
            $booking = Booking::query()->whereKey($record->getKey())->lockForUpdate()->firstOrFail();

            return $this->updateLockedBooking($booking, $attributes);
        });
    }

    /**
     * @param  array<string, mixed>  $keys
     * @param  array<string, mixed>  $attributes
     */
    public function upsert(array $keys, array $attributes): Booking
    {
        return DB::transaction(function () use ($keys, $attributes): Booking {
            $booking = Booking::query()->where($keys)->lockForUpdate()->first();

            return $booking === null
                ? $this->create(array_merge($keys, $attributes))
                : $this->updateLockedBooking($booking, $attributes);
        });
    }

    public function delete(Model $record): void
    {
        $record->getConnection()->transaction(function () use ($record): void {
            $booking = Booking::query()->whereKey($record->getKey())->lockForUpdate()->firstOrFail();

            if ($booking->order_id !== null || $booking->lines()->exists()) {
                throw new RuntimeException('An order-linked booking or booking with lines cannot be deleted.');
            }

            $booking->delete();
        });
    }

    public function cancelForOrder(string $orderId): void
    {
        $now = now();

        Booking::query()
            ->where('order_id', $orderId)
            ->whereIn('status', ['pending', 'confirmed'])
            ->update(['status' => 'cancelled', 'cancelled_at' => $now, 'updated_at' => $now]);
    }

    /** @param array<string, mixed> $attributes */
    private function updateLockedBooking(Booking $booking, array $attributes): Booking
    {
        $hasOrder = $booking->order_id !== null;
        $wasCancelled = $booking->status === 'cancelled';
        $booking->fill($attributes);

        if ($hasOrder && $wasCancelled && $booking->isDirty('status')) {
            throw new RuntimeException('A cancelled order-linked booking cannot be reopened.');
        }

        if ($booking->isDirty('order_id') || ($hasOrder && $booking->isDirty([
            'quote_id', 'campaign_id', 'buyer_party_id', 'seller_party_id',
            'booking_number', 'currency_code', 'net_amount', 'booked_at',
        ]))) {
            throw new RuntimeException('Order-linked booking details cannot be changed independently of the order.');
        }

        $booking->save();

        return $booking;
    }
}

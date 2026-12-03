<?php

declare(strict_types=1);

namespace App\Features\Sales\Persistence;

use App\Features\Sales\Models\Booking;
use App\Features\Sales\Models\BookingLine;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final readonly class WriteBookingLines
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function create(array $attributes): BookingLine
    {
        return DB::transaction(function () use ($attributes): BookingLine {
            $this->lockEditableBooking((string) $attributes['booking_id']);

            return BookingLine::query()->create($attributes);
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function update(Model $record, array $attributes): BookingLine
    {
        return $record->getConnection()->transaction(function () use ($record, $attributes): BookingLine {
            $bookingId = (string) $record->getAttribute('booking_id');
            $this->lockEditableBooking($bookingId);
            $line = BookingLine::query()->where('booking_id', $bookingId)->whereKey($record->getKey())->lockForUpdate()->firstOrFail();

            $line->fill($attributes);

            if ($line->isDirty('booking_id')) {
                throw new RuntimeException('A booking line cannot be moved to another booking.');
            }

            $line->save();

            return $line;
        });
    }

    /**
     * @param  array<string, mixed>  $keys
     * @param  array<string, mixed>  $attributes
     */
    public function upsert(array $keys, array $attributes): BookingLine
    {
        return DB::transaction(function () use ($keys, $attributes): BookingLine {
            $line = BookingLine::query()->where($keys)->first();

            return $line === null
                ? $this->create(array_merge($keys, $attributes))
                : $this->update($line, $attributes);
        });
    }

    public function delete(Model $record): void
    {
        $record->getConnection()->transaction(function () use ($record): void {
            $bookingId = (string) $record->getAttribute('booking_id');
            $this->lockEditableBooking($bookingId);

            BookingLine::query()->where('booking_id', $bookingId)->whereKey($record->getKey())->firstOrFail()->delete();
        });
    }

    private function lockEditableBooking(string $bookingId): void
    {
        $booking = Booking::query()->whereKey($bookingId)->lockForUpdate()->firstOrFail();

        if ($booking->order_id !== null) {
            throw new RuntimeException('Order-linked booking lines cannot be edited.');
        }
    }
}

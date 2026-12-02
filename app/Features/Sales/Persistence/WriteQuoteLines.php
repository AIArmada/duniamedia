<?php

declare(strict_types=1);

namespace App\Features\Sales\Persistence;

use App\Features\Sales\Models\Quote;
use App\Features\Sales\Models\QuoteLine;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final readonly class WriteQuoteLines
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function create(array $attributes): QuoteLine
    {
        return DB::transaction(function () use ($attributes): QuoteLine {
            $this->lockEditableQuote((string) $attributes['quote_id']);

            return QuoteLine::query()->create($attributes);
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function update(Model $record, array $attributes): QuoteLine
    {
        return $record->getConnection()->transaction(function () use ($record, $attributes): QuoteLine {
            $quoteId = (string) $record->getAttribute('quote_id');
            $this->lockEditableQuote($quoteId);
            $line = QuoteLine::query()->where('quote_id', $quoteId)->whereKey($record->getKey())->lockForUpdate()->firstOrFail();

            if (array_key_exists('quote_id', $attributes) && $attributes['quote_id'] !== $quoteId) {
                throw new RuntimeException('A quote line cannot be moved to another quote.');
            }

            $line->fill($attributes);
            $line->save();

            return $line;
        });
    }

    /**
     * @param  array<string, mixed>  $keys
     * @param  array<string, mixed>  $attributes
     */
    public function upsert(array $keys, array $attributes): QuoteLine
    {
        return DB::transaction(function () use ($keys, $attributes): QuoteLine {
            $line = QuoteLine::query()->where($keys)->first();

            if ($line !== null) {
                return $this->update($line, $attributes);
            }

            return $this->create(array_merge($keys, $attributes));
        });
    }

    public function delete(Model $record): void
    {
        $record->getConnection()->transaction(function () use ($record): void {
            $quoteId = (string) $record->getAttribute('quote_id');
            $this->lockEditableQuote($quoteId);

            QuoteLine::query()->where('quote_id', $quoteId)->whereKey($record->getKey())->firstOrFail()->delete();
        });
    }

    private function lockEditableQuote(string $quoteId): void
    {
        $quote = Quote::query()->whereKey($quoteId)->lockForUpdate()->firstOrFail();

        if ($quote->order_id !== null) {
            throw new RuntimeException('An ordered quote cannot be edited.');
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Features\Sales\Persistence;

use App\Features\Sales\Models\Quote;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final readonly class WriteQuotes
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function create(array $attributes): Quote
    {
        return Quote::query()->create($attributes);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function update(Model $record, array $attributes): Quote
    {
        return $record->getConnection()->transaction(function () use ($record, $attributes): Quote {
            $quote = Quote::query()->whereKey($record->getKey())->lockForUpdate()->firstOrFail();

            return $this->updateLockedQuote($quote, $attributes);
        });
    }

    /**
     * @param  array<string, mixed>  $keys
     * @param  array<string, mixed>  $attributes
     */
    public function upsert(array $keys, array $attributes): Quote
    {
        return DB::transaction(function () use ($keys, $attributes): Quote {
            $quote = Quote::query()->where($keys)->lockForUpdate()->first();

            if ($quote === null) {
                return $this->create(array_merge($keys, $attributes));
            }

            return $this->updateLockedQuote($quote, $attributes);
        });
    }

    public function delete(Model $record): void
    {
        $record->getConnection()->transaction(function () use ($record): void {
            $quote = Quote::query()->whereKey($record->getKey())->lockForUpdate()->firstOrFail();
            $this->assertEditable($quote);

            if ($quote->lines()->exists()) {
                throw new RuntimeException('A quote with lines cannot be deleted.');
            }

            $quote->delete();
        });
    }

    /** @param array<string, mixed> $attributes */
    private function updateLockedQuote(Quote $quote, array $attributes): Quote
    {
        $this->assertEditable($quote);
        $quote->fill($attributes);
        $quote->save();

        return $quote;
    }

    private function assertEditable(Quote $quote): void
    {
        if ($quote->order_id !== null) {
            throw new RuntimeException('An ordered quote cannot be edited.');
        }
    }
}

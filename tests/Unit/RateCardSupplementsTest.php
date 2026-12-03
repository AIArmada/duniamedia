<?php

declare(strict_types=1);

namespace Tests\Unit;

use Database\Seeders\Support\RateCardSupplements;
use PHPUnit\Framework\TestCase;

class RateCardSupplementsTest extends TestCase
{
    public function test_supplements_preserve_existing_sections_and_merge_repeated_new_sections(): void
    {
        $data = [
            'shared_sections' => [
                ['key' => 'shared', 'title' => 'Shared title', 'items' => [['item' => 'Original shared']]],
            ],
            'channels' => [
                ['slug' => 'radio', 'sections' => [
                    ['key' => 'radio-rates', 'title' => 'Radio title', 'items' => [['item' => 'Original radio']]],
                ]],
                ['slug' => 'outdoor'],
            ],
        ];

        $merged = RateCardSupplements::merge($data, [
            ['key' => 'shared', 'items' => [['item' => 'Shared extra']]],
            ['key' => 'radio-rates', 'items' => [['item' => 'Radio extra']]],
            ['key' => 'new', 'title' => 'New title', 'channels' => ['radio'], 'items' => [['item' => 'First new']]],
            ['key' => 'new', 'title' => 'Ignored title', 'items' => [['item' => 'Second new']]],
            ['key' => 'shared', 'items' => [['item' => 'Another shared extra']]],
            ['key' => '', 'items' => [['item' => 'Invalid']]],
        ]);

        $this->assertSame([
            ['key' => 'shared', 'title' => 'Shared title', 'items' => [
                ['item' => 'Original shared'], ['item' => 'Shared extra'], ['item' => 'Another shared extra'],
            ]],
            ['key' => 'new', 'title' => 'New title', 'channels' => ['radio'], 'items' => [
                ['item' => 'First new'], ['item' => 'Second new'],
            ]],
        ], $merged['shared_sections']);
        $this->assertSame([
            ['key' => 'radio-rates', 'title' => 'Radio title', 'items' => [
                ['item' => 'Original radio'], ['item' => 'Radio extra'],
            ]],
        ], $merged['channels'][0]['sections']);
        $this->assertSame($data['channels'][1], $merged['channels'][1]);
        $this->assertSame($data, RateCardSupplements::merge($data, []));
    }
}

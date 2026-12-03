<?php

declare(strict_types=1);

namespace Database\Seeders\Support;

final class RateCardSupplements
{
    /**
     * @param  array<string, mixed>  $data
     * @param  list<array<string, mixed>>  $supplements
     * @return array<string, mixed>
     */
    public static function merge(array $data, array $supplements): array
    {
        $pending = [];

        foreach ($supplements as $supplement) {
            $key = (string) ($supplement['key'] ?? '');

            if ($key === '') {
                continue;
            }

            if (isset($pending[$key])) {
                $pending[$key]['items'] = array_merge($pending[$key]['items'] ?? [], $supplement['items'] ?? []);
            } else {
                $pending[$key] = $supplement;
            }
        }

        if ($pending === []) {
            return $data;
        }

        foreach ($data['shared_sections'] ?? [] as $index => $section) {
            $key = $section['key'];

            if (isset($pending[$key])) {
                $data['shared_sections'][$index]['items'] = array_merge($section['items'] ?? [], $pending[$key]['items'] ?? []);
                unset($pending[$key]);
            }
        }

        foreach ($data['channels'] as $channelIndex => $channel) {
            foreach ($channel['sections'] ?? [] as $index => $section) {
                $key = $section['key'];

                if (isset($pending[$key])) {
                    $data['channels'][$channelIndex]['sections'][$index]['items'] = array_merge($section['items'] ?? [], $pending[$key]['items'] ?? []);
                    unset($pending[$key]);
                }
            }
        }

        foreach ($pending as $supplement) {
            $data['shared_sections'][] = $supplement;
        }

        return $data;
    }
}

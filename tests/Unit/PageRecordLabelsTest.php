<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Shared\Filament\PageRecordLabels;
use Filament\Tables\Contracts\HasTable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Mockery;
use Tests\TestCase;

class PageRecordLabelsTest extends TestCase
{
    public function test_labels_are_batched_once_per_page_and_reloaded_for_new_records(): void
    {
        $first = $this->record('a');
        $duplicate = $this->record('a');
        $second = $this->record('b');
        $missing = $this->record('missing');
        $unassigned = $this->record(null);
        $next = $this->record('c');
        $page = new LengthAwarePaginator([$first, $duplicate, $second, $missing, $unassigned], 6, 5, 1);
        $nextPage = new Collection([$next]);
        $livewire = Mockery::mock(HasTable::class);
        $livewire->shouldReceive('getTableRecords')->times(5)->andReturn($page);
        $livewire->shouldReceive('getTableRecords')->once()->andReturn($nextPage);
        $batches = [];
        $state = PageRecordLabels::using('party_id', function (string ...$ids) use (&$batches): array {
            $batches[] = $ids;

            return array_intersect_key(['a' => 'Alpha', 'b' => 'Beta', 'c' => 'Gamma'], array_flip($ids));
        }, 'Unknown');

        $this->assertSame('Alpha', $state($first, $livewire));
        $this->assertSame('Alpha', $state($duplicate, $livewire));
        $this->assertSame('Beta', $state($second, $livewire));
        $this->assertSame('Unknown', $state($missing, $livewire));
        $this->assertSame('Unknown', $state($unassigned, $livewire));
        $this->assertSame('Gamma', $state($next, $livewire));
        $this->assertSame([['a', 'b', 'missing'], ['c']], $batches);
    }

    private function record(?string $id): Model
    {
        $model = new class extends Model {};

        return $model->forceFill(['party_id' => $id]);
    }
}

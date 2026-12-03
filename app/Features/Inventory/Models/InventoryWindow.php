<?php

declare(strict_types=1);

namespace App\Features\Inventory\Models;

use App\Shared\Models\BaseModel;

class InventoryWindow extends BaseModel
{
    protected $table = 'inventory_windows';

    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'closed_at' => 'datetime',
            'capacity' => 'decimal:3',
        ];
    }
}

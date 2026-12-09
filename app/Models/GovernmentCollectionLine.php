<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\Pivot;

class GovernmentCollectionLine extends Pivot
{
    protected $table = 'government_collection_lines';

    public $incrementing = true;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['amount' => 'decimal:2'];
    }
}

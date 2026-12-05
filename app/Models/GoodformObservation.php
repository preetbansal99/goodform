<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GoodformObservation extends Model
{
    /** @var list<int> */
    public const array WINDOWS = [24, 48, 168];

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'observed_at' => 'immutable_datetime',
            'recorded_at' => 'immutable_datetime',
            'measurements' => 'array',
            'window_hours' => 'integer',
        ];
    }

    public function publication(): BelongsTo
    {
        return $this->belongsTo(AnalyticsPublication::class, 'publication_id');
    }
}

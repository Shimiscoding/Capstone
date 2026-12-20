<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EnforcerAttendance extends Model
{
    public const WHOLE_DAY = 'whole_day';

    protected $attributes = ['session' => self::WHOLE_DAY];

    protected $fillable = [
        'user_id', 'supervisor_id', 'session', 'attendance_date', 'time_in', 'time_out',
        'time_in_latitude', 'time_in_longitude', 'time_out_latitude', 'time_out_longitude',
        'time_out_accuracy', 'time_out_area_check',
    ];

    protected function casts(): array
    {
        return [
            'attendance_date' => 'date', 'time_in' => 'datetime', 'time_out' => 'datetime',
            'time_in_latitude' => 'float', 'time_in_longitude' => 'float',
            'time_out_latitude' => 'float', 'time_out_longitude' => 'float',
            'time_out_accuracy' => 'float', 'time_out_area_check' => 'array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function supervisor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'supervisor_id');
    }

    public function scopeForDutyDate(Builder $query, string $date): Builder
    {
        return $query->whereDate('attendance_date', $date)
            ->orderByRaw('CASE WHEN time_in IS NOT NULL AND time_out IS NULL THEN 0 ELSE 1 END')
            ->latest('time_in')->orderByDesc('id');
    }

    public function dutyLabel(): string
    {
        return $this->session === self::WHOLE_DAY ? 'Whole day' : ucfirst((string) $this->session);
    }
}

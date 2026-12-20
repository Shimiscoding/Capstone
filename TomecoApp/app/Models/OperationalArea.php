<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OperationalArea extends Model
{
    protected $fillable = ['name', 'coverage'];

    protected function casts(): array
    {
        return ['coverage' => 'array'];
    }
}

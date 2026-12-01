<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Leave_types extends Model
{
    //
    use SoftDeletes;
    use HasFactory;

    protected $fillable = [
        'name',
        'default_days',
        'max_days_per_year',
        'min_gap_days',
    ];

    protected $casts = [
        'max_days_per_year' => 'integer',
        'min_gap_days' => 'integer'
    ];
}

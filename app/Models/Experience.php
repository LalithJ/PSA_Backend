<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Experience extends Model
{
    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
        'person_id',
        'company',
        'position',
        'start_date',
        'end_date',
        'description',
        'current'
    ];

    protected $casts = [
        'start_date' => 'date',
        'end_date' => 'date',
        'current' => 'boolean',
    ];

    // Specify the exact table name
    protected $table = 'experience';

    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class, 'person_id');
    }
}

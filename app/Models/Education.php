<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Education extends Model
{
    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
        'person_id',
        'institution',
        'degree',
        'field',
        'start_date',
        'end_date',
        'gpa'
    ];

    protected $casts = [
        'start_date' => 'date',
        'end_date' => 'date',
        'gpa' => 'decimal:2',
    ];

    // Specify the exact table name
    protected $table = 'education';

    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class, 'person_id');
    }
}

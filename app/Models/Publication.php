<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class Publication extends Model
{
    protected $table = 'publications';
    protected $keyType = 'string';
    public $incrementing = false;
    protected $fillable = ['id', 'person_id', 'title', 'subtitle', 'date'];
    protected static function boot()
    {
        parent::boot();
        static::creating(function ($m) { if (empty($m->id)) $m->id = (string) Str::uuid(); });
    }
    public function person(): BelongsTo { return $this->belongsTo(Person::class, 'person_id'); }
}

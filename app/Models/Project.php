<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class Project extends Model
{
    protected $table = 'projects';
    protected $keyType = 'string';
    public $incrementing = false;
    protected $fillable = ['id', 'person_id', 'title', 'start_date', 'description'];
    protected static function boot()
    {
        parent::boot();
        static::creating(function ($m) { if (empty($m->id)) $m->id = (string) Str::uuid(); });
    }
    public function person(): BelongsTo { return $this->belongsTo(Person::class, 'person_id'); }
}

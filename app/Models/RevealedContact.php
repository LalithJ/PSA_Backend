<?php


namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RevealedContact extends Model
{
    protected $fillable = [
        'user_id',
        'person_id',
        'type',
    ];
}
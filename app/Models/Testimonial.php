<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Testimonial extends Model
{
    protected $fillable = ['name', 'body', 'rating', 'is_active', 'position'];

    protected $casts = ['is_active' => 'boolean'];
}

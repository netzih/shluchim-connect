<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A Chabad house that asked to start using Connect, from the form on the landing page.
 */
class SignupRequest extends Model
{
    use HasFactory;

    protected $fillable = ['name', 'chabad_house', 'city', 'phone', 'email', 'message'];
}

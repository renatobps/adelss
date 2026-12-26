<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PresentationCertificate extends Model
{
    protected $fillable = [
        'baby_name',
        'birth_date',
        'presentation_date',
        'fingerprint',
        'png_base64',
    ];

    protected $hidden = ['fingerprint', 'png_base64'];

    protected $casts = [
        'birth_date' => 'date',
        'presentation_date' => 'date',
    ];
}

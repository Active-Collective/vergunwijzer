<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ApplicationCategory extends Model
{
    use HasFactory;

    /** Id uit ApplicationCategorySeeder (eerste rij). */
    public const VERGUNNINGSAANVRAAG = 1;

    protected $fillable = [
        'name',
    ];

    public function applications()
    {
        return $this->hasMany(Application::class);
    }
}

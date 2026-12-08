<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ResultDocument extends Model
{
    use HasFactory;

    /** Brieven bevatten persoonsgegevens: privé-disk, alleen via de download-route met permissiecheck. */
    public const DISK = 'local';

    protected $fillable = [
        'document_path',
        'input',
        'application_id',
        'is_edited',
    ];

    /** @return BelongsTo<Application, $this> */
    public function application(): BelongsTo
    {
        return $this->belongsTo(Application::class);
    }
}

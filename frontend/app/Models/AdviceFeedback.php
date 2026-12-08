<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AdviceFeedback extends Model
{
    protected $table = 'advice_feedbacks';

    protected $fillable = ['application_advice_id', 'user_id', 'body'];

    /** @return BelongsTo<ApplicationAdvice, $this> */
    public function advice(): BelongsTo
    {
        return $this->belongsTo(ApplicationAdvice::class, 'application_advice_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

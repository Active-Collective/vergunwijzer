<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ApplicationAdvice extends Model
{
    use HasFactory;

    protected $table = 'application_advices';

    protected $fillable = [
        'application_id',
        'advice_output',
        'input_text',
        'quickscan_request',
        'quickscan_meta',
        'selected_rules',
        'sizing',
        'activity',
        'existing_eave_height',
        'new_eave_height',
        'existing_building_height',
        'new_building_height',
        'is_main_building',
        'is_addition_main_building',
        'extra_information',
        'dakkapel_maten',
        'feedback',
    ];

    protected $casts = [
        'selected_rules' => 'array',
        'dakkapel_maten' => 'array',
        'quickscan_request' => 'array',
        'quickscan_meta' => 'array',
    ];

    /**
     * De gekozen regels als array. Nieuwe adviezen bewaren een array; oudere zijn dubbel gecodeerd
     * opgeslagen (een json-string binnen de array-cast).
     *
     * @return array<string, mixed>
     */
    public function selectedRulesArray(): array
    {
        /** @var array<string, mixed>|string|null $regels  (een oude, dubbel gecodeerde rij geeft via de cast een string) */
        $regels = $this->selected_rules;
        if (is_string($regels)) {
            $regels = json_decode($regels, true);
        }

        return is_array($regels) ? $regels : [];
    }

    /** Alle feedback bij dit advies, oudste eerst; niets wordt overschreven. */
    /** @return HasMany<AdviceFeedback, $this> */
    public function feedbacks(): HasMany
    {
        return $this->hasMany(AdviceFeedback::class, 'application_advice_id')->oldest();
    }

    /** @return BelongsTo<Application, $this> */
    public function application(): BelongsTo
    {
        return $this->belongsTo(Application::class);
    }
}

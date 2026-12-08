<?php

namespace App\Models;

use App\Events\ApplicationCreated;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Application extends Model
{
    use HasFactory;

    protected $fillable = [
        'case_number',
        'description',
        'dso_number',
        'status',
        'street',
        'house_number',
        'postal_code',
        'city',
        'location_id',
        'document_path',
        'original_document_path',
        'date',
        'applicable_laws',
        'application_category_id',
        'relevant_rules',
        'rule_data_path',
        'is_generating_advice',
        'advice_generation_failed',
        'is_fetching_details',
    ];

    /** @return HasMany<ResultDocument, $this> */
    public function resultDocuments(): HasMany
    {
        return $this->hasMany(ResultDocument::class);
    }

    // get sizing from latest advice
    public function getSizingAttribute()
    {
        return $this->lastAdvice?->sizing;
    }

    // get activity from latest advice
    public function getActivityAttribute()
    {
        return $this->lastAdvice?->activity;
    }

    // get selected rules from latest advice
    public function getSelectedRulesAttribute()
    {
        $rules = $this->lastAdvice?->selected_rules;
        // Oudere adviezen zijn dubbel gecodeerd opgeslagen: een json-string binnen de array-cast.
        if (is_string($rules)) {
            $rules = json_decode($rules, true);
        }

        // Als object, zoals de formulieren het lezen (->bestemmingsvlakken, ->artikelen).
        return $rules === null ? null : json_decode(json_encode($rules));
    }

    // get feedback from latest advice
    public function getFeedbackAttribute()
    {
        return $this->lastAdvice?->feedback;
    }

    // get advice output from latest advice
    public function getAdviceOutputAttribute()
    {
        return $this->lastAdvice?->advice_output;
    }

    // get input text from latest advice
    public function getInputTextAttribute()
    {
        return $this->lastAdvice?->input_text;
    }

    /** Het laatste gegenereerde advies (met uitvoer); feedback hoort daarbij, niet bij een half ingevulde invoer. */
    public function lastGeneratedAdvice(): ?ApplicationAdvice
    {
        return $this->advices()->whereNotNull('advice_output')->latest('id')->first();
    }

    /** @return HasMany<ApplicationAdvice, $this> */
    public function advices(): HasMany
    {
        return $this->hasMany(ApplicationAdvice::class);
    }

    /** @return HasOne<ApplicationAdvice, $this> */
    public function lastAdvice(): HasOne
    {
        return $this->hasOne(ApplicationAdvice::class)->latestOfMany();
    }

    /** Status "ingetrokken (aanvrager)" uit het zaaksysteem: de aanvrager trok de aanvraag zelf in; de DSO geeft hem meestal niet meer terug. */
    public function isWithdrawnByApplicant(): bool
    {
        return strtolower(trim((string) $this->status)) === 'ingetrokken (aanvrager)';
    }

    public function isIndicationRequest(): bool
    {
        return $this->category?->name === 'Indicatieverzoek';
    }

    /** @return BelongsTo<ApplicationCategory, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(ApplicationCategory::class, 'application_category_id');
    }

    public function getFullAddressAttribute(): string
    {
        return e("{$this->street} {$this->house_number}").' <br>
                '.e("{$this->postal_code} {$this->city}");
    }

    // get latest result document
    public function getLatestResultDocumentAttribute()
    {
        // Op id: een bewerkte versie kan in dezelfde seconde ontstaan als de vorige.
        return $this->resultDocuments()->latest('id')->first();
    }

    // Automatisch event dispatchen bij het 'created' event
    protected $dispatchesEvents = [
        'created' => ApplicationCreated::class,
    ];

    protected function casts(): array
    {
        return [
            'rule_data_recovery_attempts' => 'integer',
            'rule_data_retry_at' => 'datetime',
            'rule_data_last_error_at' => 'datetime',
            'artikel_voorstel' => 'array',
        ];
    }
}

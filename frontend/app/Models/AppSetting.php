<?php

namespace App\Models;

use App\Support\InstellingRegels;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Prompts en instellingen die bewust niet in de code staan (tabel app_settings).
 * Zonder gevulde tabel faalt elke aanroep.
 */
class AppSetting extends Model
{
    protected $primaryKey = 'key';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    public static function lookup(string $key): string
    {
        $value = Cache::remember("app_setting.{$key}", 300, fn () => static::query()->whereKey($key)->value('value'));

        if ($value === null) {
            throw new RuntimeException("'{$key}' niet gevonden in app_settings");
        }

        return $value;
    }

    /** @param  array<string, string>  $values  vervangt {naam} in de prompt */
    public static function prompt(string $name, array $values = []): string
    {
        $placeholders = collect($values)->mapWithKeys(fn ($value, $key) => ['{'.$key.'}' => (string) $value])->all();

        return strtr(static::lookup("prompt.{$name}"), $placeholders);
    }

    /**
     * Zet een waarde en schrijft er een versie bij (één transactie).
     *
     * @throws \App\Exceptions\InstellingOngeldig
     */
    public static function put(string $key, string $value, string $bron = 'scherm', ?User $user = null, ?string $notitie = null): void
    {
        InstellingRegels::valideer($key, $value);

        DB::transaction(function () use ($key, $value, $bron, $user, $notitie) {
            static::query()->updateOrCreate(['key' => $key], ['value' => $value]);
            AppSettingVersion::create([
                'key' => $key,
                'value' => $value,
                'bron' => $bron,
                'user_id' => $user?->getKey(),
                'notitie' => $notitie,
            ]);
        });
        Cache::forget("app_setting.{$key}");
    }

    /** Zet een eerdere versie terug als nieuwe versie (bron herstel). */
    public static function restore(string $key, int $versieId, ?User $user = null): void
    {
        $versie = AppSettingVersion::query()->where('key', $key)->findOrFail($versieId);
        static::put($key, $versie->value, 'herstel', $user, "Teruggezet naar versie {$versie->id}");
    }

    /** @return Collection<int, AppSettingVersion> nieuwste eerst */
    public static function versies(string $key, int $limiet = 20): Collection
    {
        return AppSettingVersion::query()->with('user')->where('key', $key)->latest('id')->limit($limiet)->get();
    }

    /** De eerste seed-versie van de sleutel, indien aanwezig. */
    public static function standaard(string $key): ?AppSettingVersion
    {
        return AppSettingVersion::query()->where('key', $key)->where('bron', 'seed')->orderBy('id')->first();
    }

    /** @return list<string> sleutels waarvan de waarde afwijkt van de eerste seed-versie */
    public static function afwijkendeSleutels(): array
    {
        $seed = AppSettingVersion::query()->where('bron', 'seed')->orderBy('id')->get()->unique('key')->pluck('value', 'key');

        return static::query()->pluck('value', 'key')
            ->filter(fn (string $value, string $key) => isset($seed[$key]) && $seed[$key] !== $value)
            ->keys()->all();
    }

    /** Bestaat de sleutel al? */
    public static function bestaat(string $key): bool
    {
        return static::query()->whereKey($key)->exists();
    }
}

<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Tiny key/value store backing the Microweber → Settings Filament page.
 *
 * A single key/value table avoids a settings-package forms DSL
 * for the handful of operator fields. The Filament page owns
 * the form schema.
 *
 * Read path: `Setting::get('default_install_type')` (model-level
 * getter). The MicroweberSettingsServiceProvider boots after the
 * config repo and overrides `config('virtualmin.default_*')` from
 * this table, so existing consumers (e.g. `MicroweberInstallationService`)
 * keep working unchanged — they read `config()` and that read
 * transparently sees DB-backed overrides.
 *
 * @property string $key
 * @property string|null $value
 */
class Setting extends Model
{
    protected $table = 'microweber_settings';

    protected $primaryKey = 'key';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['key', 'value'];

    /** Read a single setting, returning $default if missing or null. */
    public static function get(string $key, ?string $default = null): ?string
    {
        $row = static::query()->whereKey($key)->first();
        if ($row === null || $row->value === null) {
            return $default;
        }

        return (string) $row->value;
    }

    /** Write a single setting (upsert). */
    public static function set(string $key, ?string $value): void
    {
        static::query()->updateOrCreate(
            ['key' => $key],
            ['value' => $value],
        );
    }

    /**
     * Bulk-read every setting as a flat key→value array. Used by the
     * service provider to seed config on boot.
     *
     * @return array<string, string|null>
     */
    public static function all(...$columns): array  // @phpstan-ignore-line
    {
        return static::query()->pluck('value', 'key')->all();
    }
}

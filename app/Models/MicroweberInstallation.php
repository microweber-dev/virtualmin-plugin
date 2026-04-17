<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Eloquent model for the microweber_installations table.
 *
 * The schema (see 2026_04_17_000001_create_microweber_installations_table)
 * intentionally does NOT persist admin_password or db_password — they
 * are generated per-install by the shared-server-scripts installer and
 * kept only long enough to finish provisioning, so no `$hidden` block
 * is needed here.
 *
 * Status values:
 *   active   — provisioned and serving traffic
 *   disabled — virtual server suspended; webhook keeps the record
 *              so we can light it back up on re-enable
 *   error    — installation attempt failed; the row is retained so
 *              the Filament list surface can flag it for a retry
 *
 * @property int         $id
 * @property string      $domain_name
 * @property string      $system_username
 * @property string      $home_directory
 * @property string      $status
 * @property string      $installation_path
 * @property string|null $installation_type
 * @property string|null $app_version
 * @property string|null $template
 * @property string|null $template_screenshot_url
 * @property string|null $db_engine
 * @property string|null $db_host
 * @property string|null $db_port
 * @property string|null $db_name
 * @property string|null $db_user
 * @property string|null $db_prefix
 * @property string|null $admin_email
 * @property string|null $admin_username
 * @property string|null $admin_first_name
 * @property string|null $admin_last_name
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read string $public_path
 * @property-read string $storage_path
 * @property-read string $admin_url
 * @property-read string $frontend_url
 * @property-read bool   $is_symlink_install
 */
class MicroweberInstallation extends Model
{
    public const STATUS_ACTIVE   = 'active';
    public const STATUS_DISABLED = 'disabled';
    public const STATUS_ERROR    = 'error';

    public const TYPE_SYMLINK    = 'symlink';
    public const TYPE_STANDALONE = 'standalone';

    protected $fillable = [
        'domain_name',
        'system_username',
        'home_directory',
        'status',
        'installation_path',
        'installation_type',
        'app_version',
        'template',
        'template_screenshot_url',
        'db_engine',
        'db_host',
        'db_port',
        'db_name',
        'db_user',
        'db_prefix',
        'admin_email',
        'admin_username',
        'admin_first_name',
        'admin_last_name',
    ];

    protected $casts = [
        'status' => 'string',
    ];

    protected $attributes = [
        'status' => self::STATUS_ACTIVE,
    ];

    // ================================================================
    // Scopes
    // ================================================================

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ACTIVE);
    }

    public function scopeDisabled(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_DISABLED);
    }

    public function scopeErrored(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ERROR);
    }

    public function scopeForDomain(Builder $query, string $domain): Builder
    {
        return $query->where('domain_name', $domain);
    }

    public function scopeForUser(Builder $query, string $username): Builder
    {
        return $query->where('system_username', $username);
    }

    // ================================================================
    // Accessors
    // ================================================================

    public function getTemplateAttribute(?string $value): string
    {
        return $value !== null && $value !== '' ? $value : 'Default';
    }

    public function getPublicPathAttribute(): string
    {
        return rtrim($this->installation_path ?? '', '/') . '/public';
    }

    public function getStoragePathAttribute(): string
    {
        return rtrim($this->installation_path ?? '', '/') . '/storage';
    }

    public function getAdminUrlAttribute(): string
    {
        return "https://{$this->domain_name}/admin";
    }

    public function getFrontendUrlAttribute(): string
    {
        return "https://{$this->domain_name}";
    }

    public function getIsSymlinkInstallAttribute(): bool
    {
        return $this->installation_type === self::TYPE_SYMLINK;
    }
}

<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * API key row. Callers authenticate against `/api/*` by sending the
 * matching `X-Api-Key` + `X-Api-Secret` header pair (checked by
 * `App\Http\Middleware\ApiKeyMiddleware`). If `enable_whitelisted_ips`
 * is true, the request's `$request->ip()` must appear in the
 * comma-separated `whitelisted_ips` list.
 */
class ApiKey extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'api_key',
        'api_secret',
        'enable_whitelisted_ips',
        'whitelisted_ips',
        'last_used_at',
    ];

    protected $casts = [
        'enable_whitelisted_ips' => 'bool',
        'last_used_at'           => 'datetime',
    ];

    protected $hidden = [
        'api_secret',
    ];

    public static function generateKey(): string
    {
        return Str::random(40);
    }

    public static function generateSecret(): string
    {
        return Str::random(64);
    }
}

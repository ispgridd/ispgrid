<?php

namespace App\Models;

use App\Enums\NasType;
use App\Support\RadiusText;
use App\Support\RouterOsVersion;
use Database\Factories\NasFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * A router (FreeRADIUS client): MikroTik, accel-ppp or VyOS (nas.type). FreeRADIUS loads these rows at start.
 */
#[Fillable(['nasname', 'shortname', 'type', 'secret', 'description', 'routeros_version', 'require_message_auth'])]
#[Hidden(['secret'])]
class Nas extends Model
{
    /** @use HasFactory<NasFactory> */
    use HasFactory, LogsActivity, SoftDeletes;

    protected $table = 'nas';

    /**
     * The columns FreeRADIUS loads (client_query) take English text only; the description is the app's own.
     */
    protected static function booted(): void
    {
        static::saving(fn (self $router) => RadiusText::check('nas', $router->only(['nasname', 'shortname', 'type', 'secret', 'server'])));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['require_message_auth' => 'boolean', 'last_heard_at' => 'immutable_datetime', 'down_since' => 'immutable_datetime'];
    }

    /**
     * The secret is never logged.
     */
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['shortname', 'nasname', 'type', 'routeros_version', 'require_message_auth', 'description'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges();
    }

    /**
     * Customers bound to this router (Isp-Nas).
     *
     * @return HasMany<Account, $this>
     */
    public function accounts(): HasMany
    {
        return $this->hasMany(Account::class);
    }

    /**
     * The router's brand; a stray stock FreeRADIUS type (such as `other`) counts as MikroTik.
     */
    public function kind(): NasType
    {
        return NasType::tryFrom((string) $this->type) ?? NasType::Mikrotik;
    }

    /**
     * The brands of the live routers, each once.
     *
     * @return list<NasType>
     */
    public static function typesInUse(): array
    {
        return static::query()->distinct()->pluck('type')
            ->map(fn (?string $type): NasType => NasType::tryFrom((string) $type) ?? NasType::Mikrotik)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * The Blast-RADIUS warning when this router's RouterOS is too old to send Message-Authenticator (MikroTik only).
     */
    public function versionWarning(): ?string
    {
        return $this->kind()->asksRouterOsVersion() ? RouterOsVersion::warningFor($this->routeros_version) : null;
    }

    /**
     * Every router's name by its IP, deleted routers included: sessions and login attempts still name them.
     *
     * @return array<string, string>
     */
    public static function names(): array
    {
        return static::withTrashed()->orderBy('shortname')->get(['nasname', 'shortname'])
            ->mapWithKeys(fn (Nas $router): array => [$router->nasname => $router->shortname ?? $router->nasname])
            ->all();
    }
}

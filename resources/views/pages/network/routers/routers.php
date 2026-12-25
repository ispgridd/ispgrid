<?php

use App\Actions\Radius\ReplaceRadiusValue;
use App\Enums\NasType;
use App\Livewire\Concerns\AuthorizesEveryRequest;
use App\Livewire\Concerns\BuildsRouterSetup;
use App\Livewire\Concerns\RestartsFreeRadius;
use App\Livewire\Concerns\ShowsToasts;
use App\Models\AppSetting;
use App\Models\Nas;
use App\Models\Pool;
use App\Models\RadiusSetting;
use App\Support\IpAddress;
use App\Support\NasRules;
use App\Support\RouterOsVersion;
use App\Support\Setup\FirstRunSetup;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('NAS')] class extends Component
{
    use AuthorizesEveryRequest, BuildsRouterSetup, RestartsFreeRadius, ShowsToasts;

    public ?int $editingId = null;

    public string $shortname = '';

    public string $nasname = '';

    public string $secret = '';

    public string $type = 'mikrotik';

    public string $routeros_version = '';

    public bool $require_message_auth = true;

    public string $description = '';

    /** The accel-ppp or VyOS router the Setup dialog prints config for. Nothing typed in that dialog is saved. */
    public ?int $setupId = null;

    /** @var array{id: ?int, router: ?Nas}|null */
    private ?array $setupLookup = null;

    public function mount(): void
    {
        $this->authorizeAccess();
    }

    /**
     * Who may use this page: checked when it opens and on every later request (AuthorizesEveryRequest).
     */
    protected function authorizeAccess(): void
    {
        $this->authorize('viewAny', Nas::class);
    }

    /**
     * Live routers first, then deleted ones, with bound customers and the last request heard.
     *
     * @return Collection<int, Nas>
     */
    #[Computed]
    public function routers(): Collection
    {
        return Nas::withTrashed()
            ->select('nas.*')
            ->withCount('accounts')
            ->addSelect([
                // Answered requests only: isp logs requests it drops (Blast-RADIUS checks) with reply '0'.
                'last_auth_at' => DB::table('radpostauth')->selectRaw('max(authdate)')
                    ->whereColumn('radpostauth.nasipaddress', 'nas.nasname')
                    ->where('reply', '!=', '0'),
                'last_reply' => DB::table('radpostauth')->select('reply')
                    ->whereColumn('radpostauth.nasipaddress', 'nas.nasname')
                    ->orderByDesc('authdate')->orderByDesc('id')
                    ->limit(1),
                // Open sessions only, so a router's whole accounting history is never read.
                'last_acct_at' => DB::table('radacct')->selectRaw('max(coalesce(acctupdatetime, acctstarttime))')
                    ->whereColumn('radacct.nasipaddress', 'nas.nasname')
                    ->whereNull('acctstoptime'),
            ])
            ->orderByRaw('deleted_at is not null')
            ->orderBy('shortname')
            ->get();
    }

    /**
     * @return list<array{model: Nas, id: int, name: string, address: string, type: string, warning: ?string, customers: int, heard: ?string, silent: bool, dropping: bool, dropping_notice: string, down: ?string, trashed: bool, setup: bool}>
     */
    #[Computed]
    public function rows(): array
    {
        return $this->routers->map(function (Nas $router): array {
            $heard = collect([$router->last_auth_at, $router->last_acct_at])
                ->filter()
                ->map(fn (string $at): CarbonImmutable => CarbonImmutable::parse($at))
                ->max();

            return [
                'model' => $router,
                'id' => $router->id,
                'name' => $router->shortname ?? $router->nasname,
                'address' => $router->nasname,
                'type' => trim($router->kind()->label().' '.($router->kind()->asksRouterOsVersion() ? $router->routeros_version : '')),
                'warning' => $router->versionWarning(),
                'customers' => $router->accounts_count,
                'heard' => $heard?->diffForHumans(),
                'silent' => ! $router->trashed()
                    && ($heard === null || ($router->updated_at !== null && $heard->lt($router->updated_at))),
                'dropping' => ! $router->trashed() && $router->last_reply === '0',
                'dropping_notice' => $router->kind()->droppingNotice(),
                'down' => $router->trashed() || $router->down_since === null ? null
                    : __('Down since :time', ['time' => $router->down_since->format(AppSetting::valueOf('date_format', 'd/m/Y').' H:i')]),
                'trashed' => $router->trashed(),
                'setup' => ! $router->trashed() && $router->kind()->printsPppoeConfig(),
            ];
        })->all();
    }

    /**
     * @return array<string, string>
     */
    #[Computed]
    public function types(): array
    {
        return NasType::options();
    }

    /**
     * A NAS that leaves MikroTik had Message-Authenticator decided by its RouterOS version, which no longer applies:
     * the switch comes up on. Reads the old type from the property, since the computed would keep it for this render.
     */
    public function updatingType(string $value): void
    {
        $from = NasType::tryFrom($this->type) ?? NasType::Mikrotik;

        if ($from->asksRouterOsVersion() && NasType::tryFrom($value)?->asksRouterOsVersion() === false) {
            $this->require_message_auth = true;
        }
    }

    /**
     * The type picked in the form; an unknown value shows the MikroTik fields and fails validation on save.
     */
    #[Computed]
    public function formType(): NasType
    {
        return NasType::tryFrom($this->type) ?? NasType::Mikrotik;
    }

    /**
     * The Blast-RADIUS warning for the version being typed in the form.
     */
    #[Computed]
    public function versionWarning(): ?string
    {
        return RouterOsVersion::warningFor($this->routeros_version);
    }

    public function create(): void
    {
        $this->authorize('create', Nas::class);

        $this->resetForm();
        $this->dispatch('modal-open', name: 'router-form');
    }

    public function edit(int $routerId): void
    {
        $router = Nas::query()->findOrFail($routerId);
        $this->authorize('update', $router);

        $this->resetForm();
        $this->editingId = $router->id;
        $this->shortname = (string) $router->shortname;
        $this->nasname = $router->nasname;
        $this->secret = $router->secret;
        $this->type = $router->kind()->value;
        $this->routeros_version = (string) $router->routeros_version;
        $this->require_message_auth = (bool) $router->require_message_auth;
        $this->description = (string) $router->description;
        $this->dispatch('modal-open', name: 'router-form');
    }

    /**
     * Opens the Setup dialog of an accel-ppp or VyOS router with the pool names ISPGrid already knows: the default
     * PPPoE pool and the disabled pool from the FreeRADIUS settings.
     */
    public function openSetup(int $routerId): void
    {
        $router = Nas::query()->find($routerId);
        abort_if($router === null || ! $router->kind()->printsPppoeConfig(), 404);
        $this->authorize('update', $router);

        $this->reset('pool_range', 'disabled_range', 'gateway', 'pppoe_interface', 'internet_interface');
        $this->resetErrorBag();
        $this->pool_name = Pool::query()->find(AppSetting::valueOf('default_pool_ppp'))?->name ?? 'pppoe_pool';
        $this->disabled_pool_name = (string) RadiusSetting::query()->find(1)?->disabled_users_pool;
        $this->setupId = $router->id;
        $this->dispatch('modal-open', name: 'router-setup');
    }

    #[Computed]
    public function setupName(): ?string
    {
        return $this->setupRouter()?->shortname;
    }

    #[Computed]
    public function usesTunnel(): bool
    {
        return in_array(FirstRunSetup::routers(), ['wireguard', 'l2tp'], true);
    }

    public function generateSecret(): void
    {
        $this->secret = Str::password(24, symbols: false);
    }

    /**
     * Saves the router; a new IP is written into the Isp-Nas rows of its bound customers in the same
     * transaction. FreeRADIUS restarts after the commit only when it has to reload the router list.
     */
    public function save(ReplaceRadiusValue $replace): void
    {
        $router = $this->editingId === null ? null : Nas::query()->findOrFail($this->editingId);
        $this->authorize($router === null ? 'create' : 'update', $router ?? Nas::class);

        $this->nasname = IpAddress::normalize($this->nasname) ?? trim($this->nasname);
        $validated = $this->validate(NasRules::rules($router?->id), NasRules::messages());

        $attributes = [
            'shortname' => $validated['shortname'],
            'nasname' => $validated['nasname'],
            'secret' => $validated['secret'],
            'description' => $validated['description'] ?: null,
            ...NasRules::typeAttributes($validated),
        ];

        // Loaded again in each attempt: after a deadlock retry, the model updated by the rolled-back attempt would
        // look unchanged and skip the new IP.
        $router = DB::transaction(function () use ($router, $attributes, $replace): Nas {
            if ($router === null) {
                return Nas::query()->create($attributes);
            }

            $router = Nas::query()->lockForUpdate()->findOrFail($router->id);
            $oldAddress = $router->nasname;
            $router->update($attributes);

            if ($router->wasChanged('nasname')) {
                $replace->handle('radcheck', $router->accounts()->pluck('username'), 'Isp-Nas', $oldAddress, $router->nasname);
            }

            return $router;
        }, attempts: 3);

        $this->dispatch('modal-close', name: 'router-form');
        $this->resetForm();

        if ($router->wasRecentlyCreated || $router->wasChanged(['nasname', 'secret'])) {
            $this->restartFreeRadiusAfter(__('NAS saved.'));

            return;
        }

        $this->toast(__('NAS saved.'));
    }

    /**
     * Soft delete, refused while a session is online through the router or customers are bound to it.
     */
    public function delete(int $routerId): void
    {
        $router = Nas::query()->withCount('accounts')->findOrFail($routerId);
        $this->authorize('delete', $router);

        $online = DB::table('radacct')->where('nasipaddress', $router->nasname)->whereNull('acctstoptime')->count();

        if ($online > 0) {
            $this->toast(trans_choice(
                ':count session is online through this NAS. Delete it when no one is online.|:count sessions are online through this NAS. Delete it when no one is online.',
                $online,
            ), 'danger');

            return;
        }

        if ($router->accounts_count > 0) {
            $this->toast(trans_choice(
                ':count customer is bound to this NAS. Change their NAS first.|:count customers are bound to this NAS. Change their NAS first.',
                $router->accounts_count,
            ), 'danger');

            return;
        }

        $router->delete();

        $this->restartFreeRadiusAfter(__('NAS deleted.'));
    }

    public function restore(int $routerId): void
    {
        $router = Nas::onlyTrashed()->findOrFail($routerId);
        $this->authorize('restore', $router);

        $router->restore();

        $this->restartFreeRadiusAfter(__('NAS restored.'));
    }

    private function resetForm(): void
    {
        $this->reset('editingId', 'shortname', 'nasname', 'secret', 'type', 'routeros_version', 'require_message_auth', 'description');
        $this->resetErrorBag();
    }

    /**
     * The live router the Setup dialog is for, only while this user may edit it: the config holds its secret, and the
     * dialog renders again on every keystroke. Looked up once per request (every config computed asks for it);
     * private, so it is never sent to the browser and starts empty on the next request.
     */
    protected function setupRouter(): ?Nas
    {
        if ($this->setupLookup === null || $this->setupLookup['id'] !== $this->setupId) {
            $router = $this->setupId === null ? null : Nas::query()->find($this->setupId);
            $this->setupLookup = ['id' => $this->setupId, 'router' => $router !== null && Gate::allows('update', $router) ? $router : null];
        }

        return $this->setupLookup['router'];
    }
};

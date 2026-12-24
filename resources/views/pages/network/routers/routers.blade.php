<section class="grid grid-cols-1 gap-6">
    <div class="flex flex-wrap items-start justify-between gap-4">
        <div>
            <x-ui.heading level="1" size="xl">{{ __('NAS') }}</x-ui.heading>
            <x-ui.text muted class="mt-1">{{ __('The routers (NAS) that send RADIUS requests. FreeRADIUS reads this list when it starts, so adding or deleting a NAS, or changing its IP address or secret, restarts FreeRADIUS.') }}</x-ui.text>
        </div>

        @can('create', \App\Models\Nas::class)
            <x-ui.button icon="plus" wire:click="create">{{ __('Add NAS') }}</x-ui.button>
        @endcan
    </div>

    <x-ui.table>
        <x-slot:head>
            <x-ui.th>{{ __('Name') }}</x-ui.th>
            <x-ui.th>{{ __('IP address') }}</x-ui.th>
            <x-ui.th>{{ __('Type') }}</x-ui.th>
            <x-ui.th>{{ __('Customers') }}</x-ui.th>
            <x-ui.th>{{ __('Last request') }}</x-ui.th>
            <x-ui.th><span class="sr-only">{{ __('Actions') }}</span></x-ui.th>
        </x-slot:head>

        @forelse ($this->rows as $row)
            <tr wire:key="router-{{ $row['id'] }}">
                <x-ui.td class="font-medium">
                    {{ $row['name'] }}
                    @if ($row['trashed'])
                        <x-ui.badge class="ms-2">{{ __('Deleted') }}</x-ui.badge>
                    @endif
                </x-ui.td>
                <x-ui.td class="tabular-nums">{{ $row['address'] }}</x-ui.td>
                <x-ui.td>
                    {{ $row['type'] }}
                    @if ($row['warning'])
                        <x-ui.badge color="red" class="ms-2">{{ __('Blast-RADIUS') }}</x-ui.badge>
                        <x-ui.text muted class="mt-1 max-w-sm text-xs">{{ $row['warning'] }}</x-ui.text>
                    @endif
                </x-ui.td>
                <x-ui.td>{{ trans_choice(':count customer|:count customers', $row['customers']) }}</x-ui.td>
                <x-ui.td>
                    @if ($row['silent'])
                        <x-ui.badge color="amber">{{ __('No request received since the last save') }}</x-ui.badge>
                    @else
                        {{ $row['heard'] }}
                    @endif
                    @if ($row['down'])
                        <x-ui.badge color="red" class="mt-1">{{ $row['down'] }}</x-ui.badge>
                    @endif
                    @if ($row['dropping'])
                        <x-ui.badge color="red" class="mt-1">{{ $row['dropping_notice'] }}</x-ui.badge>
                    @endif
                </x-ui.td>
                <x-ui.td class="text-end whitespace-nowrap">
                    @if ($row['trashed'])
                        @can('restore', $row['model'])
                            <x-ui.button size="sm" variant="secondary" icon="arrow-uturn-left" wire:click="restore({{ $row['id'] }})">{{ __('Restore') }}</x-ui.button>
                        @endcan
                    @else
                        @can('update', $row['model'])
                            @if ($row['setup'])
                                <x-ui.button size="sm" variant="ghost" wire:click="openSetup({{ $row['id'] }})">{{ __('Setup') }}</x-ui.button>
                            @endif
                            <x-ui.button size="sm" variant="ghost" wire:click="edit({{ $row['id'] }})">{{ __('Edit') }}</x-ui.button>
                        @endcan
                        @can('delete', $row['model'])
                            <x-ui.button
                                size="sm"
                                variant="ghost"
                                icon="trash"
                                class="text-red-600 dark:text-red-400"
                                wire:click="delete({{ $row['id'] }})"
                                wire:confirm="{{ __('Delete :name? FreeRADIUS restarts and stops answering this NAS.', ['name' => $row['name']]) }}"
                            >{{ __('Delete') }}</x-ui.button>
                        @endcan
                    @endif
                </x-ui.td>
            </tr>
        @empty
            <tr>
                <x-ui.td colspan="6" class="text-center text-zinc-600 dark:text-zinc-400">{{ __('No NAS yet. Add the first one to let it send RADIUS requests.') }}</x-ui.td>
            </tr>
        @endforelse
    </x-ui.table>

    <x-ui.modal name="router-form" width="lg">
        <form wire:submit="save" class="grid grid-cols-1 gap-5">
            <x-ui.heading size="lg">{{ $editingId ? __('Edit NAS') : __('Add NAS') }}</x-ui.heading>

            <x-ui.select
                wire:model.live="type"
                :label="__('Type')"
                :options="$this->types"
                :description="$this->formType->asksRouterOsVersion() ? null : __('PPPoE only. Hotspot and IPoE need a MikroTik NAS. Tested with :type :version.', ['type' => $this->formType->label(), 'version' => $this->formType->testedVersion()])"
                required
            />

            <div class="grid grid-cols-1 gap-5 sm:grid-cols-2">
                <x-ui.input wire:model="shortname" english :label="__('Name')" maxlength="32" required autocomplete="off" />
                <x-ui.input wire:model="nasname" english :label="__('IP address')" :description="__('The address the NAS sends RADIUS from.')" required autocomplete="off" />
            </div>

            <div class="grid grid-cols-1 gap-2">
                <x-ui.input wire:model="secret" english type="password" viewable :label="__('Secret')" :description="__('The same secret as on the NAS for this RADIUS server, 8 to 60 characters.')" maxlength="60" required autocomplete="off" />
                <div>
                    <x-ui.button size="sm" variant="secondary" icon="key" wire:click="generateSecret">{{ __('Generate a secret') }}</x-ui.button>
                </div>
            </div>

            @if ($this->formType->asksRouterOsVersion())
                <x-ui.input wire:model.live.blur="routeros_version" :label="__('RouterOS version')" :description="__('As shown in System > Resources on the NAS, e.g. 7.23.7.')" required autocomplete="off" />

                @if ($this->versionWarning)
                    <x-ui.alert variant="warning">{{ $this->versionWarning }}</x-ui.alert>
                @endif
            @else
                <x-ui.switch
                    wire:model.live="require_message_auth"
                    :label="__('Require Message-Authenticator')"
                    :description="__('FreeRADIUS drops requests from this NAS that lack it. The NAS sends it with: :setting', ['setting' => $this->formType->messageAuthSetting()])"
                />

                @unless ($require_message_auth)
                    <x-ui.alert variant="warning">{{ __('Without Message-Authenticator this NAS is open to the Blast-RADIUS security issue (CVE-2024-3596). Turn it off only while the NAS cannot send it.') }}</x-ui.alert>
                @endunless
            @endif

            <x-ui.textarea wire:model="description" :label="__('Description')" rows="2" maxlength="200" />

            <x-ui.text muted>{{ __('Saving restarts FreeRADIUS when the NAS is new or its IP address or secret changes. Logins in those 1 to 2 seconds fail and each NAS retries.') }}</x-ui.text>

            <div class="flex justify-end gap-2">
                <x-ui.button variant="secondary" x-on:click="open = false">{{ __('Cancel') }}</x-ui.button>
                <x-ui.button type="submit">{{ __('Save NAS') }}</x-ui.button>
            </div>
        </form>
    </x-ui.modal>

    <x-ui.modal name="router-setup" width="wide">
        <x-slot:header>
            <x-ui.heading size="lg">{{ __('Set up :name', ['name' => $this->setupName]) }}</x-ui.heading>
            <x-ui.text muted class="mt-1">{{ __('The config this NAS needs for PPPoE customers. Nothing typed here is saved, and ISPGrid does not connect to the NAS.') }}</x-ui.text>
        </x-slot:header>

        <div class="grid grid-cols-1 gap-5">
            @if ($this->usesTunnel)
                <x-ui.alert variant="info">{{ __('The tunnel to this server is set up on the NAS by hand, with the keys, addresses and endpoint the peer script prints.') }}</x-ui.alert>
            @endif

            @if ($this->vyosRadiusCommands !== [])
                <x-ui.text>{{ __('Paste these commands on the NAS, so PPPoE logins go to RADIUS:') }}</x-ui.text>
                <pre class="rounded-lg bg-zinc-100 p-3 text-sm break-all whitespace-pre-wrap dark:bg-zinc-800" data-command>{{ implode("\n", $this->vyosRadiusCommands) }}</pre>
            @endif

            <div class="grid grid-cols-1 gap-5 sm:grid-cols-2">
                <x-ui.input wire:model.live.debounce.400ms="pool_name" english maxlength="64" :label="__('Customers\' pool name')" required />
                <x-ui.input wire:model.live.debounce.400ms="pool_range" :label="__('Customers\' IP addresses')" placeholder="10.10.0.0/22" :description="__('A subnet like 10.10.0.0/22 or a range like 10.10.0.2-10.10.3.254.')" />
                <x-ui.input wire:model.live.debounce.400ms="disabled_range" :label="__('Disabled pool IP addresses')" placeholder="172.16.250.0/24"
                    :description="$disabled_pool_name !== '' ? __('The pool :name, from the FreeRADIUS settings.', ['name' => $disabled_pool_name]) : __('Set the disabled pool in the FreeRADIUS settings first.')" />
                <x-ui.input wire:model.live.debounce.400ms="gateway" :label="__('NAS address for PPPoE')" :placeholder="$this->localAddress ?? '10.255.255.1'"
                    :description="$this->localAddress ? __('Leave empty to use :address, which the pool leaves out for the NAS.', ['address' => $this->localAddress]) : __('One address the pool does not hand out. Never your upstream provider\'s gateway.')" />
                <x-ui.input wire:model.live.debounce.400ms="pppoe_interface" english maxlength="64" :label="__('Customers\' port')" placeholder="eth1" :description="__('The port, VLAN or bridge your customers are on, as the NAS names it.')" />
                <x-ui.input wire:model.live.debounce.400ms="internet_interface" english maxlength="64" :label="__('Internet port')" placeholder="eth0" :description="__('The port the NAS reaches the internet through. Both ports must exist already: the config does not create them.')" />
            </div>

            @include('partials.router-config')
        </div>

        <x-slot:footer>
            <div class="flex justify-end">
                <x-ui.button variant="secondary" x-on:click="open = false">{{ __('Close') }}</x-ui.button>
            </div>
        </x-slot:footer>
    </x-ui.modal>
</section>

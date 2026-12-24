{{-- The accel-ppp or VyOS config built by the BuildsRouterSetup trait: the setup page's Pools step and the NAS page's Setup dialog. --}}
@if ($this->accelConfig !== null)
    <x-ui.text>{{ __('Save this as /etc/accel-ppp.conf on the NAS:') }}</x-ui.text>
    <pre class="rounded-lg bg-zinc-100 p-3 text-sm break-all whitespace-pre-wrap dark:bg-zinc-800" data-command>{{ $this->accelConfig }}</pre>
    <x-ui.text>{{ __('Save this as /etc/nftables.d/ispgrid.nft:') }}</x-ui.text>
    <pre class="rounded-lg bg-zinc-100 p-3 text-sm break-all whitespace-pre-wrap dark:bg-zinc-800" data-command>{{ $this->accelNftables }}</pre>
    <x-ui.text>{{ __('Then run as root on the NAS:') }}</x-ui.text>
    <pre class="rounded-lg bg-zinc-100 p-3 text-sm break-all whitespace-pre-wrap dark:bg-zinc-800" data-command>{{ implode("\n", $this->accelHostCommands) }}</pre>
    <x-ui.alert variant="warning">{{ __('Then connect one test customer and check that these addresses can reach the internet.') }}</x-ui.alert>
@elseif ($this->vyosPppoeCommands !== [])
    <x-ui.text>{{ __('Paste these commands on the NAS:') }}</x-ui.text>
    <pre class="rounded-lg bg-zinc-100 p-3 text-sm break-all whitespace-pre-wrap dark:bg-zinc-800" data-command>{{ implode("\n", $this->vyosPppoeCommands) }}</pre>
    <x-ui.alert variant="warning">{{ __('Then connect one test customer and check that these addresses can reach the internet.') }}</x-ui.alert>
@else
    <x-ui.text muted>{{ $this->setupHint }}</x-ui.text>
@endif

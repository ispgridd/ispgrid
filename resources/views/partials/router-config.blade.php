{{-- The accel-ppp or VyOS config built by the BuildsRouterSetup trait: the setup page's Pools step and the NAS page's Setup dialog. --}}
@if ($this->accelConfig !== null)
    <x-ui.text>{{ __('Save this as /etc/accel-ppp.conf on the NAS:') }}</x-ui.text>
    <pre class="rounded-lg bg-zinc-100 p-3 text-sm break-all whitespace-pre-wrap dark:bg-zinc-800" data-command>{{ $this->accelConfig }}</pre>
    <x-ui.text>{{ __('Save this as /etc/ispgrid.nft:') }}</x-ui.text>
    <pre class="rounded-lg bg-zinc-100 p-3 text-sm break-all whitespace-pre-wrap dark:bg-zinc-800" data-command>{{ $this->accelNftables }}</pre>
    <x-ui.text>{{ __('Then run as root on the NAS:') }}</x-ui.text>
    <pre class="rounded-lg bg-zinc-100 p-3 text-sm break-all whitespace-pre-wrap dark:bg-zinc-800" data-command>{{ implode("\n", $this->accelHostCommands) }}</pre>
    <x-ui.alert variant="warning">{{ __('The last command restarts accel-ppp, which drops the customers online on this NAS. Their routers dial again.') }}</x-ui.alert>
    <x-ui.alert variant="warning">{{ __('Then connect one test customer and check that these addresses can reach the internet.') }}</x-ui.alert>
@elseif ($this->vyosPppoeCommands !== [])
    <x-ui.text>{{ __('Paste these commands on the NAS:') }}</x-ui.text>
    <pre class="rounded-lg bg-zinc-100 p-3 text-sm break-all whitespace-pre-wrap dark:bg-zinc-800" data-command>{{ implode("\n", $this->vyosPppoeCommands) }}</pre>
    <x-ui.alert variant="warning">{{ __('A commit that changes the PPPoE server restarts it, which drops the customers online on this NAS. Their routers dial again.') }}</x-ui.alert>
    <x-ui.text>{{ __('These commands use NAT source rules 100 to 102 and destination rule 100. If the NAS already has other rules with those numbers (not ISPGrid\'s own from an earlier paste), change the numbers before pasting.') }}</x-ui.text>
    <x-ui.text muted>{{ __('On a new NAS the delete lines print "Nothing to delete". That is expected.') }}</x-ui.text>
    <x-ui.alert variant="warning">{{ __('Then connect one test customer and check that these addresses can reach the internet.') }}</x-ui.alert>
@else
    <x-ui.text muted>{{ $this->setupHint }}</x-ui.text>
@endif

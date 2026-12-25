<?php

use App\Models\Nas;
use App\Support\Ipv4Block;
use App\Support\Setup\RouterSetup;
use App\Support\Setup\VyosCommands;

function vyosSetup(string $internetInterface = 'eth0', array $router = []): RouterSetup
{
    return new RouterSetup(
        router: Nas::factory()->vyos()->make($router + ['shortname' => 'vyos-1', 'nasname' => '10.0.0.3', 'secret' => 'Secret12345']),
        radiusIp: '10.0.0.10',
        poolName: 'pppoe_pool', pool: Ipv4Block::parse('10.10.0.0/22'),
        disabledPoolName: 'disabled_pool', disabled: Ipv4Block::parse('172.16.250.0/24'),
        gateway: '10.10.0.1', pppoeInterface: 'eth1.103', internetInterface: $internetInterface,
    );
}

it('points VyOS at RADIUS with the shaper, DAE and Message-Authenticator', function () {
    $lines = VyosCommands::radius(vyosSetup()->router, '10.0.0.10');

    expect($lines[0])->toBe('configure')
        ->and(array_slice($lines, -3))->toBe(['commit', 'save', 'exit'])
        ->and($lines)->toContain(
            "set service pppoe-server authentication mode 'radius'",
            "set service pppoe-server authentication radius server 10.0.0.10 key 'Secret12345'",
            "set service pppoe-server authentication radius nas-ip-address '10.0.0.3'",
            "set service pppoe-server authentication radius source-address '10.0.0.3'",
            "set service pppoe-server authentication radius accounting-interim-interval '300'",
            "set service pppoe-server authentication radius rate-limit vendor 'Mikrotik'",
            "set service pppoe-server authentication radius rate-limit attribute 'Mikrotik-Rate-Limit'",
            "set service pppoe-server authentication radius dynamic-author port '3799'",
            'set service pppoe-server authentication radius message-authenticator include-access-request',
        );
});

it('leaves the Message-Authenticator lines out when not required', function () {
    $router = Nas::factory()->vyos()->make(['require_message_auth' => false]);

    expect(implode("\n", VyosCommands::radius($router, '10.0.0.10')))->not->toContain('message-authenticator');
});

it('sets up PPPoE with both pools, DNS, one session rule and NAT', function () {
    $lines = VyosCommands::pppoe(vyosSetup());

    expect($lines)->toContain(
        "set service pppoe-server interface 'eth1.103'",
        "set service pppoe-server client-ip-pool 'pppoe_pool' range '10.10.0.2-10.10.0.255'",
        "set service pppoe-server client-ip-pool 'pppoe_pool' range '10.10.3.0-10.10.3.254'",
        "set service pppoe-server client-ip-pool 'disabled_pool' range '172.16.250.2-172.16.250.254'",
        "set service pppoe-server default-pool 'pppoe_pool'",
        "set service pppoe-server name-server '8.8.8.8'",
        "set service pppoe-server session-control 'disable'",
        "set nat source rule 100 outbound-interface name 'eth0'",
        "set nat destination rule 100 translation port '8088'",
        "set interfaces ethernet eth0 ip adjust-mss '1452'",
        "set nat source rule 102 destination address '10.0.0.10'",
        "set nat source rule 102 translation address 'masquerade'",
    );
});

it('quotes values so a quote in a name cannot end them', function () {
    expect(VyosCommands::quote("it's nas"))->toBe("'it'\\''s nas'");
});

it('asks for MSS clamping by hand on an interface it cannot name', function () {
    expect(VyosCommands::pppoe(vyosSetup('bond0')))->toContain('# Set ip adjust-mss 1452 on bond0 by hand.');
});

it('deletes each pool before its ranges, so a second paste replaces them', function () {
    $lines = VyosCommands::pppoe(vyosSetup());
    $first = fn (string $prefix): int => collect($lines)->search(fn (string $line): bool => str_starts_with($line, $prefix));

    foreach (['pppoe_pool', 'disabled_pool'] as $name) {
        $delete = array_search("delete service pppoe-server client-ip-pool '{$name}'", $lines, true);

        expect($delete)->toBeInt()
            ->and($delete)->toBeLessThan($first("set service pppoe-server client-ip-pool '{$name}' range"));
    }

    expect(collect($lines)->filter(fn (string $line): bool => str_starts_with($line, 'delete '))->count())->toBe(2);
});

it('names the access concentrator with only the characters VyOS takes', function () {
    $setup = vyosSetup(router: ['shortname' => 'Main NAS.1#']);

    expect(VyosCommands::pppoe($setup))->toContain("set service pppoe-server access-concentrator 'Main-NAS-1-'")
        ->and(VyosCommands::radius($setup->router, '10.0.0.10'))->toContain("set service pppoe-server authentication radius nas-identifier 'Main NAS.1#'")
        ->and(VyosCommands::acName('# #'))->toBe('---')
        ->and(VyosCommands::acName('vyos_lab-1'))->toBe('vyos_lab-1');
});

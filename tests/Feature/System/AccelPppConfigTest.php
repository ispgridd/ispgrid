<?php

use App\Models\Nas;
use App\Support\Ipv4Block;
use App\Support\Setup\AccelPppConfig;
use App\Support\Setup\RouterCommands;
use App\Support\Setup\RouterSetup;

function accelSetup(array $router = []): RouterSetup
{
    return new RouterSetup(
        router: Nas::factory()->accelPpp()->make(['shortname' => 'accel-1', 'nasname' => '10.0.0.2', 'secret' => 'Secret12345'] + $router),
        radiusIp: '10.0.0.10',
        poolName: 'pppoe_pool', pool: Ipv4Block::parse('10.10.0.0/22'),
        disabledPoolName: 'disabled_pool', disabled: Ipv4Block::parse('172.16.250.0/24'),
        gateway: '10.10.0.1', pppoeInterface: 'ens19.101', internetInterface: 'ens18',
    );
}

it('splits pools into runs inside one /24', function (string $typed, array $runs) {
    expect(RouterCommands::poolChunks(Ipv4Block::parse($typed)))->toBe($runs);
})->with([
    'a /22' => ['10.10.0.0/22', [['10.10.0.2', '10.10.0.255'], ['10.10.1.0', '10.10.1.255'], ['10.10.2.0', '10.10.2.255'], ['10.10.3.0', '10.10.3.254']]],
    'a range in one /24' => ['172.16.250.10-172.16.250.200', [['172.16.250.10', '172.16.250.200']]],
    'a range across a boundary' => ['10.0.0.200-10.0.1.20', [['10.0.0.200', '10.0.0.255'], ['10.0.1.0', '10.0.1.20']]],
    'a /30' => ['10.0.0.4/30', [['10.0.0.6', '10.0.0.6']]],
    'a /32' => ['10.0.0.5/32', [['10.0.0.5', '10.0.0.5']]],
]);

it('writes the RADIUS, DAE and shaper lines accel-ppp needs', function () {
    $file = AccelPppConfig::file(accelSetup());

    expect($file)
        ->toContain("server=10.0.0.10,Secret12345,auth-port=1812,acct-port=1813,req-limit=0,fail-timeout=0,max-fail=0,weight=1\n")
        ->toContain("dae-server=10.0.0.2:3799,Secret12345\n")
        ->toContain("nas-identifier=accel-1\n")->toContain("nas-ip-address=10.0.0.2\n")->toContain("bind=10.0.0.2\n")
        ->toContain("acct-interim-interval=300\n")->toContain("blast-protection=1\n")
        ->toContain("[shaper]\nvendor=Mikrotik\nattr=Mikrotik-Rate-Limit\n")
        ->toContain("dns1=8.8.8.8\ndns2=1.1.1.1\n")
        ->toContain("interface=ens19.101\n")->toContain("auth_mschap_v1\n")
        ->not->toContain('single-session')
        ->not->toMatch('/^;/m');
});

it('leaves blast-protection out when Message-Authenticator is not required', function () {
    expect(AccelPppConfig::file(accelSetup(['require_message_auth' => false])))->not->toContain('blast-protection');
});

it('lists both pools by name, one line per run', function () {
    expect(AccelPppConfig::file(accelSetup()))
        ->toContain("gw-ip-address=10.10.0.1\nattr=Framed-Pool\n10.10.0.2-255,name=pppoe_pool\n10.10.1.0-255,name=pppoe_pool\n10.10.2.0-255,name=pppoe_pool\n10.10.3.0-254,name=pppoe_pool\n172.16.250.2-254,name=disabled_pool\n");
});

it('hands customers without a Framed-Pool an address from the customers\' pool, as a MikroTik profile does', function () {
    expect(AccelPppConfig::file(accelSetup()))->toContain("[pppoe]\ninterface=ens19.101\nac-name=accel-1\nip-pool=pppoe_pool\n");
});

it('gives customers NAT and MSS clamping, and disabled customers only the notice page and DNS, with its replies on every install', function () {
    $rules = AccelPppConfig::nftables(accelSetup());

    expect($rules)
        ->toStartWith("table ip ispgrid {}\ndelete table ip ispgrid\n")
        ->toContain('ip saddr 10.10.0.0/22 oifname "ens18" masquerade')
        ->toContain('ip saddr 172.16.250.0/24 tcp dport 80 dnat to 10.0.0.10:8088')
        ->toContain('ip saddr 172.16.250.0/24 udp dport 53 oifname "ens18" masquerade')
        ->toContain('tcp flags syn tcp option maxseg size set rt mtu')
        ->toContain('ip daddr 10.0.0.10 tcp dport 8088 masquerade');
});

it('loads its rules through a unit of its own, so the NAS keeps its other firewall rules', function () {
    expect(implode("\n", AccelPppConfig::hostCommands()))
        ->toContain('ExecStart=/usr/sbin/nft -f /etc/ispgrid.nft')
        ->toContain('> /etc/systemd/system/ispgrid-nftables.service')
        ->toContain("systemctl daemon-reload\nsystemctl enable ispgrid-nftables\nsystemctl restart ispgrid-nftables\nsystemctl restart accel-ppp")
        ->not->toContain('nftables.conf')
        ->not->toContain('enable --now nftables');
});

it('lets accel-ppp listen for Disconnect even before a tunnel brings the NAS address up', function () {
    expect(AccelPppConfig::hostCommands())
        ->toContain("printf 'net.ipv4.ip_forward=1\\nnet.ipv4.ip_nonlocal_bind=1\\n' > /etc/sysctl.d/90-ispgrid.conf");
});

it('creates the log folder before accel-ppp starts', function () {
    expect(AccelPppConfig::hostCommands()[0])->toBe('mkdir -p /var/log/accel-ppp');
});

<?php

namespace App\Support\Setup;

use App\Support\Ipv4Block;

/**
 * The config an accel-ppp NAS needs (SETUP.md section 10): one complete /etc/accel-ppp.conf, an nftables file for
 * NAT, MSS clamping and disabled customers, and the root commands that turn them on. Checked on accel-ppp 1.15.
 */
final class AccelPppConfig
{
    /**
     * The whole /etc/accel-ppp.conf. Comments start with `#`: accel-ppp refuses a `;` line before the first section.
     */
    public static function file(RouterSetup $setup): string
    {
        $router = $setup->router;

        $lines = [
            "# /etc/accel-ppp.conf for the NAS {$router->shortname}, made by ISPGrid.",
            '# Keep the [shaper] lines when you edit this file.',
            '',
            '[modules]',
            'log_file',
            'pppoe',
            'auth_pap',
            'auth_chap_md5',
            'auth_mschap_v1',
            'auth_mschap_v2',
            'radius',
            'ippool',
            'shaper',
            'sigchld',
            '',
            '[core]',
            'log-error=/var/log/accel-ppp/core.log',
            'thread-count=4',
            '',
            '[ppp]',
            'min-mtu=1280',
            'mtu=1492',
            'mru=1492',
            'ipv4=require',
            'ipv6=deny',
            'lcp-echo-interval=20',
            'lcp-echo-failure=3',
            '',
            '[pppoe]',
            "interface={$setup->pppoeInterface}",
            "ac-name={$router->shortname}",
            // A plan or customer without a Framed-Pool takes this pool, as from a MikroTik profile's remote-address.
            "ip-pool={$setup->poolName}",
            '',
            '[dns]',
            'dns1=8.8.8.8',
            'dns2=1.1.1.1',
            '',
            '[radius]',
            "nas-identifier={$router->shortname}",
            "nas-ip-address={$router->nasname}",
            "bind={$router->nasname}",
            "gw-ip-address={$setup->gateway}",
            "server={$setup->radiusIp},{$router->secret},auth-port=1812,acct-port=1813,req-limit=0,fail-timeout=0,max-fail=0,weight=1",
            "dae-server={$router->nasname}:3799,{$router->secret}",
            'acct-interim-interval=300',
            'acct-on=1',
            'timeout=3',
            'max-try=3',
            ...($router->require_message_auth ? ['blast-protection=1'] : []),
            '',
            '[ip-pool]',
            "gw-ip-address={$setup->gateway}",
            'attr=Framed-Pool',
            ...self::poolLines($setup->poolName, $setup->pool),
            ...self::poolLines($setup->disabledPoolName, $setup->disabled),
            '',
            '# Without the [shaper] lines below customers get no speed limit: they make accel-ppp read the speed',
            '# ISPGrid sends in Mikrotik-Rate-Limit.',
            '[shaper]',
            'vendor=Mikrotik',
            'attr=Mikrotik-Rate-Limit',
            '',
            '[log]',
            'log-file=/var/log/accel-ppp/accel-ppp.log',
            'log-emerg=/var/log/accel-ppp/emerg.log',
            'level=3',
            'copy=0',
            '',
            '[cli]',
            'tcp=127.0.0.1:2001',
            'telnet=127.0.0.1:2000',
        ];

        return implode("\n", $lines)."\n";
    }

    /**
     * /etc/ispgrid.nft: NAT for customers out of the internet interface, MSS clamping on the PPPoE links,
     * and for disabled customers only the notice page and DNS (as RouterCommands::disabledCustomers). The notice
     * page's requests leave with the NAS's own address on every install: a WireGuard tunnel drops any other source,
     * and a server on the LAN would answer past the NAS. The first two lines let the file be loaded again without
     * duplicating rules.
     */
    public static function nftables(RouterSetup $setup): string
    {
        $wan = $setup->internetInterface;

        $lines = [
            'table ip ispgrid {}',
            'delete table ip ispgrid',
            '# ISPGrid: NAT and MSS clamping for PPPoE customers; disabled customers get the notice page and DNS only.',
            'table ip ispgrid {',
            '    chain prerouting {',
            '        type nat hook prerouting priority dstnat; policy accept;',
            "        ip saddr {$setup->disabled} tcp dport 80 dnat to {$setup->radiusIp}:8088",
            '    }',
            '    chain postrouting {',
            '        type nat hook postrouting priority srcnat; policy accept;',
            "        ip saddr {$setup->pool} oifname \"{$wan}\" masquerade",
            "        ip saddr {$setup->disabled} udp dport 53 oifname \"{$wan}\" masquerade",
            "        ip daddr {$setup->radiusIp} tcp dport 8088 masquerade",
            '    }',
            '    chain forward {',
            '        type filter hook forward priority mangle; policy accept;',
            '        iifname "ppp*" tcp flags syn tcp option maxseg size set rt mtu',
            '        oifname "ppp*" tcp flags syn tcp option maxseg size set rt mtu',
            '    }',
            '}',
        ];

        return implode("\n", $lines)."\n";
    }

    /**
     * Run as root on the NAS after saving both files. First the log folder the config writes to, which a self-built
     * accel-ppp may not have. Forwarding; non-local bind, because accel-ppp binds its
     * Disconnect port (dae-server) to the NAS address once at start, which a WireGuard tunnel may not have brought up
     * yet. Then a unit of its own that loads only ispgrid.nft at every boot: nftables.service would load the stock
     * /etc/nftables.conf, whose `flush ruleset` wipes ufw's, Docker's or fail2ban's rules. Last, the rules and accel-ppp.
     *
     * @return list<string>
     */
    public static function hostCommands(): array
    {
        $unit = ['[Unit]', 'Description=ISPGrid NAT rules for PPPoE customers', 'Before=accel-ppp.service', '[Service]',
            'Type=oneshot', 'RemainAfterExit=yes', 'ExecStart=/usr/sbin/nft -f /etc/ispgrid.nft',
            'ExecStop=-/usr/sbin/nft delete table ip ispgrid', '[Install]', 'WantedBy=multi-user.target'];

        return [
            'mkdir -p /var/log/accel-ppp',
            "printf 'net.ipv4.ip_forward=1\\nnet.ipv4.ip_nonlocal_bind=1\\n' > /etc/sysctl.d/90-ispgrid.conf",
            'sysctl --system',
            "printf '%s\\n' '".implode("' '", $unit)."' > /etc/systemd/system/ispgrid-nftables.service",
            'systemctl daemon-reload',
            'systemctl enable ispgrid-nftables',
            'systemctl restart ispgrid-nftables',
            'systemctl restart accel-ppp',
        ];
    }

    /**
     * One `a.b.c.x-y,name=<pool>` line per run of the pool inside one /24.
     *
     * @return list<string>
     */
    private static function poolLines(string $name, Ipv4Block $block): array
    {
        return array_map(
            fn (array $run): string => $run[0].'-'.substr($run[1], strrpos($run[1], '.') + 1).",name={$name}",
            RouterCommands::poolChunks($block),
        );
    }
}

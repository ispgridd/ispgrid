<?php

namespace App\Support\Setup;

use App\Models\Nas;
use App\Support\Ipv4Block;

/**
 * The VyOS commands for a PPPoE NAS (SETUP.md section 11): VyOS 1.5 / rolling syntax, checked on 2026.11. Each
 * block runs in configure mode and ends with commit and save. Values are single-quoted for VyOS's shell.
 */
final class VyosCommands
{
    /**
     * A value in single quotes; a quote inside it is closed, escaped and reopened, so it cannot end the value.
     */
    public static function quote(string $value): string
    {
        return "'".str_replace("'", "'\\''", $value)."'";
    }

    /**
     * The NAS name as VyOS takes it for the access concentrator: only letters, digits, - and _ (2026.11 refuses any
     * other character on that one line and commits the rest, keeping the old name). RADIUS gets the real name.
     */
    public static function acName(string $name): string
    {
        return (string) preg_replace('/[^A-Za-z0-9_-]/', '-', $name);
    }

    /**
     * RADIUS for the PPPoE server (First NAS step): authentication and accounting, the speed from
     * Mikrotik-Rate-Limit, Disconnect on port 3799 and, when required, Message-Authenticator both ways.
     *
     * @return list<string>
     */
    public static function radius(Nas $router, string $radiusIp): array
    {
        $prefix = 'set service pppoe-server authentication';
        $secret = self::quote($router->secret);
        $address = self::quote($router->nasname);

        return [
            'configure',
            "{$prefix} mode 'radius'",
            "{$prefix} radius server {$radiusIp} key {$secret}",
            "{$prefix} radius nas-identifier ".self::quote((string) $router->shortname),
            "{$prefix} radius nas-ip-address {$address}",
            "{$prefix} radius source-address {$address}",
            "{$prefix} radius accounting-interim-interval '300'",
            "{$prefix} radius rate-limit enable",
            "{$prefix} radius rate-limit vendor 'Mikrotik'",
            "{$prefix} radius rate-limit attribute 'Mikrotik-Rate-Limit'",
            "{$prefix} radius dynamic-author server {$address}",
            "{$prefix} radius dynamic-author port '3799'",
            "{$prefix} radius dynamic-author key {$secret}",
            ...($router->require_message_auth ? [
                "{$prefix} radius message-authenticator include-access-request",
                "{$prefix} radius message-authenticator require-access-response",
            ] : []),
            'commit',
            'save',
            'exit',
        ];
    }

    /**
     * The PPPoE server, both pools, DNS and several sessions per user (Pools step), then NAT for customers, the
     * notice page and DNS for disabled customers, and MSS clamping on the internet interface. Each pool is deleted
     * before its ranges, so a second paste replaces the ranges instead of adding to them (both in one commit).
     *
     * @return list<string>
     */
    public static function pppoe(RouterSetup $setup): array
    {
        $server = 'set service pppoe-server';
        $pool = self::quote($setup->poolName);
        $disabledPool = self::quote($setup->disabledPoolName);
        $wan = self::quote($setup->internetInterface);
        $radius = self::quote($setup->radiusIp);
        $customers = self::quote((string) $setup->pool);
        $disabled = self::quote((string) $setup->disabled);

        return [
            'configure',
            "{$server} interface ".self::quote($setup->pppoeInterface),
            "{$server} access-concentrator ".self::quote(self::acName((string) $setup->router->shortname)),
            "{$server} gateway-address ".self::quote($setup->gateway),
            ...self::poolRanges($pool, $setup->pool),
            ...self::poolRanges($disabledPool, $setup->disabled),
            "{$server} default-pool {$pool}",
            "{$server} name-server '8.8.8.8'",
            "{$server} name-server '1.1.1.1'",
            "{$server} mtu '1492'",
            "{$server} session-control 'disable'",
            "set nat source rule 100 source address {$customers}",
            "set nat source rule 100 outbound-interface name {$wan}",
            "set nat source rule 100 translation address 'masquerade'",
            "set nat source rule 100 description 'ISPGrid: PPPoE customers'",
            "set nat source rule 101 source address {$disabled}",
            "set nat source rule 101 protocol 'udp'",
            "set nat source rule 101 destination port '53'",
            "set nat source rule 101 outbound-interface name {$wan}",
            "set nat source rule 101 translation address 'masquerade'",
            "set nat source rule 101 description 'ISPGrid: DNS for disabled customers'",
            "set nat destination rule 100 source address {$disabled}",
            "set nat destination rule 100 protocol 'tcp'",
            "set nat destination rule 100 destination port '80'",
            "set nat destination rule 100 translation address {$radius}",
            "set nat destination rule 100 translation port '8088'",
            "set nat destination rule 100 description 'ISPGrid: notice page'",
            // The notice page's requests leave with the NAS's own address on every install (see AccelPppConfig).
            "set nat source rule 102 destination address {$radius}",
            "set nat source rule 102 protocol 'tcp'",
            "set nat source rule 102 destination port '8088'",
            "set nat source rule 102 translation address 'masquerade'",
            "set nat source rule 102 description 'ISPGrid: notice page replies'",
            self::adjustMss($setup->internetInterface),
            'commit',
            'save',
            'exit',
        ];
    }

    /**
     * One pool: deleted first, then its ranges, so a second paste replaces them instead of adding to them.
     *
     * @return list<string>
     */
    private static function poolRanges(string $name, Ipv4Block $block): array
    {
        return [
            "delete service pppoe-server client-ip-pool {$name}",
            ...array_map(fn (array $run): string => "set service pppoe-server client-ip-pool {$name} range '{$run[0]}-{$run[1]}'", RouterCommands::poolChunks($block)),
        ];
    }

    /**
     * MSS clamping (MikroTik's change-tcp-mss) on an ethernet port or VLAN; any other interface is left to the
     * operator, since its config path differs.
     */
    private static function adjustMss(string $interface): string
    {
        if (preg_match('/^(eth\d+)(?:\.(\d+))?$/', $interface, $matches) !== 1) {
            return "# Set ip adjust-mss 1452 on {$interface} by hand.";
        }

        $vif = isset($matches[2]) ? " vif {$matches[2]}" : '';

        return "set interfaces ethernet {$matches[1]}{$vif} ip adjust-mss '1452'";
    }
}

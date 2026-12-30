<?php

namespace App\Support\Addons;

use App\Models\Ip;
use App\Models\IpRange;
use App\Support\Ipv4Block;
use Illuminate\Database\Eloquent\Builder;

/**
 * The IP ranges and customers' static IPs for add-ons, read only: core alone decides which address a customer gets.
 * It checks no permission. Show ranges to staff with "view-network" and usernames to staff with "view-customers".
 * Deleted ranges are left out, with their addresses.
 */
final class IpInventory
{
    /**
     * Every range in order of its first address.
     *
     * @return list<IpInventoryRange>
     */
    public function ranges(): array
    {
        return array_values(IpRange::query()
            ->withCount(['ips', 'ips as given_out_count' => fn (Builder $query) => $query->whereIn('id', Ip::query()->givenOut()->select('id'))])
            ->get()
            ->map(fn (IpRange $range): array => [$range, $range->block()])
            ->filter(fn (array $pair): bool => $pair[1] !== null)
            ->sortBy(fn (array $pair): int => $pair[1]->first)
            ->map(fn (array $pair): IpInventoryRange => $this->range(...$pair))
            ->all());
    }

    /**
     * The addresses from $first to $last that are not free, in order: given out, or taken out of the inventory.
     * An address no range holds is not listed. Ranges are IPv4 only, so a question about IPv6 has no answers.
     *
     * @return list<IpInventoryAddress>
     */
    public function addresses(string $first, string $last): array
    {
        $asked = Ipv4Block::parse("{$first}-{$last}");

        if ($asked === null) {
            return [];
        }

        return array_values(Ip::withTrashed()
            ->whereHas('range')
            ->whereRaw('INET_ATON(address) BETWEEN ? AND ?', [$asked->first, $asked->last])
            ->where(fn (Builder $query) => $query->whereNotNull('deleted_at')->orWhere(fn (Builder $query) => $query->givenOut()))
            ->with('account:id,username,ip_id')
            ->orderByRaw('INET_ATON(address)')
            ->get()
            ->map(fn (Ip $ip): IpInventoryAddress => $this->address($ip))
            ->all());
    }

    /**
     * Whether core keeps this address for customers: free or given out in a range. Use it for something else only
     * after staff take it out on Network, IP ranges.
     */
    public function isForCustomers(string $address): bool
    {
        return Ip::query()->whereHas('range')->where('address', $address)->exists();
    }

    private function range(IpRange $range, Ipv4Block $block): IpInventoryRange
    {
        return new IpInventoryRange(
            id: $range->id,
            name: $range->name,
            kind: $range->kind->value,
            first: long2ip($block->first),
            last: long2ip($block->last),
            cidr: $block->isSubnet() ? (string) $block : null,
            gateway: $range->gateway,
            total: (int) $range->getAttribute('ips_count'),
            givenOut: (int) $range->getAttribute('given_out_count'),
            href: route('ip-ranges.show', $range),
        );
    }

    private function address(Ip $ip): IpInventoryAddress
    {
        $account = $ip->trashed() ? null : $ip->account;

        return new IpInventoryAddress(
            address: $ip->address,
            state: $ip->trashed() ? IpInventoryAddress::TAKEN_OUT : IpInventoryAddress::GIVEN_OUT,
            accountId: $account?->id,
            username: $account?->username,
            href: $account === null ? null : route('customers.show', $account),
        );
    }
}

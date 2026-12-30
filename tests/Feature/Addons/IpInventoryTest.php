<?php

use App\Models\Account;
use App\Models\Ip;
use App\Models\IpRange;
use App\Support\Addons\IpInventory;
use App\Support\Addons\IpInventoryAddress;
use App\Support\Addons\IpInventoryRange;
use Illuminate\Support\Facades\DB;

/**
 * An IPoE range, or a PPPoE one without a gateway, with its inventory filled as the IP ranges page does.
 */
function filledRange(string $network, ?string $gateway = null, bool $leaveOutEdges = false): IpRange
{
    $factory = $gateway === null ? IpRange::factory()->pppoe() : IpRange::factory();
    $range = $factory->create(['network' => $network, 'gateway' => $gateway, 'leave_out_edges' => $leaveOutEdges])->refresh();

    Ip::query()->insert(array_map(
        fn (string $address): array => ['ip_range_id' => $range->id, 'address' => $address],
        array_values(array_diff($range->usableAddresses(), [(string) $gateway])),
    ));

    return $range;
}

function inventoryIp(string $address): Ip
{
    return Ip::withTrashed()->where('address', $address)->sole();
}

function giveTo(string $username, string $address): Account
{
    return Account::factory()->create(['username' => $username, 'ip_id' => inventoryIp($address)->id]);
}

/**
 * @return list<string>
 */
function heldAddresses(string $first, string $last): array
{
    return array_column(app(IpInventory::class)->addresses($first, $last), 'address');
}

it('lists the ranges by address, with how many addresses are given out', function () {
    $pppoe = filledRange('198.51.100.10-198.51.100.20');
    $ipoe = filledRange('192.0.2.0/29', gateway: '192.0.2.1');
    giveTo('asha', '192.0.2.2');
    inventoryIp('192.0.2.3')->update(['is_used' => true]);
    inventoryIp('192.0.2.4')->delete();

    expect(app(IpInventory::class)->ranges())->toEqual([
        new IpInventoryRange(
            id: $ipoe->id,
            name: $ipoe->name,
            kind: 'ipoe',
            first: '192.0.2.0',
            last: '192.0.2.7',
            cidr: '192.0.2.0/29',
            gateway: '192.0.2.1',
            total: 4,
            givenOut: 2,
            href: route('ip-ranges.show', $ipoe),
        ),
        new IpInventoryRange(
            id: $pppoe->id,
            name: $pppoe->name,
            kind: 'pppoe',
            first: '198.51.100.10',
            last: '198.51.100.20',
            cidr: null,
            gateway: null,
            total: 11,
            givenOut: 0,
            href: route('ip-ranges.show', $pppoe),
        ),
    ]);
});

it('leaves a deleted range and its addresses out', function () {
    $range = filledRange('192.0.2.0/29');
    $range->ips()->delete();
    $range->delete();

    $inventory = app(IpInventory::class);

    expect($inventory->ranges())->toBe([])
        ->and($inventory->addresses('192.0.2.0', '192.0.2.7'))->toBe([])
        ->and($inventory->isForCustomers('192.0.2.2'))->toBeFalse();
});

it('lists the addresses that are not free, with the customer', function () {
    filledRange('192.0.2.0/28');
    $account = giveTo('asha', '192.0.2.10');
    inventoryIp('192.0.2.9')->update(['is_used' => true]);
    inventoryIp('192.0.2.2')->delete();

    expect(app(IpInventory::class)->addresses('192.0.2.0', '192.0.2.15'))->toEqual([
        new IpInventoryAddress('192.0.2.2', 'taken-out', null, null, null),
        new IpInventoryAddress('192.0.2.9', 'given-out', null, null, null),
        new IpInventoryAddress('192.0.2.10', 'given-out', $account->id, 'asha', route('customers.show', $account)),
    ]);
});

it('answers only for the addresses asked for', function () {
    filledRange('192.0.2.0/28');

    foreach (['192.0.2.3', '192.0.2.4', '192.0.2.10', '192.0.2.11'] as $address) {
        inventoryIp($address)->delete();
    }

    expect(heldAddresses('192.0.2.4', '192.0.2.10'))->toBe(['192.0.2.4', '192.0.2.10'])
        ->and(heldAddresses('192.0.2.4', '192.0.2.4'))->toBe(['192.0.2.4']);
});

it('has nothing to say about IPv6, a wrong address, or a last address before the first', function (string $first, string $last) {
    filledRange('192.0.2.0/29');
    inventoryIp('192.0.2.2')->delete();

    expect(app(IpInventory::class)->addresses($first, $last))->toBe([]);
})->with([
    'IPv6' => ['2001:db8::', '2001:db8::ffff'],
    'not an address' => ['192.0.2.0', 'router'],
    'empty' => ['', ''],
    'last before first' => ['192.0.2.7', '192.0.2.0'],
]);

it('knows which addresses are kept for customers', function (string $address, bool $isForCustomers) {
    filledRange('192.0.2.0/29', leaveOutEdges: true);
    giveTo('asha', '192.0.2.2');
    inventoryIp('192.0.2.3')->delete();

    expect(app(IpInventory::class)->isForCustomers($address))->toBe($isForCustomers);
})->with([
    'free' => ['192.0.2.1', true],
    'given out' => ['192.0.2.2', true],
    'taken out' => ['192.0.2.3', false],
    'the first address, left out of the range' => ['192.0.2.0', false],
    'outside every range' => ['192.0.2.8', false],
    'IPv6' => ['2001:db8::1', false],
]);

it('asks the database the same few questions for a small and a large range', function () {
    filledRange('10.20.0.0/20');
    Ip::query()->update(['is_used' => true]);
    giveTo('asha', '10.20.0.5');
    giveTo('ravi', '10.20.0.6');

    DB::enableQueryLog();
    $ranges = app(IpInventory::class)->ranges();
    $forRanges = count(DB::getQueryLog());

    DB::flushQueryLog();
    $addresses = app(IpInventory::class)->addresses('10.20.0.0', '10.20.15.255');
    $forAddresses = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($ranges[0]->givenOut)->toBe(4096)
        ->and($addresses)->toHaveCount(4096)
        ->and($forRanges)->toBe(1)
        ->and($forAddresses)->toBeLessThanOrEqual(2);
});

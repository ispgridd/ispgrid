<?php

namespace App\Support\Addons;

/**
 * An IP range as an add-on sees it. `cidr` is null for a first-to-last range, `kind` is "ipoe" or "pppoe". `total`
 * counts the addresses customers can have (without the gateway and those taken out), `givenOut` the ones they have.
 */
final readonly class IpInventoryRange
{
    /**
     * @param  string  $href  the range's page, for staff who may view the network
     */
    public function __construct(
        public int $id,
        public string $name,
        public string $kind,
        public string $first,
        public string $last,
        public ?string $cidr,
        public ?string $gateway,
        public int $total,
        public int $givenOut,
        public string $href,
    ) {}
}

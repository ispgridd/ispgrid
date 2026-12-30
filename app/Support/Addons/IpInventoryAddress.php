<?php

namespace App\Support\Addons;

/**
 * An address of an IP range that is not free, as an add-on sees it. The customer is null when the address was taken
 * out, or is marked as given out without a customer.
 */
final readonly class IpInventoryAddress
{
    public const GIVEN_OUT = 'given-out';

    public const TAKEN_OUT = 'taken-out';

    /**
     * @param  self::GIVEN_OUT|self::TAKEN_OUT  $state
     * @param  ?string  $href  the customer's page, for staff who may view customers
     */
    public function __construct(
        public string $address,
        public string $state,
        public ?int $accountId,
        public ?string $username,
        public ?string $href,
    ) {}
}

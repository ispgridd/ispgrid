<?php

namespace App\Support;

use App\Enums\NasType;
use App\Enums\ServiceType;
use App\Models\Nas;

/**
 * Warnings for the plan and customer forms about features some NAS types lack (accel-ppp and VyOS read only the
 * upload/download part of Mikrotik-Rate-Limit, end no session at a limit and have no address lists). Each is null
 * while no live NAS lacks the feature, so a MikroTik-only network sees none.
 */
final class NasLimits
{
    public static function speedNote(): ?string
    {
        $types = self::lacking(fn (NasType $type): bool => ! $type->supportsRateExtras());

        if ($types === null) {
            return null;
        }

        return __(':types NAS use only the upload and download speeds. Burst, priority and minimum speed work on MikroTik only.', ['types' => $types]);
    }

    public static function limitsNote(): ?string
    {
        $types = self::lacking(fn (NasType $type): bool => ! $type->endsSessionAtLimit());

        if ($types === null) {
            return null;
        }

        return __("On :types NAS a data limit or fair usage speed takes effect at the customer's next login, not the moment the limit is reached. Resets and time slots still end the session on time.", ['types' => $types]);
    }

    public static function addressListsNote(): ?string
    {
        $types = self::lacking(fn (NasType $type): bool => ! $type->supportsAddressLists());

        if ($types === null) {
            return null;
        }

        return __('Address lists work on MikroTik only. :types NAS ignore them.', ['types' => $types]);
    }

    /**
     * When the customer's NAS cannot serve their service type (Hotspot or IPoE on accel-ppp or VyOS).
     */
    public static function serviceNote(?Nas $router, ?ServiceType $type): ?string
    {
        if ($router === null || $type === null || $router->kind()->supportsService($type)) {
            return null;
        }

        return __(":service works on MikroTik only. This customer's NAS is :type.", ['service' => $type->label(), 'type' => $router->kind()->label()]);
    }

    /**
     * The labels of the live NAS types that lack a feature, in NasType case order, or null when there are none.
     *
     * @param  callable(NasType): bool  $lacks
     */
    private static function lacking(callable $lacks): ?string
    {
        $inUse = Nas::typesInUse();
        $labels = array_map(
            fn (NasType $type): string => $type->label(),
            array_values(array_filter(NasType::cases(), fn (NasType $type): bool => in_array($type, $inUse, true) && $lacks($type))),
        );

        return $labels === [] ? null : implode(', ', $labels);
    }
}

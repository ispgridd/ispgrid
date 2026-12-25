<?php

namespace App\Enums;

/**
 * The router brands a NAS can be (nas.type). Every per-type fact lives here: the NAS page, the setup page, the
 * plan and customer forms and the dashboard read it from this enum.
 */
enum NasType: string
{
    case Mikrotik = 'mikrotik';
    case AccelPpp = 'accel-ppp';
    case Vyos = 'vyos';

    /**
     * Brand names, never translated.
     */
    public function label(): string
    {
        return match ($this) {
            self::Mikrotik => 'MikroTik',
            self::AccelPpp => 'accel-ppp',
            self::Vyos => 'VyOS',
        };
    }

    /**
     * Only RouterOS has a version that decides whether Message-Authenticator is sent.
     */
    public function asksRouterOsVersion(): bool
    {
        return $this === self::Mikrotik;
    }

    /**
     * Burst, priority and minimum speed in Mikrotik-Rate-Limit: the others read upload and download only.
     */
    public function supportsRateExtras(): bool
    {
        return $this === self::Mikrotik;
    }

    public function supportsAddressLists(): bool
    {
        return $this === self::Mikrotik;
    }

    /**
     * Whether the NAS ends a running session when a data limit (Mikrotik-*-Limit) is reached.
     */
    public function endsSessionAtLimit(): bool
    {
        return $this === self::Mikrotik;
    }

    /**
     * PPPoE (and leased lines, which never reach the NAS) work on every type; Hotspot and IPoE need MikroTik.
     */
    public function supportsService(ServiceType $type): bool
    {
        return match ($type) {
            ServiceType::Ppp, ServiceType::Static => true,
            ServiceType::Hotspot, ServiceType::Ipoe => $this === self::Mikrotik,
        };
    }

    /**
     * The version this type was checked with in the lab; MikroTik names its own version on the form.
     */
    public function testedVersion(): ?string
    {
        return match ($this) {
            self::Mikrotik => null,
            self::AccelPpp => '1.15',
            self::Vyos => '2026.11',
        };
    }

    /**
     * Whether the router's config reads # in a secret as the start of a comment (VyOS 2026.11's accel-ppp does,
     * lab 2026-12-25), so a secret with # never matches.
     */
    public function readsHashAsComment(): bool
    {
        return $this !== self::Mikrotik;
    }

    /**
     * The setting that makes the NAS send Message-Authenticator; MikroTik's comes from its RouterOS version.
     */
    public function messageAuthSetting(): ?string
    {
        return match ($this) {
            self::Mikrotik => null,
            self::AccelPpp => 'blast-protection=1 in [radius]',
            self::Vyos => 'set service pppoe-server authentication radius message-authenticator include-access-request',
        };
    }

    /**
     * The badge for a NAS whose requests isp drops because they lack Message-Authenticator.
     */
    public function droppingNotice(): string
    {
        return $this === self::Mikrotik
            ? __('Requests are being dropped: no Message-Authenticator. Check the RouterOS version.')
            : __('Requests are being dropped: no Message-Authenticator. Add this on the NAS: :setting', ['setting' => $this->messageAuthSetting()]);
    }

    /**
     * The values of the types that are not asked for a RouterOS version.
     *
     * @return list<string>
     */
    public static function withoutRouterOsVersion(): array
    {
        return collect(self::cases())->reject->asksRouterOsVersion()->map->value->values()->all();
    }

    /**
     * @return array<string, string> value => label, MikroTik first
     */
    public static function options(): array
    {
        return collect(self::cases())->mapWithKeys(fn (self $type): array => [$type->value => $type->label()])->all();
    }
}

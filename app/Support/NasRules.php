<?php

namespace App\Support;

use App\Enums\NasType;
use App\Models\Nas;
use App\Rules\NotUsedByTrashed;
use Closure;
use Illuminate\Support\Fluent;
use Illuminate\Validation\Rule;

/**
 * The NAS rules the NAS page and the setup page share.
 */
final class NasRules
{
    /**
     * The type is checked under $typeField, the property name of the page's type field (the setup page has no
     * plain `type`).
     *
     * @return array<string, array<int, mixed>>
     */
    public static function rules(?int $ignoreId = null, string $typeField = 'type'): array
    {
        return [
            'shortname' => ['required', 'string', 'max:32', 'regex:/^[\x20-\x7E]+$/D',
                Rule::unique(Nas::class, 'shortname')->withoutTrashed()->ignore($ignoreId),
                new NotUsedByTrashed(Nas::class, 'shortname', __('A deleted NAS uses this name. Restore it instead.'), $ignoreId),
            ],
            'nasname' => ['required', 'ipv4',
                Rule::unique(Nas::class, 'nasname')->withoutTrashed()->ignore($ignoreId),
                new NotUsedByTrashed(Nas::class, 'nasname', __('A deleted NAS uses this IP address. Restore it instead.'), $ignoreId),
            ],
            'secret' => ['required', 'string', 'min:8', 'max:60', 'regex:/^[A-Za-z0-9._~!@#%^*+=-]+$/D',
                Rule::when(fn (Fluent $input): bool => NasType::tryFrom((string) $input->get($typeField))?->readsHashAsComment() ?? false, ['not_regex:/#/'])],
            $typeField => ['required', Rule::enum(NasType::class)],
            'require_message_auth' => ['boolean'],
            // Left out for the types that have no RouterOS version; a request without a type is checked as MikroTik.
            'routeros_version' => ['exclude_if:'.$typeField.','.implode(',', NasType::withoutRouterOsVersion()), 'required', 'string', function (string $attribute, string $value, Closure $fail): void {
                if (RouterOsVersion::parse($value) === null) {
                    $fail(__('Enter the version as the NAS shows it, e.g. 7.23.7.'));
                }
            }],
            'description' => ['nullable', 'string', 'max:200'],
        ];
    }

    /**
     * The type columns to store: MikroTik keeps its version and decides Message-Authenticator from it; the other
     * types have no version and take the form's switch.
     *
     * @param  array<string, mixed>  $validated
     * @return array{type: string, routeros_version: ?string, require_message_auth: bool}
     */
    public static function typeAttributes(array $validated): array
    {
        $type = NasType::from($validated['type']);

        if ($type->asksRouterOsVersion()) {
            return [
                'type' => $type->value,
                'routeros_version' => trim($validated['routeros_version']),
                'require_message_auth' => RouterOsVersion::parse($validated['routeros_version'])->sendsMessageAuthenticator(),
            ];
        }

        return [
            'type' => $type->value,
            'routeros_version' => null,
            'require_message_auth' => (bool) ($validated['require_message_auth'] ?? true),
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function messages(): array
    {
        return [
            'nasname.ipv4' => __('Enter the IPv4 address the NAS sends RADIUS from, e.g. 10.0.0.1.'),
            'shortname.regex' => __('Use English letters, digits and symbols only: FreeRADIUS loads this name.'),
            'secret.regex' => __('Use letters, digits and . _ ~ ! @ # % ^ * + = - only.'),
            'secret.not_regex' => __('accel-ppp and VyOS read # as the start of a comment. Use another symbol.'),
        ];
    }
}

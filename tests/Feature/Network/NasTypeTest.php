<?php

use App\Enums\NasType;
use App\Enums\ServiceType;
use App\Models\Nas;
use Spatie\Activitylog\Models\Activity;

it('knows what each type supports', function () {
    expect(NasType::Mikrotik->asksRouterOsVersion())->toBeTrue()
        ->and(NasType::AccelPpp->asksRouterOsVersion())->toBeFalse()
        ->and(NasType::Vyos->supportsRateExtras())->toBeFalse()
        ->and(NasType::AccelPpp->supportsService(ServiceType::Ppp))->toBeTrue()
        ->and(NasType::AccelPpp->supportsService(ServiceType::Hotspot))->toBeFalse()
        ->and(NasType::Vyos->supportsService(ServiceType::Ipoe))->toBeFalse()
        ->and(NasType::Mikrotik->supportsService(ServiceType::Hotspot))->toBeTrue()
        ->and(NasType::options())->toBe(['mikrotik' => 'MikroTik', 'accel-ppp' => 'accel-ppp', 'vyos' => 'VyOS']);
});

it('treats a router of an unknown type as MikroTik', function () {
    expect(Nas::factory()->create(['type' => 'other'])->kind())->toBe(NasType::Mikrotik);
});

it('lists the types of live routers only', function () {
    Nas::factory()->create();
    Nas::factory()->vyos()->create();
    Nas::factory()->accelPpp()->create()->delete();

    expect(Nas::typesInUse())->toEqualCanonicalizing([NasType::Mikrotik, NasType::Vyos]);
});

it('gives no Blast-RADIUS warning for accel-ppp or VyOS, whatever the version column holds', function () {
    expect(Nas::factory()->vyos()->create(['routeros_version' => '6.49.17'])->versionWarning())->toBeNull();
});

it('logs a type change', function () {
    $router = Nas::factory()->create();
    $router->update(['type' => 'vyos', 'routeros_version' => null]);

    expect(collect(Activity::query()->latest('id')->firstOrFail()->attribute_changes)->toArray()['attributes'])
        ->toHaveKey('type', 'vyos');
});

it('decides every fact for every type', function (NasType $type, array $facts) {
    expect([
        'asksRouterOsVersion' => $type->asksRouterOsVersion(),
        'supportsRateExtras' => $type->supportsRateExtras(),
        'supportsAddressLists' => $type->supportsAddressLists(),
        'endsSessionAtLimit' => $type->endsSessionAtLimit(),
        'readsHashAsComment' => $type->readsHashAsComment(),
        'printsPppoeConfig' => $type->printsPppoeConfig(),
        'noTypeNote' => $type->typeNote() === null,
        'noMessageAuthNote' => $type->messageAuthNote() === null,
    ])->toBe($facts);
})->with([
    'MikroTik' => [NasType::Mikrotik, ['asksRouterOsVersion' => true, 'supportsRateExtras' => true, 'supportsAddressLists' => true, 'endsSessionAtLimit' => true, 'readsHashAsComment' => false, 'printsPppoeConfig' => false, 'noTypeNote' => true, 'noMessageAuthNote' => true]],
    'accel-ppp' => [NasType::AccelPpp, ['asksRouterOsVersion' => false, 'supportsRateExtras' => false, 'supportsAddressLists' => false, 'endsSessionAtLimit' => false, 'readsHashAsComment' => true, 'printsPppoeConfig' => true, 'noTypeNote' => false, 'noMessageAuthNote' => false]],
    'VyOS' => [NasType::Vyos, ['asksRouterOsVersion' => false, 'supportsRateExtras' => false, 'supportsAddressLists' => false, 'endsSessionAtLimit' => false, 'readsHashAsComment' => true, 'printsPppoeConfig' => true, 'noTypeNote' => false, 'noMessageAuthNote' => false]],
]);

it('names the tested version and the setting in the notes', function () {
    expect(NasType::Vyos->typeNote())->toContain('Tested with VyOS 2026.11')
        ->and(NasType::AccelPpp->messageAuthNote())->toContain('blast-protection=1 in [radius]');
});

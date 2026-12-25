<?php

use App\Enums\Permission;
use App\Models\Account;
use App\Models\AppSetting;
use App\Models\Nas;
use App\Models\Pool;
use App\Models\RadiusSetting;
use App\Models\User;
use App\Support\Setup\FirstRunSetup;
use Database\Seeders\RadiusSettingSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

const RESTART = 'sudo systemctl restart freeradius';

beforeEach(function () {
    $this->actingAs(User::factory()->create());
    config(['radius.restart_command' => RESTART]);
    Process::fake();
});

function addRouter(array $fields = []): Testable
{
    $fields += ['shortname' => 'core-1', 'nasname' => '10.0.0.1', 'secret' => 'Secret12345', 'routeros_version' => '7.23.7'];

    $page = Livewire::test('pages::network.routers')->call('create');

    foreach ($fields as $field => $value) {
        $page->set($field, $value);
    }

    return $page->call('save');
}

it('adds a router, marks it from its RouterOS version and restarts FreeRADIUS', function () {
    addRouter(['nasname' => ' 10.0.0.1 '])->assertHasNoErrors()->assertDispatched('toast', variant: 'success');

    $router = Nas::query()->sole();

    expect($router->nasname)->toBe('10.0.0.1')
        ->and($router->type)->toBe('mikrotik')
        ->and($router->require_message_auth)->toBeTrue();

    Process::assertRan(RESTART);
});

it('warns about an old RouterOS and leaves Message-Authenticator off for it', function () {
    addRouter(['routeros_version' => '6.49.17'])->assertHasNoErrors();

    expect(Nas::query()->sole()->require_message_auth)->toBeFalse();

    Livewire::test('pages::network.routers')
        ->assertSee('RouterOS 6.49.17 is affected by the Blast-RADIUS security issue (CVE-2024-3596)');
});

it('shows the warning in the form while the version is typed', function () {
    Livewire::test('pages::network.routers')
        ->call('create')
        ->set('routeros_version', '7.14.3')
        ->assertSee('RouterOS 7.14.3 is affected by the Blast-RADIUS security issue');
});

it('refuses what FreeRADIUS cannot use', function (string $field, string $value) {
    addRouter([$field => $value])->assertHasErrors([$field]);

    expect(Nas::query()->count())->toBe(0);
    Process::assertNothingRan();
})->with([
    'IPv6 address' => ['nasname', '2001:db8::1'],
    'host name' => ['nasname', 'router.lan'],
    'short secret' => ['secret', 'abc'],
    'secret with a space' => ['secret', 'two words1'],
    'beta version' => ['routeros_version', '7.15rc1'],
    'name in Hindi' => ['shortname', 'मुख्य-राउटर'],
    'name with a line break' => ['shortname', 'core-1
'],
    'secret in Hindi' => ['secret', 'गुप्त-शब्द-12345'],
    'secret with a line break' => ['secret', 'Secret12345
'],
]);

it('tells staff to restore a deleted router instead of reusing its IP or name', function () {
    Nas::factory()->trashed()->create(['nasname' => '10.0.0.1', 'shortname' => 'old-core']);

    addRouter(['nasname' => '10.0.0.1', 'shortname' => 'old-core'])
        ->assertHasErrors(['nasname', 'shortname'])
        ->assertSee('A deleted NAS uses this IP address. Restore it instead.')
        ->assertSee('A deleted NAS uses this name. Restore it instead.');
});

it('rewrites Isp-Nas for the customers bound to a router whose IP changes', function () {
    $router = Nas::factory()->create(['nasname' => '10.0.0.1']);
    $bound = Account::factory()->create(['nas_id' => $router->id]);
    DB::table('radcheck')->insert([
        ['username' => $bound->username, 'attribute' => 'Isp-Nas', 'op' => ':=', 'value' => '10.0.0.1'],
        ['username' => 'someone_else', 'attribute' => 'Isp-Nas', 'op' => ':=', 'value' => '10.0.0.1'],
    ]);

    Livewire::test('pages::network.routers')
        ->call('edit', $router->id)
        ->set('nasname', '10.0.0.2')
        ->call('save')
        ->assertHasNoErrors();

    expect(DB::table('radcheck')->where('username', $bound->username)->value('value'))->toBe('10.0.0.2')
        ->and(DB::table('radcheck')->where('username', 'someone_else')->value('value'))->toBe('10.0.0.1');
    Process::assertRan(RESTART);
});

it('does not restart FreeRADIUS when only the name, description or version changes', function () {
    $router = Nas::factory()->create();

    Livewire::test('pages::network.routers')
        ->call('edit', $router->id)
        ->set('shortname', 'renamed')
        ->set('description', 'Tower 2')
        ->set('routeros_version', '6.49.17')
        ->call('save')
        ->assertHasNoErrors();

    expect($router->fresh()->require_message_auth)->toBeFalse();
    Process::assertNothingRan();
});

it('keeps the router saved and says so when the restart fails', function () {
    Process::fake(['*' => Process::result(errorOutput: 'sudo: a password is required', exitCode: 1)]);

    addRouter()->assertDispatched('toast', variant: 'danger', message: 'NAS saved. FreeRADIUS did not restart: sudo: a password is required');

    expect(Nas::query()->count())->toBe(1);
});

it('will not delete a router with a session online', function () {
    $router = Nas::factory()->create(['nasname' => '10.0.0.1']);
    DB::table('radacct')->insert([
        'acctsessionid' => 's1', 'acctuniqueid' => 'u1', 'username' => 'alice',
        'nasipaddress' => '10.0.0.1', 'acctstarttime' => now(),
    ]);

    Livewire::test('pages::network.routers')
        ->call('delete', $router->id)
        ->assertDispatched('toast', variant: 'danger');

    expect($router->fresh()->trashed())->toBeFalse();
    Process::assertNothingRan();
});

it('will not delete a router that customers are bound to', function () {
    $router = Nas::factory()->create();
    Account::factory()->create(['nas_id' => $router->id]);

    Livewire::test('pages::network.routers')
        ->call('delete', $router->id)
        ->assertDispatched('toast', variant: 'danger');

    expect($router->fresh()->trashed())->toBeFalse();
});

it('deletes and restores a router, restarting FreeRADIUS each time', function () {
    $router = Nas::factory()->create();

    Livewire::test('pages::network.routers')->call('delete', $router->id);
    expect($router->fresh()->trashed())->toBeTrue();

    Livewire::test('pages::network.routers')->call('restore', $router->id);
    expect($router->fresh()->trashed())->toBeFalse();

    Process::assertRanTimes(RESTART, 2);
});

it('shows whether each router has sent a request since it was last saved', function () {
    Nas::factory()->create(['shortname' => 'talking', 'nasname' => '10.0.0.1', 'updated_at' => now()->subHour()]);
    Nas::factory()->create(['shortname' => 'silent', 'nasname' => '10.0.0.2', 'updated_at' => now()->subHour()]);
    DB::table('radpostauth')->insert([
        ['username' => 'alice', 'reply' => 'Access-Accept', 'nasipaddress' => '10.0.0.1', 'authdate' => now()->subMinutes(5)],
        ['username' => 'bob', 'reply' => 'Access-Accept', 'nasipaddress' => '10.0.0.2', 'authdate' => now()->subDay()],
    ]);

    Livewire::test('pages::network.routers')
        ->assertSeeInOrder(['silent', 'No request received since the last save', 'talking', '5 minutes ago']);
});

it('does not count dropped requests as heard and says they are being dropped', function () {
    Nas::factory()->create(['shortname' => 'dropping', 'nasname' => '10.0.0.3', 'updated_at' => now()->subHour()]);
    DB::table('radpostauth')->insert([
        'username' => 'alice', 'reply' => '0', 'nasipaddress' => '10.0.0.3', 'authdate' => now()->subMinutes(2),
        'reply_msg' => 'Dropped: no Message-Authenticator (this router must send it)',
    ]);

    Livewire::test('pages::network.routers')
        ->assertSee('No request received since the last save')
        ->assertSee('Requests are being dropped: no Message-Authenticator. Check the RouterOS version.')
        ->assertDontSee('2 minutes ago');
});

it('adds an accel-ppp router without a RouterOS version, Message-Authenticator from the switch', function () {
    addRouter(['type' => 'accel-ppp', 'routeros_version' => '', 'require_message_auth' => true])->assertHasNoErrors();

    $router = Nas::query()->sole();
    expect($router->type)->toBe('accel-ppp')
        ->and($router->routeros_version)->toBeNull()
        ->and($router->require_message_auth)->toBeTrue();
    Process::assertRan(RESTART);
});

it('leaves Message-Authenticator off for a VyOS router when the switch is off', function () {
    addRouter(['type' => 'vyos', 'require_message_auth' => false])->assertHasNoErrors();

    expect(Nas::query()->sole()->require_message_auth)->toBeFalse();
});

it('refuses # in the secret of an accel-ppp or VyOS router, which the router reads as a comment', function (string $type) {
    addRouter(['type' => $type, 'secret' => 'Secret#12345'])
        ->assertHasErrors(['secret'])
        ->assertSee('accel-ppp and VyOS read # as the start of a comment. Use another symbol.');

    expect(Nas::query()->count())->toBe(0);
})->with(['accel-ppp', 'vyos']);

it('still takes # in the secret of a MikroTik router', function () {
    addRouter(['secret' => 'Secret#12345'])->assertHasNoErrors();

    expect(Nas::query()->sole()->secret)->toBe('Secret#12345');
});

it('still asks a MikroTik router for its RouterOS version, and refuses unknown types', function () {
    addRouter(['routeros_version' => ''])->assertHasErrors(['routeros_version']);
    addRouter(['type' => 'cisco'])->assertHasErrors(['type']);
});

it("changes a router's type without restarting FreeRADIUS", function () {
    $router = Nas::factory()->create(['secret' => 'Secret12345']);

    Livewire::test('pages::network.routers')->call('edit', $router->id)
        ->set('type', 'vyos')->set('require_message_auth', true)->call('save')->assertHasNoErrors();
    expect($router->fresh())->type->toBe('vyos')->routeros_version->toBeNull();

    Livewire::test('pages::network.routers')->call('edit', $router->id)
        ->set('type', 'mikrotik')->set('routeros_version', '')->call('save')->assertHasErrors(['routeros_version']);
    Process::assertNotRan(RESTART);
});

it("shows each router's type and its own fix for dropped requests", function () {
    Nas::factory()->create(['shortname' => 'mt', 'routeros_version' => '7.23.7']);
    Nas::factory()->vyos()->create(['shortname' => 'vy', 'nasname' => '10.0.0.3', 'updated_at' => now()->subHour()]);
    DB::table('radpostauth')->insert([
        'username' => 'alice', 'reply' => '0', 'nasipaddress' => '10.0.0.3', 'authdate' => now()->subMinutes(2),
        'reply_msg' => 'Dropped: no Message-Authenticator (this router must send it)',
    ]);

    Livewire::test('pages::network.routers')
        ->assertSee('MikroTik 7.23.7')
        ->assertSee('VyOS')
        ->assertSee('Add this on the NAS: set service pppoe-server authentication radius message-authenticator include-access-request')
        ->assertDontSee('Check the RouterOS version.')
        ->assertDontSee('The MikroTik routers (NAS)');
});

it('fills in a generated secret', function () {
    Livewire::test('pages::network.routers')
        ->call('create')
        ->call('generateSecret')
        ->assertSet('secret', fn (string $secret) => preg_match('/^[A-Za-z0-9]{24}$/', $secret) === 1);
});

it('links the Network menu to the routers', function () {
    $this->get(route('dashboard'))->assertSee(route('routers.index'));
});

it('shows a Setup button only on live accel-ppp and VyOS routers', function () {
    $mikrotik = Nas::factory()->create();
    $vyos = Nas::factory()->vyos()->create();
    $deleted = Nas::factory()->accelPpp()->create();
    $deleted->delete();

    Livewire::test('pages::network.routers')
        ->assertSeeHtml('wire:click="openSetup('.$vyos->id.')"')
        ->assertDontSeeHtml('wire:click="openSetup('.$mikrotik->id.')"')
        ->assertDontSeeHtml('wire:click="openSetup('.$deleted->id.')"');
});

it('prints the accel-ppp config for the router with the pool names filled in', function () {
    AppSetting::put(FirstRunSetup::RADIUS_IP, '10.0.0.10');
    $pool = Pool::factory()->create(['name' => 'pppoe_pool']);
    AppSetting::put('default_pool_ppp', (string) $pool->id);
    $this->seed(RadiusSettingSeeder::class);
    RadiusSetting::current()->update(['disabled_users_pool' => 'disabled_pool']);
    $router = Nas::factory()->accelPpp()->create(['shortname' => 'accel-1', 'nasname' => '10.0.0.2', 'secret' => 'Secret12345']);

    Livewire::test('pages::network.routers')->call('openSetup', $router->id)
        ->assertSet('pool_name', 'pppoe_pool')->assertSet('disabled_pool_name', 'disabled_pool')
        ->set('pool_range', '10.10.0.0/22')->set('disabled_range', '172.16.250.0/24')
        ->set('pppoe_interface', 'ens19')->set('internet_interface', 'ens18')
        ->assertSee('dae-server=10.0.0.2:3799,Secret12345')
        ->assertSee('10.10.0.2-255,name=pppoe_pool');

    expect(Pool::query()->count())->toBe(1);
    Process::assertNothingRan();
});

it('holds the config back, with the reason, while the pools would clash on the NAS', function (array $fields, string $reason) {
    $router = Nas::factory()->accelPpp()->create(['shortname' => 'accel-1', 'nasname' => '10.0.0.2', 'secret' => 'Secret12345']);
    $page = Livewire::test('pages::network.routers')->call('openSetup', $router->id);

    foreach ($fields + ['pool_name' => 'pppoe_pool', 'pool_range' => '10.10.0.0/22', 'disabled_pool_name' => 'disabled_pool',
        'disabled_range' => '172.16.250.0/24', 'pppoe_interface' => 'ens19', 'internet_interface' => 'ens18'] as $field => $value) {
        $page->set($field, $value);
    }

    $page->assertSee($reason)->assertDontSee('dae-server=');
})->with([
    'overlapping pools' => [['disabled_range' => '10.10.3.0/24'], "The disabled pool cannot share addresses with the customers' pool."],
    'NAS address in the disabled pool' => [['gateway' => '172.16.250.9'], 'The NAS address cannot be one the pools hand out.'],
    'one name for both pools' => [['disabled_pool_name' => 'pppoe_pool'], 'The two pools need different names.'],
    'a customers\' pool over a /16' => [['pool_range' => '10.0.0.0/15'], "The customers' pool can be at most a /16 (65,536 addresses) on accel-ppp and VyOS."],
    'a customers\' range of 65,537 addresses' => [['pool_range' => '10.0.0.0-10.1.0.0', 'gateway' => '10.255.255.1'], "The customers' pool can be at most a /16 (65,536 addresses) on accel-ppp and VyOS."],
    'a disabled pool over a /16' => [['disabled_range' => '100.64.0.0/15'], 'The disabled pool can be at most a /16 (65,536 addresses) on accel-ppp and VyOS.'],
]);

it('prints the config for a pool of exactly a /16', function () {
    $router = Nas::factory()->accelPpp()->create(['shortname' => 'accel-1', 'nasname' => '10.0.0.2', 'secret' => 'Secret12345']);

    Livewire::test('pages::network.routers')->call('openSetup', $router->id)
        ->set('pool_name', 'pppoe_pool')->set('pool_range', '10.0.0.0/16')
        ->set('disabled_pool_name', 'disabled_pool')->set('disabled_range', '100.64.0.0/16')
        ->set('pppoe_interface', 'ens19')->set('internet_interface', 'ens18')
        ->assertSee('dae-server=')->assertSee('10.0.255.0-254,name=pppoe_pool');
});

it('lists every missing field even when two labels translate alike', function () {
    app('translator')->addLines(["*.customers' pool" => 'Pool', '*.disabled pool' => 'Pool'], 'en');
    $router = Nas::factory()->accelPpp()->create(['secret' => 'Secret12345']);

    $page = Livewire::test('pages::network.routers')->call('openSetup', $router->id);

    expect(array_count_values($page->instance()->setupMissing)['Pool'] ?? 0)->toBe(2);
});

it("looks the Setup dialog's NAS up once per request", function () {
    $router = Nas::factory()->accelPpp()->create(['secret' => 'Secret12345']);
    $page = Livewire::test('pages::network.routers')->call('openSetup', $router->id)
        ->set('disabled_pool_name', 'disabled_pool')->set('pool_range', '10.10.0.0/22')->set('disabled_range', '172.16.250.0/24')
        ->set('pppoe_interface', 'ens19');

    DB::enableQueryLog();
    $page->set('internet_interface', 'ens18')->assertSee('dae-server=');
    $lookups = collect(DB::getQueryLog())->filter(fn (array $query): bool => preg_match('/from `nas` where `nas`.`id` = \?/', $query['query']) === 1);
    DB::disableQueryLog();

    expect($lookups)->toHaveCount(1);
});

it('shows no config once the NAS is deleted elsewhere', function () {
    $router = Nas::factory()->accelPpp()->create(['secret' => 'Secret12345']);
    $page = Livewire::test('pages::network.routers')->call('openSetup', $router->id);

    $router->delete();

    $page->set('pool_range', '10.10.0.0/22')->assertSee('Save the NAS first to see its config.')->assertDontSee('Secret12345');
});

it('prints the VyOS RADIUS and PPPoE commands for a VyOS router', function () {
    AppSetting::put(FirstRunSetup::RADIUS_IP, '10.0.0.10');
    $this->seed(RadiusSettingSeeder::class);
    RadiusSetting::current()->update(['disabled_users_pool' => 'disabled_pool']);
    $router = Nas::factory()->vyos()->create(['shortname' => 'vyos-1', 'nasname' => '10.0.0.3', 'secret' => 'Secret12345']);

    Livewire::test('pages::network.routers')->call('openSetup', $router->id)
        ->assertSet('pool_name', 'pppoe_pool')
        ->assertSee('set service pppoe-server authentication radius server 10.0.0.10 key')
        ->set('pool_range', '10.10.0.0/22')->set('disabled_range', '172.16.250.0/24')
        ->set('pppoe_interface', 'eth1.103')->set('internet_interface', 'eth0')
        ->assertSee("set service pppoe-server session-control 'disable'")
        ->assertDontSee('/etc/accel-ppp.conf');

    Process::assertNothingRan();
});

it('keeps the Setup dialog from staff who may not edit routers', function () {
    $router = Nas::factory()->vyos()->create();
    $this->actingAs(staffHolding(Permission::ViewNetwork));

    Livewire::test('pages::network.routers')->call('openSetup', $router->id)->assertForbidden();
});

it('has no Setup dialog for MikroTik routers', function () {
    Livewire::test('pages::network.routers')->call('openSetup', Nas::factory()->create()->id)->assertNotFound();
});

it('turns Message-Authenticator on when an old MikroTik NAS becomes VyOS', function () {
    $router = Nas::factory()->create(['secret' => 'Secret12345', 'routeros_version' => '6.49.17', 'require_message_auth' => false]);

    Livewire::test('pages::network.routers')->call('edit', $router->id)
        ->assertSet('require_message_auth', false)
        ->set('type', 'vyos')->assertSet('require_message_auth', true)
        ->assertSee('Tested with VyOS 2026.11')
        ->call('save')->assertHasNoErrors();

    expect($router->fresh())->type->toBe('vyos')->require_message_auth->toBeTrue();
});

it('leaves the Message-Authenticator switch as set when a NAS moves between accel-ppp and VyOS', function () {
    $router = Nas::factory()->create(['secret' => 'Secret12345', 'type' => 'accel-ppp', 'routeros_version' => null, 'require_message_auth' => false]);

    Livewire::test('pages::network.routers')->call('edit', $router->id)
        ->set('type', 'vyos')->assertSet('require_message_auth', false);
});

it('takes Message-Authenticator from the RouterOS version again when the NAS goes back to MikroTik', function () {
    $router = Nas::factory()->create(['secret' => 'Secret12345', 'type' => 'vyos', 'routeros_version' => null, 'require_message_auth' => true]);

    Livewire::test('pages::network.routers')->call('edit', $router->id)
        ->set('type', 'mikrotik')->set('routeros_version', '6.49.17')
        ->call('save')->assertHasNoErrors();

    expect($router->fresh())->type->toBe('mikrotik')->require_message_auth->toBeFalse();
});

it('says what pasting the config does to a running NAS', function (string $state, array $notes, string $otherNote) {
    $router = Nas::factory()->{$state}()->create(['shortname' => 'nas-1', 'nasname' => '10.0.0.2', 'secret' => 'Secret12345']);
    $page = Livewire::test('pages::network.routers')->call('openSetup', $router->id)
        ->set('disabled_pool_name', 'disabled_pool')->set('pool_range', '10.10.0.0/22')->set('disabled_range', '172.16.250.0/24')
        ->set('pppoe_interface', 'eth1')->set('internet_interface', 'eth0');

    foreach ($notes as $note) {
        $page->assertSee($note);
    }

    $page->assertDontSee($otherNote);
})->with([
    'accel-ppp' => ['accelPpp', ['The last command restarts accel-ppp, which drops the customers online on this NAS. Their routers dial again.'],
        'A commit that changes the PPPoE server restarts it'],
    'VyOS' => ['vyos', [
        'A commit that changes the PPPoE server restarts it, which drops the customers online on this NAS. Their routers dial again.',
        "These commands use NAT source rules 100 to 102 and destination rule 100. If the NAS already has other rules with those numbers (not ISPGrid's own from an earlier paste), change the numbers before pasting.",
        'On a new NAS the delete lines print "Nothing to delete". That is expected.',
    ], 'The last command restarts accel-ppp'],
]);

it('warns that pasting the VyOS RADIUS lines restarts the PPPoE server', function (string $state, bool $warns) {
    $router = Nas::factory()->{$state}()->create(['shortname' => 'nas-1', 'nasname' => '10.0.0.2', 'secret' => 'Secret12345']);
    $warning = 'These lines belong to the PPPoE server: pasting a change restarts it, which drops the customers online on this NAS. Their routers dial again.';

    $page = Livewire::test('pages::network.routers')->call('openSetup', $router->id);

    $warns ? $page->assertSeeInOrder(['set service pppoe-server authentication', $warning]) : $page->assertDontSee($warning);
})->with([
    'VyOS, before any pool is typed' => ['vyos', true],
    'accel-ppp, which has no RADIUS block' => ['accelPpp', false],
]);

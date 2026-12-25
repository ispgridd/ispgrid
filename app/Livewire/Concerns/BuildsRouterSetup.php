<?php

namespace App\Livewire\Concerns;

use App\Enums\NasType;
use App\Models\Nas;
use App\Support\IpAddress;
use App\Support\Ipv4Block;
use App\Support\Setup\AccelPppConfig;
use App\Support\Setup\FirstRunSetup;
use App\Support\Setup\RouterCommands;
use App\Support\Setup\RouterSetup;
use App\Support\Setup\VyosCommands;
use Closure;
use Livewire\Attributes\Computed;

/**
 * The pool and interface fields a NAS's PPPoE setup needs, and the accel-ppp and VyOS config built from them: shared
 * by the setup page's Pools step and the NAS page's Setup dialog, so both print the same lines.
 */
trait BuildsRouterSetup
{
    /** The name and range rule pools share with the NAS (letters, digits and . _ -). */
    protected const POOL_NAME = '/^[A-Za-z0-9_.-]+$/D';

    /** An interface name the commands can take without quotes. */
    protected const INTERFACE_NAME = '/^[A-Za-z0-9_.-]{1,64}$/D';

    public string $pool_name = 'pppoe_pool';

    public string $pool_range = '';

    public string $disabled_pool_name = '';

    public string $disabled_range = '';

    public string $gateway = '';

    public string $pppoe_interface = '';

    /** The NAS's interface towards the internet, for NAT and MSS clamping on accel-ppp and VyOS. */
    public string $internet_interface = '';

    /**
     * The saved NAS the config is for, or null while there is none.
     */
    abstract protected function setupRouter(): ?Nas;

    /**
     * The address routers send RADIUS to, or a placeholder when the installer did not save it.
     */
    #[Computed]
    public function radiusIp(): string
    {
        return FirstRunSetup::radiusIp() ?? 'ISPGRID-SERVER-IP';
    }

    #[Computed]
    public function poolBlock(): ?Ipv4Block
    {
        return Ipv4Block::parse($this->pool_range);
    }

    #[Computed]
    public function disabledBlock(): ?Ipv4Block
    {
        return Ipv4Block::parse($this->disabled_range);
    }

    #[Computed]
    public function localAddress(): ?string
    {
        return $this->poolBlock === null ? null : RouterCommands::localAddress($this->poolBlock);
    }

    /**
     * The NAS's own address on every PPPoE link: the one typed, else the address a subnet leaves for it. Null while
     * there is none, or when the customers' pool would hand it out too.
     */
    #[Computed]
    public function pppoeGateway(): ?string
    {
        $gateway = trim($this->gateway) === '' ? $this->localAddress : IpAddress::normalize($this->gateway);

        if ($gateway === null || filter_var($gateway, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            return null;
        }

        return $this->poolBlock !== null && RouterCommands::handsOut($this->poolBlock, $gateway) ? null : $gateway;
    }

    /**
     * Everything the accel-ppp and VyOS builders need, once the NAS is saved as one of those types and every field
     * they print is valid.
     */
    #[Computed]
    public function routerSetup(): ?RouterSetup
    {
        $router = $this->setupRouter();

        if ($router === null || ! $router->kind()->printsPppoeConfig() || $this->setupMissing !== [] || $this->setupProblems !== []) {
            return null;
        }

        return new RouterSetup(
            router: $router,
            radiusIp: $this->radiusIp,
            poolName: trim($this->pool_name),
            pool: $this->poolBlock,
            disabledPoolName: trim($this->disabled_pool_name),
            disabled: $this->disabledBlock,
            gateway: $this->pppoeGateway,
            pppoeInterface: trim($this->pppoe_interface),
            internetInterface: trim($this->internet_interface),
        );
    }

    /**
     * The fields the accel-ppp and VyOS config still waits for, by label: empty once every one is valid.
     *
     * @return list<string>
     */
    #[Computed]
    public function setupMissing(): array
    {
        return array_keys(array_filter([
            __('customers\' pool') => $this->poolBlock === null || preg_match(self::POOL_NAME, trim($this->pool_name)) !== 1,
            __('disabled pool') => $this->disabledBlock === null || preg_match(self::POOL_NAME, trim($this->disabled_pool_name)) !== 1,
            __('NAS address for PPPoE') => $this->pppoeGateway === null,
            __('customers\' port') => preg_match(self::INTERFACE_NAME, trim($this->pppoe_interface)) !== 1,
            __('internet port') => preg_match(self::INTERFACE_NAME, trim($this->internet_interface)) !== 1,
        ]));
    }

    /**
     * Why the pools as typed would clash on the NAS (as the setup page's Save refuses them), so the config waits:
     * empty once they don't.
     *
     * @return list<string>
     */
    #[Computed]
    public function setupProblems(): array
    {
        $problems = [];

        if ($this->poolBlock !== null && $this->disabledBlock !== null && $this->poolBlock->overlaps($this->disabledBlock)) {
            $problems[] = __('The disabled pool cannot share addresses with the customers\' pool.');
        }

        if ($this->pppoeGateway !== null && $this->disabledBlock !== null && RouterCommands::handsOut($this->disabledBlock, $this->pppoeGateway)) {
            $problems[] = __('The NAS address cannot be one the pools hand out.');
        }

        if (trim($this->pool_name) !== '' && trim($this->pool_name) === trim($this->disabled_pool_name)) {
            $problems[] = __('The two pools need different names.');
        }

        return $problems;
    }

    /**
     * What to type or change before the config shows, or null once it does.
     */
    #[Computed]
    public function setupHint(): ?string
    {
        if ($this->routerSetup !== null) {
            return null;
        }

        if ($this->setupRouter() === null) {
            return __('Save the NAS first to see its config.');
        }

        if ($this->setupMissing !== []) {
            return __('Fill in these to see the config: :fields.', ['fields' => implode(', ', $this->setupMissing)]);
        }

        return implode(' ', $this->setupProblems);
    }

    #[Computed]
    public function accelConfig(): ?string
    {
        return $this->routerSetup?->router->kind() === NasType::AccelPpp ? AccelPppConfig::file($this->routerSetup) : null;
    }

    #[Computed]
    public function accelNftables(): ?string
    {
        return $this->routerSetup?->router->kind() === NasType::AccelPpp ? AccelPppConfig::nftables($this->routerSetup) : null;
    }

    /**
     * @return list<string>
     */
    #[Computed]
    public function accelHostCommands(): array
    {
        return AccelPppConfig::hostCommands();
    }

    /**
     * @return list<string>
     */
    #[Computed]
    public function vyosPppoeCommands(): array
    {
        return $this->routerSetup?->router->kind() === NasType::Vyos ? VyosCommands::pppoe($this->routerSetup) : [];
    }

    /**
     * The RADIUS block for a saved VyOS NAS; it needs no pool fields.
     *
     * @return list<string>
     */
    #[Computed]
    public function vyosRadiusCommands(): array
    {
        $router = $this->setupRouter();

        return $router?->kind() === NasType::Vyos ? VyosCommands::radius($router, $this->radiusIp) : [];
    }

    /**
     * The NAS's PPPoE address must stay out of both pools, or the NAS hands it to a customer too.
     */
    protected function gatewayRule(string $attribute, mixed $value, Closure $fail): void
    {
        $ip = is_string($value) ? (IpAddress::normalize($value) ?? $value) : '';

        foreach ([$this->poolBlock, $this->disabledBlock] as $block) {
            if ($block !== null && RouterCommands::handsOut($block, $ip)) {
                $fail(__('The NAS address cannot be one the pools hand out.'));

                return;
            }
        }
    }

    protected function rangeRule(string $attribute, mixed $value, Closure $fail): void
    {
        if (Ipv4Block::parse(is_string($value) ? $value : '') === null) {
            $fail(__('Enter a subnet like 10.10.0.0/22 or a range like 10.10.0.2-10.10.3.254.'));
        }
    }
}

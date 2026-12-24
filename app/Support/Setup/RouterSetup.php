<?php

namespace App\Support\Setup;

use App\Models\Nas;
use App\Support\Ipv4Block;

/**
 * Everything the accel-ppp and VyOS builders need for one NAS: the saved router (name, address, secret,
 * Message-Authenticator) and the pool and interface fields typed on the setup page or in the Setup dialog.
 */
final readonly class RouterSetup
{
    public function __construct(
        public Nas $router,
        public string $radiusIp,
        public bool $sameLan,
        public string $poolName,
        public Ipv4Block $pool,
        public string $disabledPoolName,
        public Ipv4Block $disabled,
        public string $gateway,
        public string $pppoeInterface,
        public string $internetInterface,
    ) {}
}

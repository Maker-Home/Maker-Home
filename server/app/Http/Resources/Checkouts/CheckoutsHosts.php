<?php

declare(strict_types=1);

namespace App\Http\Resources\Checkouts;

use App\Contracts\Capabilities\PaymentCheckoutHosts;

/**
 * The outside hosts a checkout page must allow for a payment plugin, by the directive of the page's
 * content policy each is for (docs/design.md SEC-18; decision 23 of the plan). A page that shows the
 * plugin's fields allows these and no other host.
 */
final readonly class CheckoutsHosts
{
    /**
     * @param  list<string>  $script  The hosts scripts are loaded from.
     * @param  list<string>  $frame  The hosts frames are loaded from.
     * @param  list<string>  $connect  The hosts the page's scripts connect to.
     * @param  list<string>  $image  The hosts images are loaded from.
     * @param  list<string>  $style  The hosts stylesheets are loaded from.
     * @param  list<string>  $font  The hosts fonts are loaded from.
     */
    public function __construct(
        public array $script,
        public array $frame,
        public array $connect,
        public array $image,
        public array $style,
        public array $font,
    ) {}

    /**
     * The answer for a plugin's hosts.
     *
     * @param  PaymentCheckoutHosts  $hosts  The hosts.
     */
    public static function of(PaymentCheckoutHosts $hosts): self
    {
        return new self($hosts->scriptHosts, $hosts->frameHosts, $hosts->connectHosts, $hosts->imageHosts, $hosts->styleHosts, $hosts->fontHosts);
    }
}

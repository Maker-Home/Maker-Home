<?php

declare(strict_types=1);

namespace App\Http\Resources\Checkouts;

use App\Contracts\Capabilities\PaymentPresentation;
use App\Enums\Integrations\PaymentPresentationType;

/**
 * How a checkout is shown (docs/design.md PAY-2, SEC-18, section 8.2; decision 23 of the plan): the
 * plugin's own fields, mounted on a page of the frontend's that loads the plugin's script
 * (readPaymentPluginCheckoutScript) and the outside scripts here, under a policy that allows these hosts;
 * or the address of the payment company's own page, which brings the payer back to the checkout's return
 * or cancel address. No card reaches the system either way (PAY-1).
 */
final readonly class CheckoutsPresentation
{
    /**
     * @param  PaymentPresentationType  $type  The plugin's own fields, or its company's page.
     * @param  list<CheckoutsOutsideScript>  $scripts  The outside scripts the page loads; none for a redirect.
     * @param  CheckoutsHosts  $hosts  The hosts the page must allow; none for a redirect.
     * @param  array<string, string|int|bool|null>  $settings  What the plugin's own script is given to mount its fields, passed to it unread; none for a redirect. It holds no secret.
     * @param  ?string  $address  Where the payer is sent; null for fields.
     */
    public function __construct(
        public PaymentPresentationType $type,
        public array $scripts,
        public CheckoutsHosts $hosts,
        public array $settings,
        public ?string $address,
    ) {}

    /**
     * The answer for a plugin's presentation.
     *
     * @param  PaymentPresentation  $presentation  The presentation.
     */
    public static function of(PaymentPresentation $presentation): self
    {
        return new self(
            $presentation->type,
            array_map(static fn (string $script): CheckoutsOutsideScript => new CheckoutsOutsideScript($script, $presentation->integrity[$script] ?? null), $presentation->scripts),
            CheckoutsHosts::of($presentation->hosts),
            $presentation->settings,
            $presentation->address,
        );
    }
}

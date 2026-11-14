<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Integrations\PaymentPresentationKind;
use App\Support\Integrations\PaymentCardDigits;
use App\Support\Integrations\PaymentFields;

/**
 * How a checkout shows a payment provider's way to pay (docs/design.md section 8.2, PAY-2, SEC-18): one
 * of two kinds. `fields`: the outside scripts the page loads, the hosts it must allow under each
 * directive, and a settings object for the provider's own small script, which mounts the fields and
 * hands back what the payer's entry gave; the settings hold no secret, since the page reads them. A
 * `redirect`: the address the payer is sent to, which brings them back to the checkout's return or
 * cancel address. Either way no card reaches the system (PAY-1).
 */
final readonly class PaymentPresentation
{
    /** The most outside scripts a page loads for one checkout. */
    public const int MAX_SCRIPTS = 5;

    /**
     * @param  PaymentPresentationKind  $kind  Which kind it is.
     * @param  list<string>  $scripts  The outside scripts the page loads, each an HTTPS address on one of the script hosts; fields only.
     * @param  PaymentCheckoutHosts  $hosts  The hosts the page must allow; none for a redirect.
     * @param  array<string, string|int|float|bool|null>  $settings  What the provider's own script is given; fields only.
     * @param  ?string  $address  Where the payer is sent; a redirect only.
     *
     * @throws ProviderNonsense When it does not hold what its kind needs, or holds what it must not.
     */
    private function __construct(
        public PaymentPresentationKind $kind,
        public array $scripts,
        public PaymentCheckoutHosts $hosts,
        public array $settings,
        public ?string $address,
    ) {
        if ($kind === PaymentPresentationKind::Redirect) {
            if ($address === null || ! PaymentFields::isAddress($address)) {
                throw new ProviderNonsense('A redirect sends the payer to an absolute HTTPS address.');
            }

            return;
        }
        if (count($scripts) > self::MAX_SCRIPTS) {
            throw new ProviderNonsense('A checkout loads at most '.self::MAX_SCRIPTS.' outside scripts.');
        }
        foreach ($scripts as $script) {
            $host = parse_url($script, PHP_URL_HOST);
            if (! PaymentFields::isAddress($script) || ! is_string($host) || ! PaymentCheckoutHosts::allows(strtolower($host), $hosts->scriptHosts)) {
                throw new ProviderNonsense('Each outside script is an HTTPS address on one of the script hosts it names.');
            }
        }
        if (PaymentCardDigits::anyHoldsCardNumber($settings)) {
            throw new ProviderNonsense('The settings of a checkout hold no card number.');
        }
    }

    /**
     * The provider's own fields, mounted on the checkout page.
     *
     * @param  list<string>  $scripts  The outside scripts the page loads.
     * @param  PaymentCheckoutHosts  $hosts  The hosts the page must allow.
     * @param  array<string, string|int|float|bool|null>  $settings  What the provider's own script is given: no secret.
     *
     * @throws ProviderNonsense As the constructor.
     */
    public static function fields(array $scripts, PaymentCheckoutHosts $hosts, array $settings = []): self
    {
        return new self(PaymentPresentationKind::Fields, $scripts, $hosts, $settings, null);
    }

    /**
     * The provider's own page, which the payer is sent to.
     *
     * @param  string  $address  Where the payer is sent.
     *
     * @throws ProviderNonsense As the constructor.
     */
    public static function redirect(string $address): self
    {
        return new self(PaymentPresentationKind::Redirect, [], new PaymentCheckoutHosts, [], $address);
    }
}

<?php

declare(strict_types=1);

namespace App\Http\Controllers\Hardware\Tablet;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Http\Controllers\Hardware\HardwareScreen;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;

/**
 * The screen Sign an agreement on the hardware's page, for any piece whose record names it as its layout
 * (docs/design.md HW-9, HW-12, HW-14): the entrance station's own page, as a check-in tablet that is not
 * pointed at a class shows it ({@see ShowTablet}), so a wall display's browser shows it too.
 */
final readonly class SignAgreementScreen implements HardwareScreen
{
    /**
     * @param  UrlGenerator  $urls  The station's page.
     */
    public function __construct(private UrlGenerator $urls) {}

    /**
     * The station's page.
     *
     * @param  ApiClient  $api  The hardware's client.
     * @param  ?int  $pace  The hardware's pace in seconds.
     * @param  ?Refusal  $unread  The refusal of the hardware's read of itself, if it was refused.
     */
    #[\Override]
    public function draw(ApiClient $api, ?int $pace, ?Refusal $unread): RedirectResponse
    {
        return new RedirectResponse($this->urls->route('hardware.tablet'), 303);
    }
}

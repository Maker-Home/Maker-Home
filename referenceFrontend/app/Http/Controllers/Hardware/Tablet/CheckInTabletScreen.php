<?php

declare(strict_types=1);

namespace App\Http\Controllers\Hardware\Tablet;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Http\Controllers\Hardware\HardwareScreen;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;

/**
 * The screen of a check-in tablet on the hardware's page (docs/design.md HW-11, HW-13): its own pages,
 * "Sign an agreement" where it is not pointed at a class ({@see ShowTablet}), which leads on to the class
 * it is pointed at ({@see ShowTabletSession}). Each state has an address of its own, so that the read again of one, which
 * is answered with the other's address once the pointing changes, loads that page whole.
 */
final readonly class CheckInTabletScreen implements HardwareScreen
{
    /**
     * @param  UrlGenerator  $urls  The tablet's page.
     */
    public function __construct(private UrlGenerator $urls) {}

    /**
     * The tablet's page.
     *
     * @param  ApiClient  $api  The hardware's client, which the tablet's page uses again.
     * @param  ?int  $pace  The hardware's pace in seconds.
     * @param  ?Refusal  $unread  The refusal of the hardware's read of itself, if it was refused.
     */
    #[\Override]
    public function draw(ApiClient $api, ?int $pace, ?Refusal $unread): RedirectResponse
    {
        return new RedirectResponse($this->urls->route('hardware.tablet'), 303);
    }
}

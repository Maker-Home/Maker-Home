<?php

declare(strict_types=1);

namespace App\Http\Controllers\Hardware\Tablet;

use App\ApiClient\Refusal;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Support\Hardware\TabletState;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;

/**
 * `GET /hardware/tablet`: a check-in tablet that is not pointed at a class (docs/design.md HW-11, HW-7):
 * "This tablet is not pointed at a class." and how it is pointed, full screen with no menu and nothing a
 * touch could follow, and nothing of anyone. Where the tablet's read of itself says it is pointed, it
 * goes to that class's screen ({@see ShowTabletClass}). The line under the words reads the page again
 * every half of the tablet's pace as the server answers it, which is the tablet's heartbeat, so the
 * tablet leaves for the class as soon as an instructor points it. A read that is refused is said in the
 * server's words in that line; one that is not answered for {@see ShowTabletClass::STALE_SECONDS} says
 * check-in is not working.
 */
final readonly class ShowTablet
{
    /**
     * @param  TabletState  $state  The tablet's key and its read of itself.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  UrlGenerator  $urls  The class's screen.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private TabletState $state,
        private RefusalsForPeople $refusals,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     */
    public function __invoke(): Response|RedirectResponse
    {
        $api = $this->state->client();
        if ($api === null) {
            return $this->state->setUp();
        }
        $current = $this->state->read($api);
        if ($current instanceof RedirectResponse) {
            return $current;
        }
        if (! $current instanceof Refusal && $current->hardware?->pointedAt !== null) {
            return new RedirectResponse($this->urls->route('hardware.tablet.class', ['eventId' => $current->hardware->pointedAt->eventId]), 303);
        }

        return new Response($this->views->make('hardware.tablet.idle', [
            'refusal' => $current instanceof Refusal ? $this->refusals->forPerson($current, 'readCurrentIntegrationKey') : null,
            'readAgain' => ShowTabletClass::readAgain($current instanceof Refusal ? $this->state->pace() : $current->heartbeatIntervalSeconds),
            'siteName' => (new OrganizationTime($api))->name(),
        ])->render());
    }
}

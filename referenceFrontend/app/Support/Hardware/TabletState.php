<?php

declare(strict_types=1);

namespace App\Support\Hardware;

use App\ApiClient\ApiClient;
use App\ApiClient\CurrentIntegrationKey;
use App\ApiClient\HardwareType;
use App\ApiClient\Refusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;

/**
 * A check-in tablet's own state, for its pages (docs/design.md HW-11, HW-13, HW-7): the hardware's
 * client, with the key this browser keeps, and the hardware's read of itself, which is also its
 * heartbeat. A browser with no key goes to the set-up page, and so does one whose key the server no
 * longer takes, which is forgotten. A browser set up as another type of hardware goes to the hardware's
 * page, which draws that type's screen. What the read answers of the name, the type and the pace is
 * noted beside the key, as the hardware's page notes it.
 */
final readonly class TabletState
{
    /**
     * @param  HardwareKeys  $keys  The key this browser keeps.
     * @param  HardwareApi  $hardware  The hardware's own client.
     * @param  UrlGenerator  $urls  The set-up page and the hardware's page.
     */
    public function __construct(
        private HardwareKeys $keys,
        private HardwareApi $hardware,
        private UrlGenerator $urls,
    ) {}

    /**
     * The client whose every call is the tablet's.
     *
     * @return ?ApiClient Null where this browser keeps no key.
     */
    public function client(): ?ApiClient
    {
        $key = $this->keys->key();

        return $key === null ? null : $this->hardware->client($key);
    }

    /**
     * The tablet's read of itself.
     *
     * @param  ApiClient  $api  The tablet's client.
     * @return CurrentIntegrationKey|Refusal|RedirectResponse The read, with a tablet's hardware; the refusal of a read that
     *                                                        failed; or the way to the set-up page or the hardware's page.
     */
    public function read(ApiClient $api): CurrentIntegrationKey|Refusal|RedirectResponse
    {
        $current = $api->readCurrentIntegrationKey();
        if ($current instanceof Refusal) {
            return $this->hardware->forgetsOn($current) ? $this->setUp() : $current;
        }
        $hardware = $current->hardware;
        if ($hardware === null || $hardware->type !== HardwareType::CheckInTablet) {
            return new RedirectResponse($this->urls->route('hardware.show'), 303);
        }
        $this->keys->note($hardware->name, HardwareType::CheckInTablet->value, $current->heartbeatIntervalSeconds);

        return $current;
    }

    /**
     * The tablet's pace, in seconds, as the server last answered it.
     *
     * @return ?int Null where it gave none.
     */
    public function pace(): ?int
    {
        return $this->keys->pace();
    }

    /**
     * Where a call answered `noCredential` leads, the key forgotten: the set-up page.
     *
     * @param  Refusal  $refusal  The call's refusal.
     * @return ?RedirectResponse Null for any other refusal.
     */
    public function forgottenOn(Refusal $refusal): ?RedirectResponse
    {
        return $this->hardware->forgetsOn($refusal) ? $this->setUp() : null;
    }

    /**
     * The set-up page.
     */
    public function setUp(): RedirectResponse
    {
        return new RedirectResponse($this->urls->route('hardware.setUp'), 303);
    }
}

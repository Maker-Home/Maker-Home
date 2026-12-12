<?php

declare(strict_types=1);

namespace App\Http\Controllers\Hardware\Tablet;

use App\Enums\PageReason;
use App\Support\Admin\RespondsWith;
use App\Support\Hardware\TabletSigning;
use App\Support\Hardware\TabletState;
use Illuminate\Http\Response;

/**
 * `POST /hardware/sign/{signatureRequestId}/hidden`: the signing page at a check-in tablet says it was
 * hidden (docs/design.md HW-11, AGR-6), sent once by its own script (public/assets/parts.js) each time
 * it becomes hidden, as when the agreement's PDF is opened in the device's viewer. The code the tablet
 * keeps for the request is then kept until {@see TabletSigningPlace::HIDDEN_SECONDS} after the first such
 * mark and no longer ({@see TabletSigning::hidden()}). It takes nothing but the request's id, does
 * nothing where this browser keeps no tablet's key or no live code for that request, and answers 204
 * whatever it did.
 */
#[RespondsWith(PageReason::ScriptCall)]
final readonly class MarkTabletSigningHidden
{
    /**
     * @param  TabletState  $state  The tablet's key.
     * @param  TabletSigning  $signing  The code the tablet keeps.
     */
    public function __construct(
        private TabletState $state,
        private TabletSigning $signing,
    ) {}

    /**
     * The mark.
     *
     * @param  string  $signatureRequestId  The request, from the path.
     */
    public function __invoke(string $signatureRequestId): Response
    {
        if ($this->state->client() !== null) {
            $this->signing->hidden($signatureRequestId);
        }

        return new Response('', 204);
    }
}

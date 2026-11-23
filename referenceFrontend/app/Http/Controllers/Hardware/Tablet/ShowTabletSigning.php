<?php

declare(strict_types=1);

namespace App\Http\Controllers\Hardware\Tablet;

use App\Http\Controllers\Public\Signing\ShowSignatureRequest;
use App\Http\Middleware\StartBrowserSession;
use App\Support\Hardware\TabletSigning;
use App\Support\Hardware\TabletState;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /hardware/sign/{signatureRequestId}`: a document to sign, at a check-in tablet (docs/design.md
 * HW-11, AGR-6, AGR-8): the frontend's one signing page ({@see ShowSignatureRequest}), its forms, a
 * person under 18's two parts and their words as they are, read with the code the tablet made for this
 * request alone, in the tablet's frame ({@see TabletSigningPlace}). The page's own read of itself while
 * shown ({@see TabletSigningPlace::WAIT}, sent with {@see StartBrowserSession::QUIET_READ_HEADER}) keeps
 * the code {@see TabletSigning::WAIT_SECONDS} more, as a press does; a plain load of the page keeps
 * nothing. Once the code is forgotten, the page goes back to check-in.
 * A browser that is not set up as hardware goes to the set-up page.
 */
final readonly class ShowTabletSigning
{
    /**
     * @param  TabletState  $state  The tablet's key.
     * @param  TabletSigning  $signing  The code the tablet keeps.
     * @param  ShowSignatureRequest  $page  The signing page.
     * @param  TabletSigningPlace  $place  The tablet as the place it is signed.
     */
    public function __construct(
        private TabletState $state,
        private TabletSigning $signing,
        private ShowSignatureRequest $page,
        private TabletSigningPlace $place,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, for the key of a form refused and whether it is the page's own read.
     * @param  string  $signatureRequestId  The request, from the path.
     */
    public function __invoke(Request $request, string $signatureRequestId): Response|RedirectResponse
    {
        $api = $this->state->client();
        if ($api === null) {
            return $this->state->setUp();
        }
        if (self::pageRead($request)) {
            $this->signing->shown($signatureRequestId);
        }

        return $this->page->draw($request, $signatureRequestId, $this->place->for($signatureRequestId, $api));
    }

    /**
     * Whether a request is the signing page's own read of itself, which the page makes only with script
     * on and while it is shown: a GET with the quiet read's header naming the page's wait.
     *
     * @param  Request  $request  The request.
     */
    private static function pageRead(Request $request): bool
    {
        $parts = preg_split('/\s+/', (string) $request->headers->get(StartBrowserSession::QUIET_READ_HEADER, ''), -1, PREG_SPLIT_NO_EMPTY);

        return $request->isMethod('GET') && in_array(TabletSigningPlace::WAIT, $parts === false ? [] : $parts, true);
    }
}

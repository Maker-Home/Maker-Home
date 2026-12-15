<?php

declare(strict_types=1);

namespace App\Http\Controllers\Hardware\Tablet;

use App\ApiClient\ApiClient;
use App\ApiClient\SignatureRequest;
use App\Enums\ScanTone;
use App\Http\Controllers\Public\Signing\ShowSignatureRequest;
use App\Http\Controllers\Public\Signing\SigningPlace;
use App\Services\Admin\OrganizationTime;
use App\Support\Hardware\TabletAnswers;
use App\Support\Hardware\TabletSigning;
use App\Support\Hardware\TabletWords;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;

/**
 * The tablet as a place a document is signed (docs/design.md HW-11, AGR-6, AGR-8): the frontend's one
 * signing page, read with the code the tablet keeps for it alone ({@see TabletSigning}), at
 * /hardware/sign/{signatureRequestId}, drawn in the tablet's own frame (hardware.tablet.signing) with
 * Cancel, the mark its script sends when the page becomes hidden, and the line that it goes back by
 * itself. Every call the page makes is the tablet's: the
 * request's read and its Sign carry the tablet's key with the code's secret ({@see TabletSigning}), and
 * the organization's name and time zone are read on the tablet's client, never on a person's. A link in
 * the document's text is drawn as its text alone, so no touch leaves the kiosk, and the name is drawn
 * with `autocomplete="off"`, so the next person is offered no name typed before. A request made by a scan
 * to sign, with no check-in, says the page closes by itself, not that it goes back to check-in, and
 * where it no longer works says to scan again, not to ask an instructor. The page goes back to
 * where the request was made: the class's screen for a check-in's request, that class's "Sign an
 * agreement" for a scan to sign at a pointed tablet, and the tablet's own page otherwise, which a request
 * the tablet keeps nothing for, or keeps no longer, leads to as well.
 *
 * Once the last part of a check-in's request is signed, the class's screen says "Signed. You are checked
 * in." where the class asks nothing more of the person, and otherwise names the next document left and
 * offers Sign {title}, as a scan does. Once the last part of a request made by a scan to sign is signed
 * (its `place` answered), the screen says "Signed. Thank you." where the place asks nothing more, and
 * otherwise "Signed. Scan again to sign {title}.", naming the next agreement left: each agreement takes a
 * scan of its own, and no code is kept past the end of a request.
 */
final readonly class TabletSigningPlace
{
    /** The part of the signing page that reads it again, so the page goes back to check-in once its code is forgotten. */
    public const string WAIT = 'tabletSigningWait';

    /**
     * How long the signing page waits with nothing typed or pressed before it sends Cancel by itself, in
     * seconds. The wait does not run while the page is hidden (a PDF open in the device's viewer), and
     * starts again from the beginning when the page is shown.
     */
    public const int IDLE_SECONDS = 60;

    /**
     * How long the signing page may be hidden in one stretch before it sends Cancel by itself, in
     * seconds, and how long the code is kept after the page says it was hidden ({@see TabletSigning::hidden()}).
     */
    public const int HIDDEN_SECONDS = 600;

    /**
     * How often the signing page reads itself again, in seconds. Each read while the page is shown keeps
     * the code {@see TabletSigning::WAIT_SECONDS} more, so this stays well under that.
     */
    public const int READ_AGAIN_SECONDS = 15;

    /**
     * @param  TabletSigning  $signing  The code the tablet keeps.
     * @param  TabletAnswers  $answers  The answer the screen shows once it is signed.
     * @param  UrlGenerator  $urls  The signing page's addresses and the screens it goes back to.
     */
    public function __construct(
        private TabletSigning $signing,
        private TabletAnswers $answers,
        private UrlGenerator $urls,
    ) {}

    /**
     * The place, for one request.
     *
     * @param  string  $signatureRequestId  The request.
     * @param  ApiClient  $api  The tablet's own client.
     */
    public function for(string $signatureRequestId, ApiClient $api): SigningPlace
    {
        $back = $this->back($signatureRequestId);
        $checkInId = $this->signing->checkInOf($signatureRequestId);
        $time = new OrganizationTime($api);

        return new SigningPlace(
            $this->signing,
            $time,
            $this->urls->route('hardware.sign', ['signatureRequestId' => $signatureRequestId], false),
            $this->urls->route('hardware.sign.send', ['signatureRequestId' => $signatureRequestId], false),
            $back,
            'hardware.tablet.signing',
            [
                'cancel' => $this->urls->route('hardware.sign.cancel', ['signatureRequestId' => $signatureRequestId], false),
                'readAgain' => self::READ_AGAIN_SECONDS,
                'idleSeconds' => self::IDLE_SECONDS,
                'hiddenSeconds' => self::HIDDEN_SECONDS,
                'hiddenMark' => $this->urls->route('hardware.sign.hidden', ['signatureRequestId' => $signatureRequestId], false),
                'siteName' => $time->name(),
                'organizationLogo' => $time->logo($time->name()),
                'textLinks' => false,
                ShowSignatureRequest::NAME_AUTOCOMPLETE => 'off',
                'goesBack' => $checkInId === null ? TabletWords::CLOSES : TabletWords::GOES_BACK,
                ...($checkInId === null ? [ShowSignatureRequest::ENDED_WORDS => TabletWords::SIGNING_ENDED] : []),
            ],
            function (SignatureRequest $signed) use ($back, $checkInId): RedirectResponse {
                if ($signed->place !== null) {
                    $left = $signed->place->toSign[0] ?? null;
                    $left === null
                        ? $this->answers->keep(TabletWords::SIGNED_THANKS, ScanTone::Accepted)
                        : $this->answers->keep(TabletWords::scanAgain($left->title), ScanTone::Warning, null, $left->title);

                    return new RedirectResponse($back, 303);
                }
                $next = $signed->session?->toSign[0] ?? null;
                $next !== null && $checkInId !== null
                    ? $this->answers->keep(TabletWords::toSign($signed->forName, $next->title), ScanTone::Warning, $checkInId, $next->title)
                    : $this->answers->keep(TabletWords::SIGNED, ScanTone::Accepted);

                return new RedirectResponse($back, 303);
            },
        );
    }

    /**
     * Where the signing page goes back to: the class's screen where the code was made for a check-in;
     * that class's "Sign an agreement" where it was made by a scan at a tablet pointed at the class; and
     * the tablet's own page where neither is kept, which leads on to the class it is pointed at.
     *
     * @param  string  $signatureRequestId  The request.
     */
    public function back(string $signatureRequestId): string
    {
        $sessionId = $this->signing->eventOf($signatureRequestId);
        if ($sessionId === null) {
            return $this->urls->route('hardware.tablet', [], false);
        }

        return $this->signing->checkInOf($signatureRequestId) === null
            ? $this->urls->route('hardware.tablet.agreements', ['sessionId' => $sessionId], false)
            : $this->urls->route('hardware.tablet.session', ['sessionId' => $sessionId], false);
    }
}

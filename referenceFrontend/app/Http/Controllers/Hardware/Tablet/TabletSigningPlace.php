<?php

declare(strict_types=1);

namespace App\Http\Controllers\Hardware\Tablet;

use App\ApiClient\ApiClient;
use App\ApiClient\SignatureRequest;
use App\Enums\ScanTone;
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
 * the document's text is drawn as its text alone, so no touch leaves the kiosk. A request the tablet keeps
 * nothing for, or keeps no longer, leads back to check-in. Once the last part is signed, the class's
 * screen says "Signed. You are checked in." where the class asks nothing more of the person, and otherwise
 * names the next document left and offers Sign {title}, as a scan does.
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
     * @param  TabletAnswers  $answers  The answer the class's screen shows once it is signed.
     * @param  UrlGenerator  $urls  The signing page's addresses and the class's screen.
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
                'textLinks' => false,
            ],
            function (SignatureRequest $signed) use ($back, $checkInId): RedirectResponse {
                $next = $signed->event?->toSign[0] ?? null;
                $next !== null && $checkInId !== null
                    ? $this->answers->keep(TabletWords::toSign($signed->forName, $next->title), ScanTone::Warning, $checkInId, $next->title)
                    : $this->answers->keep(TabletWords::SIGNED, ScanTone::Accepted);

                return new RedirectResponse($back, 303);
            },
        );
    }

    /**
     * Where the signing page goes back to: the class's screen the code was made at, or the hardware's
     * page where no code is kept, which leads there.
     *
     * @param  string  $signatureRequestId  The request.
     */
    public function back(string $signatureRequestId): string
    {
        $eventId = $this->signing->eventOf($signatureRequestId);

        return $eventId === null ? $this->urls->route('hardware.show', [], false) : $this->urls->route('hardware.tablet.class', ['eventId' => $eventId], false);
    }
}

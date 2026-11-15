<?php

declare(strict_types=1);

namespace App\Services\SignInPages;

use App\Contracts\SettingsReader;
use App\Enums\Catalogue\CountedBy;
use App\Enums\Catalogue\RateLimitClass;
use App\Models\SignIn\SignInSession;
use App\Services\RateLimits\SourceLimiter;
use App\Support\Api\RefusalResponse;
use App\Support\RateLimits\RateLimitSettings;
use Illuminate\Http\Request;

/**
 * The counts by target of a link emailed at someone's asking (docs/design.md SEC-7, SEC-14, SEC-63,
 * R240), apart from the count by source: so a page and an operation hold one link to the same numbers,
 * under the same keys, and neither counts its source twice.
 *
 * The count by source is the sign-in class's, which the pages' middleware makes and, for an operation,
 * the API layer's own limit step makes before the operation runs. What is counted here is the rest. For
 * an address typed ({@see byTarget()}): the minute's number of the sign-in class for that address, and
 * the hour's and the day's ({@see LinkAddressLimits}), with the one link an interval that is never refused
 * and a known browser's own day. For a link to the signed-in person's own address ({@see byOwnSession()}):
 * the minute's number for the browser's sign-in session, which only that browser can spend, and its own
 * day for that address. A known browser and the last way in are not counted by the address's minute.
 *
 * A page passes its count by source in, to be checked and counted in the same step as the minute's count
 * by target, as it always was: a call over either is refused and counts neither. An operation passes none.
 * Every count is written outside any transaction, and a call over a number is answered `overLimit` with
 * the seconds to wait, the same for an address on file and one that is not. It keeps no state and is not
 * a singleton.
 */
final readonly class SignInLinkLimits
{
    /** The front of the target a link to a signed-in person's own address is counted by, before their sign-in session's id. */
    public const string OWN_LINK_TARGET = 'signInOwnLink:';

    /**
     * @param  SourceLimiter  $limiter  Counts by the minute, under the sign-in class's keys.
     * @param  LinkAddressLimits  $linkLimits  The hour's and the day's numbers, the last way in, and a
     *                                         signed-in browser's own day.
     * @param  KnownBrowsers  $known  Whether the browser has signed in with the address before.
     * @param  AddressFingerprints  $fingerprints  The one form an address is counted by.
     * @param  SettingsReader  $settings  The minute's number for one target.
     */
    public function __construct(
        private SourceLimiter $limiter,
        private LinkAddressLimits $linkLimits,
        private KnownBrowsers $known,
        private AddressFingerprints $fingerprints,
        private SettingsReader $settings,
    ) {}

    /**
     * Count a link asked for an address typed; null once it is counted and may go.
     *
     * @param  Request  $request  The request, with the browser's session.
     * @param  string  $address  The address the link would go to.
     * @param  list<array{0: CountedBy, 1: string, 2: int}>  $beside  The counts by source checked and
     *                                                                counted with the minute's, as {@see SourceLimiter::countsFor()} gives them; none for an operation.
     */
    public function byTarget(Request $request, string $address, array $beside = []): ?RefusalResponse
    {
        $over = $this->linkLimits->over($request, $address);
        if ($over !== null) {
            return $over;
        }
        $counts = $beside;
        if (! $this->known->hasSignedInAs($request, $address) && ! $this->linkLimits->byLastWay($request, $address)) {
            $counts = [...$counts, ...$this->minuteOf(LinkAddressLimits::EVENT_SUBJECT.$this->fingerprints->of($address))];
        }
        $counted = $this->limiter->limitCounts(RateLimitClass::SignIn, $counts);
        if ($counted instanceof RefusalResponse) {
            return $counted;
        }

        return $this->linkLimits->count($request, $address);
    }

    /**
     * Count a link asked through a frontend's key that a connection address new to the key asks past the
     * key's own number: only the address's last way in goes, one link an interval, counted by its source
     * alone ({@see LinkAddressLimits::takeLastWay()}); null once it may go.
     *
     * @param  string  $address  The address the link would go to.
     */
    public function byLastWayPastKey(string $address): ?RefusalResponse
    {
        return $this->linkLimits->takeLastWay($address);
    }

    /**
     * Count a link a signed-in browser asked for its person's own sign-in address; null once it is
     * counted and may go.
     *
     * @param  Request  $request  The request, with the browser's session.
     * @param  SignInSession  $session  The browser's live sign-in session.
     * @param  ?string  $ownAddress  The person's sign-in address; null where they have none, and then only
     *                               the session's minute is counted.
     * @param  list<array{0: CountedBy, 1: string, 2: int}>  $beside  The counts by source checked and
     *                                                                counted with the minute's; none for an operation.
     */
    public function byOwnSession(Request $request, SignInSession $session, ?string $ownAddress, array $beside = []): ?RefusalResponse
    {
        if ($ownAddress !== null) {
            $over = $this->linkLimits->overOwn($request, $ownAddress);
            if ($over !== null) {
                return $over;
            }
        }
        $counted = $this->limiter->limitCounts(RateLimitClass::SignIn, [...$beside, ...$this->minuteOf(self::OWN_LINK_TARGET.$session->public_id)]);
        if ($counted instanceof RefusalResponse) {
            return $counted;
        }
        if ($ownAddress !== null) {
            $this->linkLimits->countOwn($request, $ownAddress);
        }

        return null;
    }

    /**
     * The sign-in class's minute's count for one target, where the class counts targets.
     *
     * @param  string  $subject  The target's words.
     * @return list<array{0: CountedBy, 1: string, 2: int}>
     */
    private function minuteOf(string $subject): array
    {
        if (! in_array(CountedBy::Target, RateLimitClass::SignIn->countedBy(), true)) {
            return [];
        }

        return [[CountedBy::Target, $subject, $this->settings->integer(RateLimitSettings::perTarget(RateLimitClass::SignIn))]];
    }
}

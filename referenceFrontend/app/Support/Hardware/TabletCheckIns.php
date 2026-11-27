<?php

declare(strict_types=1);

namespace App\Support\Hardware;

use App\ApiClient\CheckInRegistrationRequest;
use App\ApiClient\CreateHardwareSignatureRequestRequest;
use App\ApiClient\CreateSignatureRequestRequest;
use App\ApiClient\EventCheckIn;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\SignatureRequestDelivery;
use App\Contracts\RandomSource;
use App\Enums\ScanTone;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Psr\Clock\ClockInterface;

/**
 * The presses at a check-in tablet (docs/design.md HW-11, EVT-9, AGR-6), each through the tablet's own
 * client, so the server decides what the tablet reaches: a check-in by a code scanned or by a name
 * pressed, and the request to sign for a check-in that waits to sign. Each leaves one answer
 * for the screen ({@see TabletAnswers}) and goes back to the class's screen.
 *
 * A check-in is made at the meeting the tablet's own read of itself names (`pointedAt.checkIn`), read at
 * each press, so the server chooses the meeting on now or next, a private class's as any other, and a
 * tablet left on the screen across two days checks in at the right one. A tablet no longer pointed at the
 * class goes back to its own page. It is never sent with `allowEarly`: nobody stands behind the tablet
 * to confirm. Taken, the screen says "Checked in. Welcome, {name}."; where something is still to sign,
 * "{name}, sign {title} to finish checking in." with Sign {title}, the first document left. Too early, it says when check-in
 * opens, from the refusal's `opensAt`, with the day where it is not today. A check-in that may have gone through and
 * gave no answer says so. Any other refusal is the server's own words. A scan's code is passed on in the
 * call's body and kept nowhere, and its idempotency key is made for that one scan.
 *
 * Sign {title} makes a request to sign by a code (`delivery: code`), which asks the first document left, keeps the code for the tablet's
 * signing page alone ({@see TabletSigning}) and opens that page. A key the server no longer takes is
 * forgotten, and the browser goes to the set-up page.
 *
 * A scan at "Sign an agreement" (docs/design.md HW-12, AGR-5) makes a request from the badge or the class
 * pass scanned, which asks the first agreement the tablet's place requires that the person has not
 * signed, keeps its code the same way, with no check-in, and opens the signing page. A person with
 * nothing left is told so in the server's words, as good news; any other refusal is the server's words,
 * refused. The code scanned is passed on in the call's body and kept nowhere, and the call's idempotency
 * key is made for that one scan.
 */
final readonly class TabletCheckIns
{
    /** How many random bytes a scan's idempotency key is made of. */
    private const int KEY_BYTES = 16;

    /** The refusals said as a warning: the person needs to know, not to do something else. */
    private const array WARNINGS = [RefusalCode::AlreadyCheckedIn, RefusalCode::TooEarly];

    /**
     * @param  TabletState  $state  The tablet's key.
     * @param  TabletAnswers  $answers  Where the answer is kept for the screen.
     * @param  FormOutcome  $outcome  How a press is answered: the tablet's page, which shows the answer kept.
     * @param  TabletSigning  $signing  Where the code to sign is kept.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it, the developer's message logged.
     * @param  ClockInterface  $clock  Today, against which the day check-in opens is written.
     * @param  RandomSource  $random  Where a scan's idempotency key comes from.
     * @param  UrlGenerator  $urls  The screens and the signing page.
     */
    public function __construct(
        private TabletState $state,
        private TabletAnswers $answers,
        private FormOutcome $outcome,
        private TabletSigning $signing,
        private RefusalsForPeople $refusals,
        private ClockInterface $clock,
        private RandomSource $random,
        private UrlGenerator $urls,
    ) {}

    /**
     * Check a person in by the code they scanned.
     *
     * @param  string  $eventId  The class.
     * @param  string  $credential  The code, as scanned.
     */
    public function scan(string $eventId, #[\SensitiveParameter] string $credential): RedirectResponse
    {
        return $this->checkIn($eventId, null, $credential, bin2hex($this->random->bytes(self::KEY_BYTES)));
    }

    /**
     * Check a person in by their registration, the name they pressed.
     *
     * @param  string  $eventId  The class.
     * @param  string  $registrationId  The registration.
     * @param  string  $idempotencyKey  The press's key.
     */
    public function byName(string $eventId, string $registrationId, string $idempotencyKey): RedirectResponse
    {
        return $this->checkIn($eventId, $registrationId, null, $idempotencyKey);
    }

    /**
     * Make the request to sign by a code for a check-in that waits to sign, which asks the first document
     * left, and open the tablet's signing page for it.
     *
     * @param  string  $eventId  The class.
     * @param  string  $checkInId  The check-in.
     * @param  string  $idempotencyKey  The press's key.
     */
    public function startSigning(string $eventId, string $checkInId, string $idempotencyKey): RedirectResponse
    {
        $api = $this->state->client();
        if ($api === null) {
            return $this->state->setUp();
        }
        $made = $api->createSignatureRequest($checkInId, new CreateSignatureRequestRequest(SignatureRequestDelivery::Code), $idempotencyKey === '' ? null : $idempotencyKey);
        if ($made instanceof Refusal) {
            $forgotten = $this->state->forgottenOn($made);
            if ($forgotten !== null) {
                return $forgotten;
            }
            $this->answers->keep($this->refused($made, 'createSignatureRequest')[0], ScanTone::Refused);

            return $this->back($eventId);
        }
        if ($made->secret === null) {
            $this->answers->keep(TabletWords::STALE, ScanTone::Refused);

            return $this->back($eventId);
        }
        $this->signing->keep($made->id, $made->secret, $made->expiresAt, $eventId, $checkInId);

        return $this->outcome->showKept($this->urls->route('hardware.sign', ['signatureRequestId' => $made->id]));
    }

    /**
     * Make a request to sign from the code a person scanned at "Sign an agreement", and open the tablet's
     * signing page for it; or keep the answer for the screen and go back to it.
     *
     * @param  ?string  $eventId  The class whose "Sign an agreement" it was scanned at; null for the tablet's own page.
     * @param  string  $credential  The code, as scanned.
     */
    public function scanToSign(?string $eventId, #[\SensitiveParameter] string $credential): RedirectResponse
    {
        $api = $this->state->client();
        if ($api === null) {
            return $this->state->setUp();
        }
        $made = $api->createHardwareSignatureRequest(new CreateHardwareSignatureRequestRequest($credential), bin2hex($this->random->bytes(self::KEY_BYTES)));
        if ($made instanceof Refusal) {
            $forgotten = $this->state->forgottenOn($made);
            if ($forgotten !== null) {
                return $forgotten;
            }
            $shown = $this->refusals->forPerson($made, 'createHardwareSignatureRequest');
            $this->answers->keep($shown->message, $shown->knownCode() === RefusalCode::AlreadySigned ? ScanTone::Accepted : ScanTone::Refused);

            return $this->backToSign($eventId);
        }
        if ($made->secret === null) {
            $this->answers->keep(TabletWords::SIGNING_STALE, ScanTone::Refused);

            return $this->backToSign($eventId);
        }
        $this->signing->keep($made->id, $made->secret, $made->expiresAt, $eventId, null);

        return $this->outcome->showKept($this->urls->route('hardware.sign', ['signatureRequestId' => $made->id]));
    }

    /**
     * Check a person in, by a code or by a registration, and keep the answer for the screen.
     *
     * @param  string  $eventId  The class.
     * @param  ?string  $registrationId  The registration pressed; null for a scan.
     * @param  ?string  $credential  The code scanned; null for a name pressed.
     * @param  string  $idempotencyKey  The press's key.
     */
    private function checkIn(string $eventId, ?string $registrationId, #[\SensitiveParameter] ?string $credential, string $idempotencyKey): RedirectResponse
    {
        $api = $this->state->client();
        if ($api === null) {
            return $this->state->setUp();
        }
        $current = $this->state->read($api);
        if ($current instanceof RedirectResponse) {
            return $current;
        }
        if ($current instanceof Refusal) {
            return $this->keepRefused($current, 'readCurrentIntegrationKey', $eventId);
        }
        $pointed = $current->hardware?->pointedAt;
        if ($pointed === null || $pointed->eventId !== $eventId) {
            return $this->outcome->showKept($this->urls->route('hardware.tablet'));
        }
        $window = $pointed->checkIn;
        if ($window === null) {
            $this->answers->keep(TabletWords::STALE, ScanTone::Refused);

            return $this->back($eventId);
        }
        $answer = $api->checkInRegistration($eventId, new CheckInRegistrationRequest(
            meetingId: $window->meetingId,
            eventRegistrationId: $registrationId ?? Omitted::Field,
            credential: $credential ?? Omitted::Field,
        ), $idempotencyKey === '' ? null : $idempotencyKey);
        if ($answer instanceof EventCheckIn) {
            $first = $answer->toSign[0] ?? null;
            $first !== null
                ? $this->answers->keep(TabletWords::toSign($answer->person->name, $first->title), ScanTone::Warning, $answer->id, $first->title)
                : $this->answers->keep(TabletWords::checkedIn($answer->person->name), ScanTone::Accepted);

            return $this->back($eventId);
        }
        $forgotten = $this->state->forgottenOn($answer);
        if ($forgotten !== null) {
            return $forgotten;
        }
        if (RefusalCode::tryFrom($answer->error->code) === RefusalCode::TooEarly) {
            $this->refusals->forPerson($answer, 'checkInRegistration');
            $now = \DateTimeImmutable::createFromInterface($this->clock->now());
            $this->answers->keep(TabletWords::tooEarly($answer->error->opensAt ?? $window->opensAt, $now, (new OrganizationTime($api))->zone()), ScanTone::Warning);

            return $this->back($eventId);
        }

        return $this->keepRefused($answer, 'checkInRegistration', $eventId);
    }

    /**
     * Keep a refusal for the screen, and go back to it.
     *
     * @param  Refusal  $refusal  The refusal.
     * @param  string  $operation  The operation, for the log.
     * @param  string  $eventId  The class.
     */
    private function keepRefused(Refusal $refusal, string $operation, string $eventId): RedirectResponse
    {
        [$words, $tone] = $this->refused($refusal, $operation);
        $this->answers->keep($words, $tone);

        return $this->back($eventId);
    }

    /**
     * A refusal's line: that it may have gone through where no answer came, and otherwise the server's
     * words, a warning where the person is checked in already.
     *
     * @param  Refusal  $refusal  The refusal.
     * @param  string  $operation  The operation, for the log.
     * @return array{string, ScanTone}
     */
    private function refused(Refusal $refusal, string $operation): array
    {
        $shown = $this->refusals->forPerson($refusal, $operation);
        $code = $shown->knownCode();
        if (IdempotencyKeys::keepsKey($code)) {
            return [TabletWords::MAY_HAVE_GONE_THROUGH, ScanTone::Warning];
        }

        return [$shown->message, in_array($code, self::WARNINGS, true) ? ScanTone::Warning : ScanTone::Refused];
    }

    /**
     * Back to "Sign an agreement": the class's, or the tablet's own page.
     *
     * @param  ?string  $eventId  The class; null for the tablet's own page.
     */
    private function backToSign(?string $eventId): RedirectResponse
    {
        return $this->outcome->showKept($eventId === null ? $this->urls->route('hardware.tablet') : $this->urls->route('hardware.tablet.agreements', ['eventId' => $eventId]));
    }

    /**
     * Back to the class's screen.
     *
     * @param  string  $eventId  The class.
     */
    private function back(string $eventId): RedirectResponse
    {
        return $this->outcome->showKept($this->urls->route('hardware.tablet.class', ['eventId' => $eventId]));
    }
}

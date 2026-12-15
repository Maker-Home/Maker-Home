<?php

declare(strict_types=1);

namespace App\Support\Hardware;

use App\Http\Controllers\Hardware\Tablet\TabletSigningPlace;
use App\Http\Controllers\Public\Signing\SigningCredential;
use App\Http\Controllers\Public\Signing\SigningKeeper;
use Illuminate\Contracts\Session\Session;
use Psr\Clock\ClockInterface;

/**
 * The one code to sign that a check-in tablet made for the person at it (docs/design.md
 * HW-11, AGR-6, SEC-18): the request's id and its secret, kept in the browser's session, on the
 * frontend's own server and encrypted, apart from the codes a person's own phone keeps, and used only
 * by the tablet's signing page. Beside them are kept when the request runs out, the class it was made
 * at, if any, which the tablet goes back to, the check-in it was made for, if any, which a line that
 * offers Sign names, the moment the code is forgotten, and when the page was last said to be hidden. A
 * request made by a scan at "Sign an agreement" keeps no check-in, and keeps no class where the tablet
 * is not pointed at one. The code is forgotten {@see WAIT_SECONDS} after it was made, after the last press of
 * Sign, or after the last read the signing page made of itself while shown
 * ({@see TabletSigningPlace::WAIT}, every {@see TabletSigningPlace::READ_AGAIN_SECONDS}), so it lives
 * while the page is shown and says the person is still there, and the page's own wait sends Cancel
 * after {@see TabletSigningPlace::IDLE_SECONDS} with nothing touched. When the page says it was hidden
 * (the agreement's PDF open in the device's viewer), the code is kept until
 * {@see TabletSigningPlace::HIDDEN_SECONDS} after that first mark and no longer: a further mark before
 * the page is read or pressed again moves nothing, and the next read or press returns it to
 * {@see WAIT_SECONDS}. A read or a mark keeps only a code still live, and never brings back one that ran
 * out. With script off the page makes neither, so the code lives {@see WAIT_SECONDS} after it was made
 * or after the last press. A code past its moment, or past its request's end, is no credential, and is
 * dropped. It is forgotten too once the person finishes and when they press Cancel. One code is kept at
 * a time: a new one takes the place of the last. Its calls are the tablet's: they carry the tablet's key
 * with the secret, and never a person's token ({@see TabletState::client()}).
 */
final readonly class TabletSigning implements SigningKeeper
{
    /** The session key the code is kept under. */
    public const string SESSION = 'hardware.tablet.signing';

    /** How long the code is kept without a press or a read of its page while shown, in seconds. */
    public const int WAIT_SECONDS = 60;

    /**
     * @param  Session  $session  The browser's session.
     * @param  TabletState  $state  The tablet's own client.
     * @param  ClockInterface  $clock  Now.
     */
    public function __construct(
        private Session $session,
        private TabletState $state,
        private ClockInterface $clock,
    ) {}

    /**
     * Keep the code a press of Sign or a scan to sign made, in place of any kept before.
     *
     * @param  string  $signatureRequestId  The request's id.
     * @param  string  $secret  The code's secret, which only the press that made it is answered with.
     * @param  \DateTimeImmutable  $expiresAt  When the request runs out.
     * @param  ?string  $sessionId  The class the tablet checks people in to; null where it was made at a tablet not pointed at one.
     * @param  ?string  $checkInId  The check-in that waits to sign, which the request was made for; null for a scan to sign.
     */
    public function keep(string $signatureRequestId, #[\SensitiveParameter] string $secret, \DateTimeImmutable $expiresAt, ?string $sessionId, ?string $checkInId): void
    {
        $this->session->put(self::SESSION, [
            'id' => $signatureRequestId,
            'secret' => $secret,
            'expiresAt' => $expiresAt->getTimestamp(),
            'sessionId' => $sessionId,
            'checkInId' => $checkInId,
            'until' => $this->now() + self::WAIT_SECONDS,
            'hiddenSince' => null,
        ]);
    }

    /**
     * The credential kept for a request: its secret, with the tablet's own client.
     *
     * @param  string  $signatureRequestId  The request's id.
     * @return ?SigningCredential Null where none is kept for it, or it was left too long, or the request ran
     *                            out, or this browser keeps no tablet's key.
     */
    #[\Override]
    public function for(string $signatureRequestId): ?SigningCredential
    {
        $kept = $this->live($signatureRequestId);
        $api = $kept === null ? null : $this->state->client();

        return $kept === null || $api === null ? null : new SigningCredential($api, $kept['secret']);
    }

    /**
     * Keep the code for {@see WAIT_SECONDS} more: a press was made on its page.
     *
     * @param  string  $signatureRequestId  The request's id.
     */
    public function pressed(string $signatureRequestId): void
    {
        $this->shown($signatureRequestId);
    }

    /**
     * Keep the code for {@see WAIT_SECONDS} more from now, and end any hidden stretch: its page, shown,
     * was pressed or read itself again. Nothing where no live code is kept for the request.
     *
     * @param  string  $signatureRequestId  The request's id.
     */
    public function shown(string $signatureRequestId): void
    {
        $kept = $this->live($signatureRequestId);
        if ($kept !== null) {
            $this->session->put(self::SESSION, [...$kept, 'until' => $this->now() + self::WAIT_SECONDS, 'hiddenSince' => null]);
        }
    }

    /**
     * Keep the code until {@see TabletSigningPlace::HIDDEN_SECONDS} from now: its page said it was
     * hidden. Only the first mark of a hidden stretch counts, so a mark repeated before the page is shown
     * again moves nothing. Nothing where no live code is kept for the request.
     *
     * @param  string  $signatureRequestId  The request's id.
     */
    public function hidden(string $signatureRequestId): void
    {
        $kept = $this->live($signatureRequestId);
        if ($kept !== null && $kept['hiddenSince'] === null) {
            $now = $this->now();
            $this->session->put(self::SESSION, [...$kept, 'until' => $now + TabletSigningPlace::HIDDEN_SECONDS, 'hiddenSince' => $now]);
        }
    }

    /**
     * The class the code was made at, which the tablet goes back to.
     *
     * @param  string  $signatureRequestId  The request's id.
     * @return ?string Null where none is kept for it, or it was made at a tablet not pointed at a class.
     */
    public function eventOf(string $signatureRequestId): ?string
    {
        return $this->live($signatureRequestId)['sessionId'] ?? null;
    }

    /**
     * The check-in the code was made for, which a line that offers Sign after it names.
     *
     * @param  string  $signatureRequestId  The request's id.
     * @return ?string Null where none is kept for it.
     */
    public function checkInOf(string $signatureRequestId): ?string
    {
        return $this->live($signatureRequestId)['checkInId'] ?? null;
    }

    /**
     * Forget the code kept for a request.
     *
     * @param  string  $signatureRequestId  The request's id.
     */
    #[\Override]
    public function forget(string $signatureRequestId): void
    {
        if (($this->stored()['id'] ?? null) === $signatureRequestId) {
            $this->session->forget(self::SESSION);
        }
    }

    /**
     * Forget a code left too long, or whose request ran out.
     */
    public function dropRunOut(): void
    {
        $stored = $this->stored();
        if ($stored !== null && $this->live($stored['id']) === null) {
            $this->session->forget(self::SESSION);
        }
    }

    /**
     * What is kept for a request, where it is still a credential.
     *
     * @param  string  $signatureRequestId  The request's id.
     * @return ?array{id: string, secret: string, expiresAt: int, sessionId: ?string, checkInId: ?string, until: int, hiddenSince: ?int}
     */
    private function live(string $signatureRequestId): ?array
    {
        $stored = $this->stored();
        $now = $this->now();
        if ($stored === null || $stored['id'] !== $signatureRequestId || $stored['until'] <= $now || $stored['expiresAt'] <= $now) {
            return null;
        }

        return $stored;
    }

    /**
     * What the session holds, where it is of the form kept.
     *
     * @return ?array{id: string, secret: string, expiresAt: int, sessionId: ?string, checkInId: ?string, until: int, hiddenSince: ?int}
     */
    private function stored(): ?array
    {
        $kept = $this->session->get(self::SESSION);
        if (! is_array($kept) || ! is_string($kept['id'] ?? null) || ! is_string($kept['secret'] ?? null) || ! is_int($kept['expiresAt'] ?? null)
            || ! is_int($kept['until'] ?? null)) {
            return null;
        }
        $hiddenSince = $kept['hiddenSince'] ?? null;
        $sessionId = $kept['sessionId'] ?? null;
        $checkInId = $kept['checkInId'] ?? null;

        return ['id' => $kept['id'], 'secret' => $kept['secret'], 'expiresAt' => $kept['expiresAt'], 'sessionId' => is_string($sessionId) ? $sessionId : null, 'checkInId' => is_string($checkInId) ? $checkInId : null,
            'until' => $kept['until'], 'hiddenSince' => is_int($hiddenSince) ? $hiddenSince : null];
    }

    /**
     * Now, in seconds since the Unix epoch.
     */
    private function now(): int
    {
        return $this->clock->now()->getTimestamp();
    }
}

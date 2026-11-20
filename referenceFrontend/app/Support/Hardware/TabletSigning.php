<?php

declare(strict_types=1);

namespace App\Support\Hardware;

use App\Http\Controllers\Public\Signing\SigningCredential;
use App\Http\Controllers\Public\Signing\SigningKeeper;
use Illuminate\Contracts\Session\Session;
use Psr\Clock\ClockInterface;

/**
 * The one code to sign the waiver that a check-in tablet made for the person at it (docs/design.md
 * HW-11, AGR-6, SEC-18): the request's id and its secret, kept in the browser's session, on the
 * frontend's own server and encrypted, apart from the codes a person's own phone keeps, and used only
 * by the tablet's signing page. Beside them are kept when the request runs out, the class it was made
 * at, which the tablet goes back to, and the moment the code is forgotten: {@see WAIT_SECONDS} after it
 * was made or after the last press on its page. A code past that moment, or past its request's end, is
 * no credential, and is dropped. It is forgotten too once the person finishes and when they press
 * Cancel. One code is kept at a time: a new one takes the place of the last. Its calls are the tablet's:
 * they carry the tablet's key with the secret, and never a person's token ({@see TabletState::client()}).
 */
final readonly class TabletSigning implements SigningKeeper
{
    /** The session key the code is kept under. */
    public const string SESSION = 'hardware.tablet.signing';

    /** How long the code is kept without a press, in seconds. */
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
     * Keep the code a press of Sign the waiver made, in place of any kept before.
     *
     * @param  string  $signatureRequestId  The request's id.
     * @param  string  $secret  The code's secret, which only the press that made it is answered with.
     * @param  \DateTimeImmutable  $expiresAt  When the request runs out.
     * @param  string  $eventId  The class the tablet checks people in to.
     */
    public function keep(string $signatureRequestId, #[\SensitiveParameter] string $secret, \DateTimeImmutable $expiresAt, string $eventId): void
    {
        $this->session->put(self::SESSION, [
            'id' => $signatureRequestId,
            'secret' => $secret,
            'expiresAt' => $expiresAt->getTimestamp(),
            'eventId' => $eventId,
            'until' => $this->now() + self::WAIT_SECONDS,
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
        $kept = $this->live($signatureRequestId);
        if ($kept !== null) {
            $this->session->put(self::SESSION, [...$kept, 'until' => $this->now() + self::WAIT_SECONDS]);
        }
    }

    /**
     * The class the code was made at, which the tablet goes back to.
     *
     * @param  string  $signatureRequestId  The request's id.
     * @return ?string Null where none is kept for it.
     */
    public function eventOf(string $signatureRequestId): ?string
    {
        return $this->live($signatureRequestId)['eventId'] ?? null;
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
     * @return ?array{id: string, secret: string, expiresAt: int, eventId: string, until: int}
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
     * @return ?array{id: string, secret: string, expiresAt: int, eventId: string, until: int}
     */
    private function stored(): ?array
    {
        $kept = $this->session->get(self::SESSION);
        if (! is_array($kept) || ! is_string($kept['id'] ?? null) || ! is_string($kept['secret'] ?? null) || ! is_int($kept['expiresAt'] ?? null)
            || ! is_string($kept['eventId'] ?? null) || ! is_int($kept['until'] ?? null)) {
            return null;
        }

        return ['id' => $kept['id'], 'secret' => $kept['secret'], 'expiresAt' => $kept['expiresAt'], 'eventId' => $kept['eventId'], 'until' => $kept['until']];
    }

    /**
     * Now, in seconds since the Unix epoch.
     */
    private function now(): int
    {
        return $this->clock->now()->getTimestamp();
    }
}

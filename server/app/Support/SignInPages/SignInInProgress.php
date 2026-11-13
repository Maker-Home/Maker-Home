<?php

declare(strict_types=1);

namespace App\Support\SignInPages;

use App\Enums\SignIn\SignInFactor;
use App\Support\PublicId;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Session\Session;

/**
 * A sign-in that its first factor has begun and a second factor must finish (docs/design.md SEC-2,
 * API-13): who proved it, with what, and when. It is kept in the browser's session on the sign-in pages
 * between the page that took the first factor and the one that takes the second, as plain values, and
 * is taken out when the sign-in is finished. It carries no password and no link's secret.
 */
final readonly class SignInInProgress
{
    /** Where it is kept in the browser's session. */
    private const string SESSION_KEY = 'signInPages.inProgress';

    /**
     * @param  PublicId  $personId  The person who proved their first factor.
     * @param  SignInFactor  $firstFactor  A password or an emailed link.
     * @param  CarbonImmutable  $provenAt  When they proved it.
     *
     * @throws \InvalidArgumentException When the first factor is a second factor.
     */
    public function __construct(
        public PublicId $personId,
        public SignInFactor $firstFactor,
        public CarbonImmutable $provenAt,
    ) {
        if ($firstFactor->isSecondFactor()) {
            throw new \InvalidArgumentException('A sign-in in progress began with a password or an emailed link.');
        }
    }

    /**
     * Keep it in a browser's session, in place of any kept before.
     *
     * @param  Session  $session  The browser's session on the sign-in pages.
     */
    public function keepIn(Session $session): void
    {
        $session->put(self::SESSION_KEY, [
            'personId' => $this->personId->value,
            'firstFactor' => $this->firstFactor->value,
            'provenAt' => $this->provenAt->format('Y-m-d\TH:i:s.uP'),
        ]);
    }

    /**
     * The sign-in in progress a browser's session keeps; null when it keeps none, or none it can read.
     *
     * @param  Session  $session  The browser's session.
     */
    public static function of(Session $session): ?self
    {
        $kept = $session->get(self::SESSION_KEY);
        if (! is_array($kept) || ! is_string($kept['personId'] ?? null) || ! is_string($kept['firstFactor'] ?? null) || ! is_string($kept['provenAt'] ?? null)) {
            return null;
        }
        $personId = PublicId::fromText($kept['personId']);
        $factor = SignInFactor::tryFrom($kept['firstFactor']);
        if ($personId instanceof Refusal || $factor === null || $factor->isSecondFactor()) {
            return null;
        }

        return new self($personId, $factor, CarbonImmutable::parse($kept['provenAt'])->utc());
    }

    /**
     * Take the sign-in in progress out of a browser's session.
     *
     * @param  Session  $session  The browser's session.
     */
    public static function forget(Session $session): void
    {
        $session->forget(self::SESSION_KEY);
    }
}

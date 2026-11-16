<?php

declare(strict_types=1);

namespace App\Support\Notifications;

use Carbon\CarbonImmutable;

/**
 * One code that confirms a phone number, as its working row holds it (docs/design.md SEC-14): never the
 * code or the number, only their keyed fingerprints.
 */
final readonly class StandingPhoneCode
{
    /**
     * @param  int  $rowKey  Its row key; never leaves the server.
     * @param  string  $publicId  Its public id, which its text is sent for.
     * @param  int  $personKey  The row key of the person it is for.
     * @param  string  $numberFingerprint  The keyed fingerprint of the number, in full form, it was asked for.
     * @param  ?string  $codeFingerprint  The keyed fingerprint of the code; null until the code is made.
     * @param  CarbonImmutable  $expiresAt  When it stops working.
     * @param  int  $wrongAnswers  The answers counted against it and not taken back.
     * @param  bool  $used  Whether it was used.
     */
    public function __construct(
        public int $rowKey,
        public string $publicId,
        public int $personKey,
        public string $numberFingerprint,
        public ?string $codeFingerprint,
        public CarbonImmutable $expiresAt,
        public int $wrongAnswers,
        public bool $used,
    ) {}

    /**
     * Whether it still takes an answer at a moment: not used, not ended and short of its wrong answers.
     *
     * @param  \DateTimeInterface  $now  The moment.
     */
    public function standsAt(\DateTimeInterface $now): bool
    {
        return ! $this->used && $this->expiresAt->greaterThan($now) && $this->wrongAnswers < PhoneConfirmationSettings::MOST_WRONG_ANSWERS;
    }
}

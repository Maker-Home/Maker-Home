<?php

declare(strict_types=1);

namespace Tests\Support\Badges;

use App\Models\Badges\BadgeEnrollment;
use App\Models\People\Person;
use App\Services\Badges\BadgeEnrollments;
use App\Support\Badges\BadgeCode;

/**
 * A person's badge for tests that reach a person at a reader or a check-in (docs/design.md ACC-5): a phone
 * of {@see PhoneKey} enrolled for them through the badges part at their first code, and each code it signs
 * of the full production shape. The phone's use is claimed once as it is enrolled, so the notice of a new
 * phone is told already and no answer carries it. Each code is made a moment after the one before, so none
 * is refused as shown already. One instance keeps one phone for each person; the caller sets who is acting.
 */
final class BadgeCodes
{
    /** @var array<int, array{key: PhoneKey, enrollment: BadgeEnrollment, issuedAt: int}> Each person's phone, by their row key, with the moment of its last code. */
    private array $phones = [];

    /**
     * @param  BadgeEnrollments  $enrollments  Enrolls each phone and claims its first use.
     */
    public function __construct(private readonly BadgeEnrollments $enrollments) {}

    /**
     * A new code of a person's badge, as their phone shows it now, a moment after the last one.
     *
     * @param  Person  $person  Whose it is.
     *
     * @throws \LogicException When the phone is not enrolled, or more codes are asked in a moment than a
     *                         phone makes fresh.
     */
    public function codeOf(Person $person): string
    {
        $now = now()->getTimestamp();
        if (! isset($this->phones[$person->id])) {
            $key = PhoneKey::make();
            $enrollment = $this->enrollments->enroll($person, $key->publicKey(), 'Sample phone');
            if (! $enrollment instanceof BadgeEnrollment) {
                throw new \LogicException('A sample phone is enrolled.');
            }
            $first = $now - BadgeCode::OLDEST_SECONDS;
            $this->enrollments->claimUse($enrollment->id, new \DateTimeImmutable('@'.$first), new \DateTimeImmutable('@'.$first));
            $this->phones[$person->id] = ['key' => $key, 'enrollment' => $enrollment, 'issuedAt' => $first];
        }
        $phone = $this->phones[$person->id];
        $issuedAt = max($phone['issuedAt'] + 1, $now - BadgeCode::OLDEST_SECONDS + 5);
        if ($issuedAt > $now + BadgeCode::AHEAD_SECONDS) {
            throw new \LogicException('A test asks a person for no more codes in a moment than a phone makes fresh.');
        }
        $this->phones[$person->id]['issuedAt'] = $issuedAt;

        return $phone['key']->code($person->public_id, $phone['enrollment']->public_id, $issuedAt);
    }
}

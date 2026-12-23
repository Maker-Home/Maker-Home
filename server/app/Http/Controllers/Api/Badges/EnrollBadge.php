<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Badges;

use App\Http\Requests\Badges\EnrollBadgeRequest;
use App\Http\Resources\Badges\BadgeEnrollment;
use App\Models\People\Person;
use App\Services\Badges\BadgeEnrollments;
use App\Support\Refusal;

/**
 * Enroll a phone for one's own badge (ACC-5, ACC-26, NTF-9): it takes the public key the phone made, a
 * name for the phone and, where the client gives one, the device's id. Only the person themselves enrolls,
 * from a sign-in session, with no reauthentication and nobody's approval: no role, key, link or hand-over
 * reaches it, and a personal token enrolls for its own person, as its person may. A person may have up to
 * the setting's number of phones enrolled at once, and a key is enrolled once, ever. A client that names
 * the device it enrolls for replaces the person's own live enrollment under the same device id. The person
 * is told on every channel they have, but for a replacement, and the audit trail says who enrolled it. A
 * repeat sent with the same idempotency key answers the first enrollment.
 */
final readonly class EnrollBadge
{
    /**
     * @param  BadgeEnrollments  $enrollments  Makes the enrollment.
     */
    public function __construct(private BadgeEnrollments $enrollments) {}

    /**
     * Enroll it.
     *
     * @param  Person  $personId  The person the path names, who is the caller.
     * @return BadgeEnrollment|Refusal A refusal with code `badgeEnrollmentLimitReached` where the person has
     *                                 as many phones enrolled as allowed, or `publicKeyTaken` where the key
     *                                 was enrolled before.
     */
    public function __invoke(EnrollBadgeRequest $request, Person $personId): BadgeEnrollment|Refusal
    {
        $made = $this->enrollments->enroll($personId, $request->publicKey(), $request->name(), $request->deviceId());

        return $made instanceof Refusal ? $made : BadgeEnrollment::of($made, null);
    }
}

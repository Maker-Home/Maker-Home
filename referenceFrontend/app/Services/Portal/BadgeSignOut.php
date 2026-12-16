<?php

declare(strict_types=1);

namespace App\Services\Portal;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\UnexpectedAnswer;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Support\Ids;
use Illuminate\Http\Request;

/**
 * Signing out on a phone revokes the phone's badge (docs/design.md ACC-28): the sign-out script deletes
 * the phone's key and names its enrollment in the form, as the field {@see FIELD}, and each form that
 * signs this browser out asks this to revoke it, before the sign-in ends, while the person may still
 * revoke their own phone. A form that names none, a value that is no id, or nobody signed in here does
 * nothing. A refusal is told in the log and does not keep the person from signing out: the key is gone
 * from the phone already, so the enrollment can make no code.
 */
final readonly class BadgeSignOut
{
    /** The form's field that names the enrollment to revoke. */
    public const string FIELD = 'badgeEnrollmentId';

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $current  Who is signed in.
     * @param  RefusalsForPeople  $refusals  Tells a refusal in the log.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $current,
        private RefusalsForPeople $refusals,
    ) {}

    /**
     * Revoke the enrollment the form names, where it names one.
     *
     * @param  Request  $request  The form that signs this browser out.
     */
    public function revokeNamedIn(Request $request): void
    {
        $enrollmentId = $request->request->get(self::FIELD);
        if (! is_string($enrollmentId) || preg_match(Ids::REGEX, $enrollmentId) !== 1) {
            return;
        }
        $personId = $this->current->id();
        if ($personId === null) {
            return;
        }
        try {
            $revoked = $this->api->revokeBadgeEnrollment($personId, $enrollmentId);
        } catch (UnexpectedAnswer) {
            return;
        }
        if ($revoked instanceof Refusal) {
            $this->refusals->forPerson($revoked, 'revokeBadgeEnrollment');
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\Lists\OpenedFrom;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/people/{personId}/badgeEnrollments/{badgeEnrollmentId}/revocation`: revoke the badge on one
 * of a person's phones (docs/design.md ACC-6, revokeBadgeEnrollment), behind an "are you sure" on its row
 * of the Access section of the person's page, which the browser goes back to. The badge stops working on that phone at
 * once. The operation asks a recent reauthentication where the phone is another person's, so the first
 * answer may draw the dialog that confirms it is you, whose one answer sends the form again. Revoking is
 * the same whether it is sent once or twice, so the operation takes no idempotency key. A refusal is
 * drawn beside the phone's row in the API's words.
 */
final readonly class RevokeBadgeEnrollment
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  PersonPages  $pages  The Access section of the person's page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private PersonPages $pages,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form.
     * @param  string  $personId  The person's id, from the path.
     * @param  string  $badgeEnrollmentId  The phone's enrollment's id, from the path.
     */
    public function __invoke(Request $request, string $personId, string $badgeEnrollmentId): RedirectResponse
    {
        $backTo = $this->pages->access($personId, OpenedFrom::keptOrSent($request));
        $revoked = $this->api->revokeBadgeEnrollment($personId, $badgeEnrollmentId);
        if ($revoked instanceof Refusal) {
            return $this->outcome->refused($request, $revoked, 'revokeBadgeEnrollment', PersonAccessReader::formFor($badgeEnrollmentId), $backTo, ['personId' => $personId, 'badgeEnrollmentId' => $badgeEnrollmentId]);
        }

        return $this->outcome->done($request, $backTo, 'The badge on '.$revoked->name.' was revoked.');
    }
}

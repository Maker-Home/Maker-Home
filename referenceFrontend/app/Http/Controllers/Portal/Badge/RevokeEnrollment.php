<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Badge;

use App\ApiClient\ApiClient;
use App\ApiClient\CurrentToken;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Services\Portal\PortalPerson;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /portal/security/badgeEnrollments/{badgeEnrollmentId}`: revoke one of one's own phones, from
 * Phones with your badge on the security page, so its next code is refused (docs/design.md ACC-28,
 * POR-5, `revokeBadgeEnrollment`). Where it is the phone in hand, the badge's script forgets its key as
 * the form is sent.
 */
final readonly class RevokeEnrollment
{
    /** The form's name on the security page. */
    public const string FORM = 'badgeEnrollments';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Whose phone it is.
     * @param  FormOutcome  $outcome  Back to the security page.
     * @param  UrlGenerator  $urls  The security page.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Revoke the phone.
     *
     * @param  Request  $request  The form.
     * @param  string  $badgeEnrollmentId  The enrollment's id.
     */
    public function __invoke(Request $request, string $badgeEnrollmentId): RedirectResponse
    {
        $backTo = $this->urls->route('portal.security');
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->outcome->refused($request, $token ?? PortalRefusals::unreadable(), 'readCurrentToken', self::FORM, $backTo);
        }
        $revoked = $this->api->revokeBadgeEnrollment($token->person->id, $badgeEnrollmentId);
        if ($revoked instanceof Refusal) {
            return $this->outcome->refused($request, $revoked, 'revokeBadgeEnrollment', self::FORM, $backTo, ['personId' => $token->person->id, 'badgeEnrollmentId' => $badgeEnrollmentId]);
        }

        return $this->outcome->done($request, $backTo, 'The phone was revoked. Its badge no longer works.');
    }
}

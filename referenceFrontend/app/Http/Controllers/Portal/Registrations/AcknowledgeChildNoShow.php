<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Registrations;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Http\Controllers\Portal\Home\AcknowledgeNoShow;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /portal/profile/children/{personId}/registrations/{eventRegistrationId}/noShowAcknowledgment`: a
 * guardian acknowledges the warning for their child's missed class (docs/design.md EVT-21,
 * acknowledgeNoShow) from their page of the child's registrations ({@see ShowChildRegistrations}), and goes
 * back to it, which then says so. The server decides who may acknowledge it. Acknowledging twice changes
 * nothing, so the form carries no idempotency key. Each row's form is a form of its own
 * ({@see self::form()}), so a refusal is drawn under its row in the server's words. It goes with the
 * registration's version tag as the list drew it ({@see RecordTags}).
 */
final readonly class AcknowledgeChildNoShow
{
    /** The form's name on the page, as its refusal names it. */
    public const string FORM = 'childNoShowAcknowledgment';

    /**
     * The name of one row's form, as its refusal names it.
     *
     * @param  string  $eventRegistrationId  The registration's id.
     */
    public static function form(string $eventRegistrationId): string
    {
        return self::FORM.'-'.$eventRegistrationId;
    }

    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Back to the page.
     * @param  UrlGenerator  $urls  The page of the child's registrations.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Acknowledge it.
     *
     * @param  Request  $request  The form.
     * @param  string  $personId  The child, from the path, whose page it goes back to.
     * @param  string  $eventRegistrationId  The registration that is the no-show, from the path.
     */
    public function __invoke(Request $request, string $personId, string $eventRegistrationId): RedirectResponse
    {
        $backTo = $this->urls->route('portal.profile.child.registrations', ['personId' => $personId]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'acknowledgeNoShow', self::form($eventRegistrationId), $backTo);
        }
        $acknowledged = $this->api->acknowledgeNoShow($eventRegistrationId, $etag);
        if ($acknowledged instanceof Refusal) {
            return $this->outcome->refused($request, $acknowledged, 'acknowledgeNoShow', self::form($eventRegistrationId), $backTo);
        }

        return $this->outcome->done($request, $backTo, AcknowledgeNoShow::DONE);
    }
}

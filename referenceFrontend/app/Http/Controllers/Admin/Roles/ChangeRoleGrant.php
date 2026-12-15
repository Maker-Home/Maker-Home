<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Roles;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangeRoleGrantRequest;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use App\Support\Admin\Roles\LimitChoice;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PATCH /admin/roles/people/{personId}/{roleGrantId}`: change when a person's role ends, or that it holds
 * until it is ended, and the one area, program or mailing list it is limited to, or that it has no limit
 * (`changeRoleGrant`, docs/design.md PRM-5, PRM-6, PRM-7), which asks for a reauthentication each time.
 *
 * The form is a page of its own ({@see ShowChangeRoleGrant}), which the person's roles open in a modal. It
 * sends the end it showed beside the field, so an end sent back unchanged is kept as it was, also in the
 * hour the clocks repeat (App\Services\Admin\OrganizationTime::fromFieldKeeping()); the limit it was drawn
 * with ({@see LimitChoice::SHOWN}), so the limit is sent only where the choice differs from it, and
 * Everything then sends none, and a request with no choice as text sends no limit either; and the holding's version tag it was drawn with ({@see RecordTags}). A
 * choice that is not one and an end that is not a moment are refused before the API is asked. A refusal
 * goes back to the form's own page, so the modal draws it again with what was chosen; a change that was
 * made goes on to the person's roles, which say so.
 */
final readonly class ChangeRoleGrant
{
    /** The form's name on its page. */
    public const string FORM = 'changeRoleGrant';

    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Back to the form, on to the person's roles, or on to the dialog that confirms it is you.
     * @param  OrganizationTime  $moments  Reads the end in the organization's zone.
     * @param  UrlGenerator  $urls  The person's roles and the form's page.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private OrganizationTime $moments,
        private UrlGenerator $urls,
    ) {}

    /**
     * Change the holding.
     *
     * @param  Request  $request  The form.
     * @param  string  $personId  The person's id.
     * @param  string  $roleGrantId  The holding's id.
     */
    public function __invoke(Request $request, string $personId, string $roleGrantId): RedirectResponse
    {
        $backTo = $this->urls->route('admin.roles.changeGivenForm', ['personId' => $personId, 'roleGrantId' => $roleGrantId]);
        $endsAt = $this->moments->fromFieldKeeping(FormInput::text($request, 'endsAt'), 'endsAt', FormInput::text($request, 'endsAtShown'));
        if ($endsAt instanceof ShownRefusal) {
            return $this->foundHere($request, $endsAt, $backTo);
        }
        $chosen = FormInput::sent($request, LimitChoice::FIELD);
        $limit = $chosen === null || $chosen === FormInput::text($request, LimitChoice::SHOWN) ? Omitted::Field : LimitChoice::read($chosen);
        if ($limit instanceof ShownRefusal) {
            return $this->foundHere($request, $limit, $backTo);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'changeRoleGrant', self::FORM, $backTo);
        }
        $changed = $this->api->changeRoleGrant($personId, $roleGrantId, new ChangeRoleGrantRequest($endsAt, $limit), $etag);
        if ($changed instanceof Refusal) {
            return $this->outcome->refused($request, $changed, 'changeRoleGrant', self::FORM, $backTo, ['personId' => $personId, 'roleGrantId' => $roleGrantId]);
        }

        return $this->outcome->done($request, $this->urls->route('admin.roles.person', ['personId' => $personId]), 'Role saved');
    }

    /**
     * Back to the form with a fault found before the API is asked, and what was typed.
     *
     * @param  Request  $request  The form.
     * @param  ShownRefusal  $fault  The fault.
     * @param  string  $backTo  The form's page.
     */
    private function foundHere(Request $request, ShownRefusal $fault, string $backTo): RedirectResponse
    {
        return $this->outcome->refusedShown($request, $fault, self::FORM, $backTo);
    }
}

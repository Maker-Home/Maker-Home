<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Roles;

use App\ApiClient\ApiClient;
use App\ApiClient\GiveRoleRequest;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\FormInput;
use App\Support\Admin\Roles\LimitChoice;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/roles/people/{personId}`: give a person a role, until a time or until it is ended
 * (`giveRole`, docs/design.md PRM-4, PRM-5, PRM-6, PRM-7), limited to the one area, course or mailing list
 * chosen ({@see LimitChoice}; D126, D285), which asks for a reauthentication each time. A choice that is not
 * one, and an end that is not a moment, are refused before the API is asked. A refusal
 * sends the browser back to the form's own page ({@see ShowGiveRole}), never to the person's page it was
 * opened over, so a form sent from a modal is drawn again in the modal (public/assets/modal.js).
 */
final readonly class GiveRole
{
    /** The form's name on its page. */
    public const string FORM = 'give';

    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  On to the person's roles, or back to the form.
     * @param  AdminFeedback  $feedback  Keeps a fault found before the API is asked.
     * @param  OrganizationTime  $moments  Reads the end in the organization's zone.
     * @param  UrlGenerator  $urls  The person's roles and the form's page.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private AdminFeedback $feedback,
        private OrganizationTime $moments,
        private UrlGenerator $urls,
    ) {}

    /**
     * Give the role.
     *
     * @param  Request  $request  The form.
     * @param  string  $personId  The person's id.
     */
    public function __invoke(Request $request, string $personId): RedirectResponse
    {
        $backTo = $this->urls->route('admin.roles.giveForm', ['personId' => $personId]);
        $endsAt = $this->moments->fromField(FormInput::text($request, 'endsAt'), 'endsAt');
        if ($endsAt instanceof ShownRefusal) {
            $this->feedback->refused($endsAt, self::FORM);
            $request->flashExcept(['_token']);

            return new RedirectResponse($backTo, 303);
        }
        $limit = LimitChoice::readSent(FormInput::sent($request, LimitChoice::FIELD));
        if ($limit instanceof ShownRefusal) {
            $this->feedback->refused($limit, self::FORM);
            $request->flashExcept(['_token']);

            return new RedirectResponse($backTo, 303);
        }
        $given = $this->api->giveRole($personId, new GiveRoleRequest(FormInput::text($request, 'roleId'), $endsAt ?? Omitted::Field, $limit ?? Omitted::Field));
        if ($given instanceof Refusal) {
            return $this->outcome->refused($request, $given, 'giveRole', self::FORM, $backTo, ['personId' => $personId]);
        }

        return $this->outcome->done($request, $this->urls->route('admin.roles.person', ['personId' => $personId]), 'The role was given.');
    }
}

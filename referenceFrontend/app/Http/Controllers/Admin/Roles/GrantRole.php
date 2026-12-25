<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Roles;

use App\ApiClient\ApiClient;
use App\ApiClient\GrantRoleRequest;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Roles\LimitChoice;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/roles/people/{personId}`: give a person a role, until a time or until it is ended, limited to
 * the one area, program or mailing list chosen (`grantRole`, PRM-4, PRM-5, PRM-6, PRM-7), which asks for a
 * reauthentication each time. A choice that is not one, and an end that is not a moment, are refused before
 * the API is asked. A refusal sends the browser back to the form's own page, never to the person's page it
 * was opened over, so a form sent from a modal is drawn again in the modal. It goes with the idempotency key
 * the form carries, so a second press gives the role once (API-4).
 */
final readonly class GrantRole
{
    /** The form's name on its page. */
    public const string FORM = 'give';

    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  On to the person's roles, or back to the form.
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
     * Give the role.
     *
     * @param  Request  $request  The form, with the idempotency key.
     * @param  string  $personId  The person's id.
     */
    public function __invoke(Request $request, string $personId): RedirectResponse
    {
        $backTo = $this->urls->route('admin.roles.giveForm', ['personId' => $personId]);
        $endsAt = $this->moments->fromField(FormInput::text($request, 'endsAt'), 'endsAt');
        if ($endsAt instanceof ShownRefusal) {
            return $this->outcome->refusedShown($request, $endsAt, self::FORM, $backTo);
        }
        $limit = LimitChoice::readSent(FormInput::sent($request, LimitChoice::FIELD));
        if ($limit instanceof ShownRefusal) {
            return $this->outcome->refusedShown($request, $limit, self::FORM, $backTo);
        }
        $given = $this->api->grantRole($personId, new GrantRoleRequest(FormInput::text($request, 'roleId'), $endsAt ?? Omitted::Field, $limit ?? Omitted::Field), FormInput::filled($request, IdempotencyKeys::FIELD));
        if ($given instanceof Refusal) {
            return $this->outcome->refused($request, $given, 'grantRole', self::FORM, $backTo, ['personId' => $personId]);
        }

        return $this->outcome->shown($request, $this->urls->route('admin.roles.person', ['personId' => $personId]), ShowPersonRoles::HELD);
    }
}

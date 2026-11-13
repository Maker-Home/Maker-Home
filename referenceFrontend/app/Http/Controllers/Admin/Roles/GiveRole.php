<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Roles;

use App\ApiClient\ApiClient;
use App\ApiClient\GiveRoleRequest;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\Moments;
use App\Support\Admin\FormInput;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/roles/people/{personId}`: give a person a role, until a time or until it is ended
 * (`giveRole`, docs/design.md PRM-4, PRM-6, PRM-7), which asks for a fresh proof each time.
 */
final readonly class GiveRole
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $answers  Back to the person.
     * @param  Moments  $moments  Reads the end in the organization's zone.
     * @param  UrlGenerator  $urls  The person's roles.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $answers,
        private Moments $moments,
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
        $endsAt = $this->moments->fromField(FormInput::text($request, 'endsAt'));
        if ($endsAt === false) {
            return $this->answers->back(new ShownRefusal('malformed', 'The end is not a date and time.', ['endsAt' => 'Give a date and a time, or leave it empty.']), $request);
        }
        $given = $this->api->giveRole($personId, new GiveRoleRequest(FormInput::text($request, 'roleId'), $endsAt ?? Omitted::Field));
        if ($given instanceof Refusal) {
            return $this->answers->actionRefused($given, 'giveRole', ['personId' => $personId], $request);
        }

        return $this->answers->done($this->urls->route('admin.roles.person', ['personId' => $personId]), 'The role was given.');
    }
}

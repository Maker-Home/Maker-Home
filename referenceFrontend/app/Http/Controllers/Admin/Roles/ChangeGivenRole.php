<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Roles;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangeGivenRoleRequest;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\Moments;
use App\Support\Admin\FormInput;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PATCH /admin/roles/people/{personId}/{givenRoleId}`: change when a person's role ends, or that it
 * holds until it is ended (`changeGivenRole`, docs/design.md PRM-6, PRM-7), which asks for a fresh proof
 * each time.
 */
final readonly class ChangeGivenRole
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
     * Change the end.
     *
     * @param  Request  $request  The form.
     * @param  string  $personId  The person's id.
     * @param  string  $givenRoleId  The holding's id.
     */
    public function __invoke(Request $request, string $personId, string $givenRoleId): RedirectResponse
    {
        $endsAt = $this->moments->fromField(FormInput::text($request, 'endsAt'));
        if ($endsAt === false) {
            return $this->answers->back(new ShownRefusal('malformed', 'The end is not a date and time.', ['endsAt' => 'Give a date and a time, or leave it empty.']), $request);
        }
        $changed = $this->api->changeGivenRole($personId, $givenRoleId, new ChangeGivenRoleRequest($endsAt));
        if ($changed instanceof Refusal) {
            return $this->answers->actionRefused($changed, 'changeGivenRole', ['personId' => $personId, 'givenRoleId' => $givenRoleId], $request);
        }

        return $this->answers->done($this->urls->route('admin.roles.person', ['personId' => $personId]), 'The end of the role was changed.');
    }
}

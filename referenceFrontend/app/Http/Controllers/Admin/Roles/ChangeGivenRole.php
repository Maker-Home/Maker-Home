<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Roles;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangeGivenRoleRequest;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PATCH /admin/roles/people/{personId}/{givenRoleId}`: change when a person's role ends, or that it
 * holds until it is ended (`changeGivenRole`, docs/design.md PRM-6, PRM-7), which asks for a reauthentication
 * each time. The form sends the end it showed beside the field, so an end sent back unchanged is kept as
 * it was, also in the hour the clocks repeat (App\Services\Admin\OrganizationTime::fromFieldKeeping()), and
 * the holding's version tag it was drawn with ({@see RecordTags}).
 */
final readonly class ChangeGivenRole
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $answers  Back to the person.
     * @param  OrganizationTime  $moments  Reads the end in the organization's zone.
     * @param  UrlGenerator  $urls  The person's roles.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $answers,
        private OrganizationTime $moments,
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
        $endsAt = $this->moments->fromFieldKeeping(FormInput::text($request, 'endsAt'), 'endsAt', FormInput::text($request, 'endsAtShown'));
        if ($endsAt instanceof ShownRefusal) {
            return $this->answers->back($endsAt, $request);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->answers->untagged('changeGivenRole', $request);
        }
        $changed = $this->api->changeGivenRole($personId, $givenRoleId, new ChangeGivenRoleRequest($endsAt), $etag);
        if ($changed instanceof Refusal) {
            return $this->answers->actionRefused($changed, 'changeGivenRole', ['personId' => $personId, 'givenRoleId' => $givenRoleId], $request);
        }

        return $this->answers->done($this->urls->route('admin.roles.person', ['personId' => $personId]), 'The end date was saved.');
    }
}

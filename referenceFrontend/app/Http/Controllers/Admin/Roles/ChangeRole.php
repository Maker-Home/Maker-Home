<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Roles;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangeRoleRequest;
use App\ApiClient\NeededCertification;
use App\ApiClient\Omitted;
use App\ApiClient\PersonReference;
use App\ApiClient\PreviewRoleNeedsRequest;
use App\ApiClient\Refusal;
use App\ApiClient\UnexpectedAnswer;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\PermissionCatalogue;
use App\Services\Admin\RoleNeedChoices;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\RecordTags;
use App\Support\Admin\Roles\RoleForm;
use App\Support\Admin\Roles\RoleNeeds;
use App\Support\Admin\Roles\UnreadableResponse;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `PATCH /admin/roles/{roleId}`: the Save of a role's page, which draws a review of the change before anything
 * is saved, since a change of a role reaches everyone who holds it (PRM-3, PRM-7, W-88).
 *
 * Where nothing differs from what the page drew, nothing is called; a form drawn disabled posts no field, so
 * it changes nothing. The review shows the role as stored beside the change, the permissions gained and lost,
 * what it needs now and after with who would stop now (previewRoleNeeds), and who the change reaches. Its Save
 * sends the whole form again marked reviewed, as one changeRole call with the tag the page was drawn with;
 * its Go back saves nothing. changeRole asks the person to confirm it is them. A person known not to be
 * allowed to change roles is refused before the review is drawn and before anything is sent. The server
 * decides what a role may hold (PRM-7), and a refusal, the preview's or the change's, comes back to the page
 * in its words, at its field where it names one, with what was typed. Every address it leads to keeps the
 * place the page was opened from.
 */
final readonly class ChangeRole
{
    /** The form's name on its page, which its refusals and what it typed are kept under. */
    public const string FORM = 'changeRole';

    /** The field the review's form carries, which says the change was reviewed. */
    public const string REVIEWED = 'reviewed';

    /** The name of the review's button that goes back to the page without saving. */
    public const string BACK = 'back';

    /** The hidden field of the name the page was drawn with. */
    public const string DRAWN_NAME = 'drawnName';

    /** The hidden fields of the permissions the page was drawn with, as a list. */
    public const string DRAWN_PERMISSIONS = 'drawnPermissions';

    /** The hidden fields of the certifications the role needed as the page was drawn, as a list. */
    public const string DRAWN_NEEDS = 'drawnNeeds';

    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Back to the page, or on to the dialog that confirms it is you.
     * @param  UrlGenerator  $urls  The role's page.
     * @param  CurrentPerson  $person  Whether the person is known not to be allowed to change roles.
     * @param  PermissionCatalogue  $catalogue  The grid the change is listed by.
     * @param  RoleNeedChoices  $needs  The certifications' names, for what the role would need.
     * @param  AdminResponses  $responses  The page when a read of the review is refused.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
        private CurrentPerson $person,
        private PermissionCatalogue $catalogue,
        private RoleNeedChoices $needs,
        private AdminResponses $responses,
        private Factory $views,
    ) {}

    /**
     * Send it, or draw the review.
     *
     * @param  Request  $request  The page's form, or the review's.
     * @param  string  $roleId  The role's id, from the path.
     */
    public function __invoke(Request $request, string $roleId): Response|RedirectResponse
    {
        $page = $this->urls->route('admin.roles.show', ['roleId' => $roleId, ...OpenedFrom::keptOrSent($request)]);
        if ($request->request->has(self::BACK)) {
            $request->replace($request->except([self::BACK, self::REVIEWED]));

            return $this->outcome->shownAgain($request, self::FORM, $page);
        }
        $pills = $this->outcome->rowsChanged($request, self::FORM, $page);
        if ($pills !== null) {
            return $pills;
        }
        if (! self::changed($request)) {
            return $this->outcome->done($request, $page, 'Nothing changed');
        }
        if ($this->person->knownNotPermitted('changeRole')) {
            return $this->outcome->notPermitted($request, self::FORM, $page);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'changeRole', self::FORM, $page);
        }
        if (! $request->request->has(self::REVIEWED)) {
            return $this->review($request, $roleId, $page);
        }
        $changed = $this->api->changeRole($roleId, new ChangeRoleRequest(
            name: FormInput::text($request, 'name'),
            permissions: RoleForm::permissions($request),
            needsCertifications: RoleNeeds::sent($request),
        ), $etag);
        if ($changed instanceof Refusal) {
            return $this->outcome->refused($request, $changed, 'changeRole', self::FORM, $page, ['roleId' => $roleId]);
        }

        return $this->outcome->done($request, $page, 'Role saved');
    }

    /**
     * Whether the form was typed otherwise than the page drew it: its name, its permissions as a set, or what
     * the role needs as a set, where the ticks were drawn. A form whose fields were drawn disabled sends no name,
     * and changed nothing.
     *
     * @param  Request  $request  The page's form, or the review's.
     */
    private static function changed(Request $request): bool
    {
        if (! $request->request->has('name')) {
            return false;
        }
        $needs = RoleNeeds::sent($request);

        return FormInput::text($request, 'name') !== FormInput::text($request, self::DRAWN_NAME)
            || self::differ(RoleForm::permissions($request), FormInput::values($request, self::DRAWN_PERMISSIONS))
            || (! $needs instanceof Omitted && self::differ($needs, FormInput::values($request, self::DRAWN_NEEDS)));
    }

    /**
     * Whether two lists differ as sets.
     *
     * @param  list<string>  $one  One list.
     * @param  list<string>  $other  The other.
     */
    private static function differ(array $one, array $other): bool
    {
        return array_diff($one, $other) !== [] || array_diff($other, $one) !== [];
    }

    /**
     * The review a Save leads to, before anything is saved (PRM-7, W-88). A refusal of the preview goes back to
     * the page in the server's words with what was typed; an answer the page cannot read is shown as the refusal
     * `unexpected`.
     *
     * @param  Request  $request  The page's form.
     * @param  string  $roleId  The role's id.
     * @param  string  $page  The role's page.
     */
    private function review(Request $request, string $roleId, string $page): Response|RedirectResponse
    {
        $sent = RoleForm::permissions($request);
        $role = $this->api->readRole($roleId);
        if ($role instanceof Refusal) {
            return $this->responses->refusedPage($role, 'readRole', 'Role');
        }
        $grid = $this->catalogue->grid();
        if ($grid instanceof Refusal) {
            return $this->responses->refusedPage($grid, 'listPermissions', $role->name);
        }
        try {
            $holders = $this->api->listRoleGrants($roleId);
        } catch (UnexpectedAnswer $failure) {
            $holders = UnreadableResponse::of($failure);
        }
        if ($holders instanceof Refusal) {
            return $this->responses->refusedPage($holders, 'listRoleGrants', $role->name);
        }

        $needsSent = RoleNeeds::sent($request);
        $stopping = null;
        $needsNames = [];
        if (! $needsSent instanceof Omitted) {
            try {
                $preview = $this->api->previewRoleNeeds($roleId, new PreviewRoleNeedsRequest($needsSent));
            } catch (UnexpectedAnswer $failure) {
                $preview = UnreadableResponse::of($failure);
            }
            if ($preview instanceof Refusal) {
                return $this->outcome->refused($request, $preview, 'previewRoleNeeds', self::FORM, $page);
            }
            $stopping = RoleNeeds::stopping(array_map(static fn (PersonReference $person): string => $person->name, $preview->stopping));
            $choices = $this->needs->read($role->needsCertifications);
            $needsNames = is_array($choices) ? $choices : RoleNeeds::choices(null, $role->needsCertifications);
        }

        return new Response($this->views->make('admin.roles.review', [
            'role' => $role,
            'name' => FormInput::text($request, 'name'),
            'grid' => $grid,
            'gained' => array_values(array_diff($sent, $role->permissions)),
            'lost' => array_values(array_diff($role->permissions, $sent)),
            'holders' => $holders,
            'needsNow' => array_map(static fn (NeededCertification $one): string => $one->name, $role->needsCertifications),
            'needsAfter' => $needsSent instanceof Omitted ? null : array_values(array_intersect_key($needsNames, array_flip($needsSent))),
            // Compared by the certifications' ids, as sets: an order or a name drawn otherwise is no change.
            'needsChanged' => ! $needsSent instanceof Omitted && self::differ($needsSent, array_map(static fn (NeededCertification $one): string => $one->certificationId, $role->needsCertifications)),
            'stopping' => $stopping,
            'typed' => array_diff_key($request->request->all(), array_flip(['_token', '_method', self::REVIEWED, self::BACK])),
            'action' => $page,
        ])->render());
    }
}

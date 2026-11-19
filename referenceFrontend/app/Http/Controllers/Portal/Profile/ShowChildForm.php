<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Profile;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Portal\PortalAnswers;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\FormFaults;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;

/**
 * `GET /portal/profile/children/{personId}/edit`: the form in which a guardian changes their child's
 * contact details and emergency contact (docs/design.md W-87, PRM-15, `readPerson`), a form's own page,
 * which the child's page opens in a modal over itself and which is a page of its own with script off.
 * Only for a person the guardian's own record names among their children: anyone else is answered as not
 * found, and the API is not asked (SEC-10). While the old member system still keeps the details there is
 * no form, and the browser goes back to the child's page, which says so (MIG-25). A guardian may not read
 * their child's ID checks, so a legal name an ID check accepted is drawn without the check's day.
 */
final readonly class ShowChildForm
{
    /** The page's title. */
    public const string TITLE = 'Edit their details';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  The guardian, and their children.
     * @param  PortalAnswers  $answers  The page when the child is not theirs or the API refuses.
     * @param  Session  $session  What the last form left.
     * @param  UrlGenerator  $urls  The child's page and where the form is sent.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private PortalAnswers $answers,
        private Session $session,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  string  $personId  The child's id, from the path.
     */
    public function __invoke(string $personId): Response|RedirectResponse
    {
        if (! $this->person->isGuardianOf($personId)) {
            return $this->answers->refusedPage(PortalRefusals::notAChild(), 'readPerson', self::TITLE);
        }
        $child = $this->api->readPerson($personId);
        if ($child instanceof Refusal) {
            return $this->answers->refusedPage($child, 'readPerson', self::TITLE);
        }
        $childPage = $this->urls->route('portal.profile.child', ['personId' => $personId]);
        if ($child->inChargeElsewhere === true) {
            return new RedirectResponse($childPage, 303);
        }

        return new Response($this->views->make('portal.profile.edit', [
            'person' => $child,
            'own' => false,
            'acceptedOn' => null,
            'form' => UpdateChild::FORM,
            'action' => $this->urls->route('portal.profile.updateChild', ['personId' => $personId]),
            'back' => $childPage,
            'faults' => FormFaults::fromSession($this->session),
        ])->render());
    }
}

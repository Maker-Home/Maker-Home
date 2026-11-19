<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Profile;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Portal\PortalAnswers;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\FormFaults;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /portal/profile/children/{personId}`: a child's contact details and emergency contact, which their
 * guardian keeps up to date from the guardian's own sign-in (docs/design.md W-87, PRM-15, `readPerson`).
 * The page is offered only for a person the guardian's own record names among their children: anyone
 * else, a household adult the API would let the person read among them, is answered as not found, and the
 * API is not asked (SEC-10). Edit their details opens in the modal, and saving redraws the page's head,
 * which names the child, and the two cards of details in place ({@see self::DETAILS}).
 */
final readonly class ShowChild
{
    /** The parts a change of the child's details redraws: the head with their name, the contact details and the emergency contact. */
    public const string DETAILS = 'childHead profileDetails profileContact';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  The guardian, and their children.
     * @param  PortalAnswers  $answers  The page when the child is not theirs or the API refuses.
     * @param  Session  $session  What the last form left.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private PortalAnswers $answers,
        private Session $session,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  string  $personId  The child's id, from the path.
     */
    public function __invoke(string $personId): Response
    {
        if (! $this->person->isGuardianOf($personId)) {
            return $this->answers->refusedPage(PortalRefusals::notAChild(), 'readPerson', 'Your child');
        }
        $child = $this->api->readPerson($personId);
        if ($child instanceof Refusal) {
            return $this->answers->refusedPage($child, 'readPerson', 'Your child');
        }

        return new Response($this->views->make('portal.profile.child', [
            'child' => $child,
            'faults' => FormFaults::fromSession($this->session),
        ])->render());
    }
}

<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Profile;

use App\ApiClient\Person;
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
 * `GET /portal/profile/edit`: the form that changes one's own contact details and emergency contact
 * (docs/design.md POR-9, `readPerson`), a form's own page, which the profile opens in a modal over itself
 * and which is a page of its own with script off. It starts from the record as it is, or, after a
 * refusal, from what was typed. While the old member system still keeps the details there is no form,
 * and the browser goes back to the profile, which says so (MIG-25).
 */
final readonly class ShowProfileForm
{
    /** The page's title. */
    public const string TITLE = 'Edit your details';

    /**
     * @param  PortalPerson  $person  Whose details they are.
     * @param  PortalAnswers  $answers  The page when the API refuses.
     * @param  Session  $session  What the last form left.
     * @param  UrlGenerator  $urls  The profile and where the form is sent.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private PortalPerson $person,
        private PortalAnswers $answers,
        private Session $session,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     */
    public function __invoke(): Response|RedirectResponse
    {
        $record = $this->person->record();
        if (! $record instanceof Person) {
            return $this->answers->refusedPage($record ?? PortalRefusals::unreadable(), 'readPerson', self::TITLE);
        }
        $profile = $this->urls->route('portal.profile');
        if ($record->inChargeElsewhere === true) {
            return new RedirectResponse($profile, 303);
        }

        return new Response($this->views->make('portal.profile.edit', [
            'person' => $record,
            'own' => true,
            'form' => UpdateProfile::FORM,
            'action' => $this->urls->route('portal.profile.update'),
            'back' => $profile,
            'faults' => FormFaults::fromSession($this->session),
        ])->render());
    }
}

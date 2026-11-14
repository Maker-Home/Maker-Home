<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Profile;

use App\ApiClient\Person;
use App\Services\Portal\PortalAnswers;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\FormFaults;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /portal/profile`: the person's own contact details and emergency contact, to keep up to date
 * (docs/design.md POR-9, `readPerson`). A person under 18 also sees their guardians, each with their name
 * and how to reach them (D186, W-87), and a guardian sees their children, each linked to the page where
 * the guardian keeps that child's details. While the import source is in charge of the details they are
 * shown and not offered to change (MIG-25).
 */
final readonly class ShowProfile
{
    /**
     * @param  PortalPerson  $person  Whose profile it is.
     * @param  PortalAnswers  $answers  The page when the API refuses.
     * @param  Session  $session  What the last form left.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private PortalPerson $person,
        private PortalAnswers $answers,
        private Session $session,
        private Factory $views,
    ) {}

    /**
     * The page.
     */
    public function __invoke(): Response
    {
        $record = $this->person->record();
        if (! $record instanceof Person) {
            return $this->answers->refusedPage($record ?? PortalRefusals::unreadable(), 'readPerson', 'Profile');
        }

        return new Response($this->views->make('portal.profile.show', [
            'person' => $record,
            'faults' => FormFaults::fromSession($this->session),
        ])->render());
    }
}

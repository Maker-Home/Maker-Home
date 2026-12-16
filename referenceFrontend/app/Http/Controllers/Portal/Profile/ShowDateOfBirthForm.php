<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Profile;

use App\ApiClient\Person;
use App\Services\Admin\OrganizationTime;
use App\Services\Portal\PortalPerson;
use App\Services\Portal\PortalResponses;
use App\Support\Admin\FormFaults;
use App\Support\Admin\RecordTags;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Psr\Clock\ClockInterface;

/**
 * `GET /portal/profile/date-of-birth`: the form on which a person gives their own date of birth, once, where
 * their record holds none (docs/design.md PRM-10, PRM-15, `readPerson`), a form's own page, which the profile
 * opens in a modal over itself and which is a page of its own with script off. It is the confirm: it says
 * the day can't be changed later, and no second dialog follows it. Opened where a date is on record, or while
 * the old member system keeps the details (MIG-25), it leads back to the profile. It is saved by
 * {@see SetDateOfBirth}.
 */
final readonly class ShowDateOfBirthForm
{
    /** The page's title. */
    public const string TITLE = 'Add your date of birth';

    /**
     * @param  PortalPerson  $person  Whose date of birth it is.
     * @param  PortalResponses  $responses  The page when the API refuses.
     * @param  Session  $session  What the last form left.
     * @param  UrlGenerator  $urls  The profile and where the form is sent.
     * @param  Factory  $views  Blade.
     * @param  OrganizationTime  $time  The organization's zone, for the latest day the field takes.
     * @param  ClockInterface  $clock  The time now.
     */
    public function __construct(
        private PortalPerson $person,
        private PortalResponses $responses,
        private Session $session,
        private UrlGenerator $urls,
        private Factory $views,
        private OrganizationTime $time,
        private ClockInterface $clock,
    ) {}

    /**
     * The page, or the profile where there is nothing to give.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     */
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $record = $this->person->record();
        if (! $record instanceof Person) {
            return $this->responses->refusedPage($record ?? PortalRefusals::unreadable(), 'readPerson', self::TITLE);
        }
        $back = $this->urls->route('portal.profile');
        if ($record->dateOfBirth !== null || $record->inChargeElsewhere === true) {
            return new RedirectResponse($back);
        }

        return new Response($this->views->make('portal.profile.dateOfBirth', [
            'form' => SetDateOfBirth::FORM,
            'etag' => RecordTags::forForm($request, SetDateOfBirth::FORM, $record->etag),
            'today' => $this->clock->now()->setTimezone($this->time->zone())->format('Y-m-d'),
            'action' => $this->urls->route('portal.profile.dateOfBirth.set'),
            'back' => $back,
            'faults' => FormFaults::fromSession($this->session),
        ])->render());
    }
}

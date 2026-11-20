<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Profile;

use App\ApiClient\ApiClient;
use App\ApiClient\IdentityCheckList;
use App\ApiClient\Person;
use App\Services\Admin\OrganizationTime;
use App\Services\Portal\PortalAnswers;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\FormFaults;
use App\Support\Admin\RecordTags;
use App\Support\IdentityDocuments;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /portal/profile/edit`: the form that changes one's own contact details and emergency contact
 * (docs/design.md POR-9, `readPerson`), a form's own page, which the profile opens in a modal over itself
 * and which is a page of its own with script off. It starts from the record as it is, or, after a
 * refusal, from what was typed. While the old member system still keeps the details, the fields it
 * brings are drawn disabled and the rest can be changed (MIG-25). Where an ID check accepted the
 * legal name (MEM-13), the person's own checks are read for the day of the check that accepted it, which
 * the locked field names.
 */
final readonly class ShowProfileForm
{
    /** The page's title. */
    public const string TITLE = 'Edit your details';

    /**
     * @param  ApiClient  $api  The API, for the person's own ID checks.
     * @param  PortalPerson  $person  Whose details they are.
     * @param  PortalAnswers  $answers  The page when the API refuses.
     * @param  Session  $session  What the last form left.
     * @param  UrlGenerator  $urls  The profile and where the form is sent.
     * @param  OrganizationTime  $time  The organization's time zone, which the check's day is in.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private PortalAnswers $answers,
        private Session $session,
        private UrlGenerator $urls,
        private OrganizationTime $time,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     */
    public function __invoke(Request $request): Response
    {
        $record = $this->person->record();
        if (! $record instanceof Person) {
            return $this->answers->refusedPage($record ?? PortalRefusals::unreadable(), 'readPerson', self::TITLE);
        }
        $profile = $this->urls->route('portal.profile');

        return new Response($this->views->make('portal.profile.edit', [
            'person' => $record,
            'own' => true,
            'acceptedOn' => $this->acceptedOn($record),
            'form' => UpdateProfile::FORM,
            'etag' => RecordTags::forForm($request, UpdateProfile::FORM, $record->etag),
            'action' => $this->urls->route('portal.profile.update'),
            'back' => $profile,
            'faults' => FormFaults::fromSession($this->session),
        ])->render());
    }

    /**
     * The day, in the organization's time zone, of the ID check that accepted the person's legal name:
     * null where it is not locked, or their checks could not be read.
     *
     * @param  Person  $record  The person's own record.
     */
    private function acceptedOn(Person $record): ?string
    {
        if ($record->legalNameLocked !== true) {
            return null;
        }
        $checks = $this->api->listIdentityChecks($record->id);

        return $checks instanceof IdentityCheckList
            ? IdentityDocuments::accepting($record, $checks->items)?->checkedAt->setTimezone($this->time->zone())->format('j M Y')
            : null;
    }
}

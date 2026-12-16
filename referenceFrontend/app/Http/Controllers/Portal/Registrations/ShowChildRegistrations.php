<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Registrations;

use App\ApiClient\DocumentSummary;
use App\ApiClient\LinkedRegistration;
use App\ApiClient\PersonReference;
use App\ApiClient\ProgramLink;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\Registration;
use App\ApiClient\RegistrationList;
use App\ApiClient\RegistrationNoShow;
use App\ApiClient\RegistrationRestsOn;
use App\ApiClient\RegistrationState;
use App\ApiClient\SessionLink;
use App\Http\Controllers\Portal\NoShows\NoShowAppealForm;
use App\Http\Controllers\Public\Sessions\Guests;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Services\Portal\PortalPerson;
use App\Services\Portal\PortalResponses;
use App\Services\Sessions\SessionDocumentsToSign;
use App\Support\Addresses\Addresses;
use App\Support\Admin\FormFaults;
use App\Support\Admin\Lists\ListBars;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListReader;
use App\Support\Admin\Lists\ListRegistry;
use App\Support\Portal\NoShowAppealWords;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Psr\Clock\ClockInterface;

/**
 * `GET /portal/profile/children/{personId}/registrations`: a guardian's page of their child's
 * registrations (docs/design.md POR-8, EVT-22), reached from the child's page and from My registrations.
 * It draws the child's registrations as the server lists them to the guardian (`listPersonRegistrations`
 * with the child's id), a page at a time, with the lines My registrations draws: first those of the page
 * that have not started, with when they start and how they stand, then the past and canceled ones, each
 * with how it stands, "Checked in", "Completed", "No-show" or "Excused". A registration of which the
 * server names something still to sign for the child (the registration's `toSign`), coming up or under
 * way among the past, says "Still to sign:" with each by its title and Sign for {child}, which opens the
 * guardian's page that signs it.
 *
 * Under a no-show, Appeal while its last day to appeal has not passed and no appeal of it is on file,
 * which opens the same modal as My registrations and redraws the page's registrations when it closes
 * ({@see self::LIST}), or the appeal's status in words once one is on file; on a missed class that is the
 * warning (the first counted no-show, not yet acknowledged), Acknowledge ({@see AcknowledgeChildNoShow}),
 * acting in place. Cancel, a new pass and the calendar feed are the child's own on their own page and are
 * not drawn here.
 *
 * The page is offered only for a person the guardian's own record names among their children; anyone else,
 * the person signed in among them, is refused as the API refuses a person not
 * reached, and the list is not asked. Where the server answers the list not found or refuses it at the records (the person is no longer their child, or has turned 18), the
 * page is answered the same way, with the same words and nothing of the person.
 */
final readonly class ShowChildRegistrations
{
    /** The part a page of the list, Appeal and Acknowledge redraw: the child's registrations. */
    public const string LIST = 'childRegistrations';

    /** The page's title where the child is not the guardian's. */
    private const string REFUSED_TITLE = 'Your child';

    /**
     * @param  RegistrationsReader  $reader  The child's registrations.
     * @param  PortalPerson  $person  The guardian, and their children.
     * @param  PortalResponses  $responses  The page when the child is not theirs.
     * @param  RefusalsForPeople  $refusals  A refusal of the list, as the page shows it.
     * @param  Session  $sessionStore  What the last press left.
     * @param  ClockInterface  $clock  Now, against each start and each last day to appeal.
     * @param  OrganizationTime  $organization  The time zone every time is shown in.
     * @param  ListRegistry  $lists  The registered lists, this one among them.
     * @param  ListBars  $bars  The list's bar.
     * @param  UrlGenerator  $urls  Each session's page, and the appeal's.
     * @param  Addresses  $addresses  The pages of a program and of a session.
     * @param  Factory  $views  Blade.
     * @param  SessionDocumentsToSign  $toSign  What the child still has to sign of each, with the guardian's page that signs it.
     */
    public function __construct(
        private RegistrationsReader $reader,
        private PortalPerson $person,
        private PortalResponses $responses,
        private RefusalsForPeople $refusals,
        private Session $sessionStore,
        private ClockInterface $clock,
        private OrganizationTime $organization,
        private ListRegistry $lists,
        private ListBars $bars,
        private UrlGenerator $urls,
        private Addresses $addresses,
        private Factory $views,
        private SessionDocumentsToSign $toSign,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the page of the list in its query.
     * @param  string  $personId  The child's id, from the path.
     */
    public function __invoke(Request $request, string $personId): Response|RedirectResponse
    {
        $child = $this->child($personId);
        if ($child === null) {
            return $this->responses->refusedPage(PortalRefusals::notAChild(), 'listPersonRegistrations', self::REFUSED_TITLE);
        }
        $registrations = $this->lists->named(RegistrationsList::CHILD, RegistrationsList::OPERATION);
        $query = $this->bars->shownOnly($registrations, ListReader::read($registrations, $request->query->all(), [RegistrationsList::CHILD_FIELD => $personId]));
        $mended = $this->bars->mended($registrations, $request->query->all(), $query, null);
        if ($mended !== null) {
            return new RedirectResponse($mended, 303);
        }
        $list = $this->reader->of($personId, $query->get(ListDeclaration::CURSOR), RegistrationsList::attendanceOf($query), RegistrationsList::sortOf($query));
        if ($list instanceof Refusal && in_array($list->error->code, [RefusalCode::NotFound->value, RefusalCode::PermissionMissing->value], true)) {
            return $this->responses->refusedPage(PortalRefusals::notAChild(), 'listPersonRegistrations', self::REFUSED_TITLE);
        }

        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        $zone = $this->organization->zone();
        $items = $list instanceof RegistrationList ? $list->items : [];
        $coming = array_values(array_filter($items, static fn (Registration $registration): bool => self::isComing($registration, $now)));
        $appeals = [];
        $acknowledge = [];
        foreach ($items as $registration) {
            $appeals[$registration->id] = ['offered' => NoShowAppealWords::offered($registration->noShow, $now), 'status' => NoShowAppealWords::status($registration->noShow)];
            if (self::isWarning($registration->noShow)) {
                $acknowledge[$registration->id] = $this->urls->route('portal.profile.child.noShowAcknowledgment', ['personId' => $personId, 'registrationId' => $registration->id]);
            }
        }

        return new Response($this->views->make('portal.registrations.child', [
            'child' => $child,
            'title' => $child->name.'\'s registrations',
            'coming' => array_map(fn (Registration $registration): array => $this->comingLine($registration, $personId, $zone), $coming),
            'earlier' => array_values(array_filter($items, static fn (Registration $registration): bool => ! self::isComing($registration, $now))),
            'nextCursor' => $list instanceof RegistrationList ? $list->nextCursor : null,
            'listPage' => $list instanceof RegistrationList ? $list : null,
            'bar' => $this->bars->bar($registrations, $query),
            'filtered' => array_diff_key($query->withoutPage(), [ListDeclaration::SORT => true, RegistrationsList::CHILD_FIELD => true]) !== [],
            'kept' => array_diff_key($query->withoutPage(), [RegistrationsList::CHILD_FIELD => true]),
            'refused' => $list instanceof Refusal ? $this->refusals->forPerson($list, 'listPersonRegistrations') : null,
            'faults' => FormFaults::fromSession($this->sessionStore),
            'appeals' => $appeals,
            'appealCarried' => [NoShowAppealForm::FROM => NoShowAppealForm::FROM_CHILD, NoShowAppealForm::PERSON => $personId],
            'acknowledge' => $acknowledge,
            'signs' => array_combine(array_map(static fn (Registration $registration): string => $registration->id, $items), array_map(fn (Registration $registration): array => $this->toSign->ofRegistration($registration, $personId), $items)),
            'signWords' => 'Sign for '.$child->name,
        ])->render());
    }

    /**
     * The child the guardian's own record names by this id; null where it names none.
     *
     * @param  string  $personId  The id from the path.
     */
    private function child(string $personId): ?PersonReference
    {
        foreach ($this->person->children() as $child) {
            if ($child->id === $personId) {
                return $child;
            }
        }

        return null;
    }

    /**
     * One registration of what is coming up, as its line says it: its session, when it starts, whether its
     * payment is going through, how many it brings, what it rests on and what rests on it, the
     * documents its class's program carries that the server gives (CNT-7), and what the child still has
     * to sign of it, as the registration's `toSign` names it (AGR-5), each by its title with the
     * guardian's page that signs it for the child; empty where the server names nothing, or tells the
     * guardian nothing of it.
     *
     * @param  Registration  $registration  The registration.
     * @param  string  $personId  The child's id.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     * @return array{registrationId: string, title: string, href: string, when: string, paying: bool, bringing: ?string, restsOn: list<RegistrationRestsOn>, linked: list<LinkedRegistration>, documents: list<DocumentSummary>, programLinks: list<ProgramLink>, links: list<SessionLink>, toSign: list<array{title: string, href: string}>, messageOpen: bool, messagesUntil: ?\DateTimeImmutable, messageCount: int}
     */
    private function comingLine(Registration $registration, string $personId, \DateTimeZone $zone): array
    {
        return [
            'registrationId' => $registration->id,
            'title' => $registration->session->name,
            'href' => $this->addresses->sessionById($registration->session->id),
            'when' => $registration->sessionStartsAt->setTimezone($zone)->format('D j F, g:i a'),
            'paying' => $registration->state === RegistrationState::AwaitingPayment,
            'bringing' => Guests::words($registration->guestCount),
            'restsOn' => $registration->restsOn,
            'linked' => $registration->linked,
            'documents' => $registration->documents ?? [],
            'programLinks' => $registration->programLinks ?? [],
            'links' => $registration->links ?? [],
            'toSign' => $this->toSign->ofRegistration($registration, $personId),
            'messageOpen' => $registration->mayMessage,
            'messagesUntil' => $registration->mayMessageUntil,
            'messageCount' => $registration->messageCount,
        ];
    }

    /**
     * Whether a registration is coming up: it is not canceled and its session has not started.
     *
     * @param  Registration  $registration  The registration.
     * @param  \DateTimeImmutable  $now  Now.
     */
    private static function isComing(Registration $registration, \DateTimeImmutable $now): bool
    {
        return $registration->state !== RegistrationState::Canceled
            && $registration->sessionStartsAt > $now;
    }

    /**
     * Whether a no-show is the warning still to acknowledge (docs/design.md EVT-21): the first that counts,
     * not excused and not acknowledged, as the server answers it.
     *
     * @param  ?RegistrationNoShow  $noShow  The registration's no-show; null where it is none.
     */
    private static function isWarning(?RegistrationNoShow $noShow): bool
    {
        return $noShow !== null && $noShow->counts === true && $noShow->step === 1 && $noShow->acknowledgedAt === null && $noShow->excusedAt === null;
    }
}

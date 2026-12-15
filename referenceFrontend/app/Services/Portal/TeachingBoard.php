<?php

declare(strict_types=1);

namespace App\Services\Portal;

use App\ApiClient\ApiPool;
use App\ApiClient\CurrentToken;
use App\ApiClient\InstructorApplication;
use App\ApiClient\InstructorApplicationList;
use App\ApiClient\InstructorApplicationStatus;
use App\ApiClient\PendingCall;
use App\ApiClient\Program;
use App\ApiClient\ProgramList;
use App\ApiClient\Refusal;
use App\ApiClient\TeachingOffer;
use App\ApiClient\TeachingOfferStatus;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Support\Api\ShownRefusal;
use App\Support\Portal\OpenInstructorApplication;
use App\Support\Portal\OpenTeachingOffer;
use App\Support\Portal\ProgramCard;
use App\Support\Portal\ProgramNeedingTeachers;
use App\Support\Portal\TaughtProgram;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Contracts\Routing\UrlGenerator;

/**
 * What the instructor's card Programs you teach on the page of classes reads (docs/design.md POR-12,
 * EVT-18, CERT-11): the programs whose list of instructors the person is on (`listPrograms` with their own
 * id as `instructorId`), each active or not, and, where there is any, their open offers to teach
 * (`listPersonTeachingOffers`), each under the row of its program with Withdraw. The card is not drawn
 * where the person is on no program's list, or who is calling cannot be read. A refused read of the
 * programs is the card's refusal; a refused read of the offers is drawn over its rows.
 *
 * What every person reads there (EVT-41): the organization's own words about teaching (readOrganization's
 * `aboutTeaching`, read as every page reads the organization), the programs that need more instructors
 * (`listPrograms` with `needsMoreInstructors`), each as {@see ProgramNeedingTeachers} draws it,
 * and the person's open applications to teach (`listPersonInstructorApplications`). A refused read of
 * the programs or of the applications is the refusal of its card.
 */
#[Scoped]
final class TeachingBoard
{
    /** The most programs, and the most open offers, read. */
    public const int MOST = 100;

    /** @var ?PendingCall<ProgramList> The programs the person teaches, asked; null until they are. */
    private ?PendingCall $askedPrograms = null;

    /** @var ?PendingCall<ProgramList> The programs needing more instructors, asked; null until they are. */
    private ?PendingCall $askedNeeding = null;

    /** @var ?PendingCall<InstructorApplicationList> The person's open applications, asked; null until they are. */
    private ?PendingCall $askedApplications = null;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  PortalPerson  $person  Who is signed in.
     * @param  OrganizationTime  $organization  The time zone every time is shown in.
     * @param  RefusalsForPeople  $refusals  A refusal as a page shows it.
     * @param  UrlGenerator  $urls  The rows' forms and presses.
     */
    public function __construct(
        private readonly ApiPool $pool,
        private readonly PortalPerson $person,
        private readonly OrganizationTime $organization,
        private readonly RefusalsForPeople $refusals,
        private readonly UrlGenerator $urls,
    ) {}

    /**
     * Ask, in the request's pool and once, for what the board draws: the person's own programs, the programs
     * needing more instructors and the person's open applications, so a page sends them with its other reads.
     */
    public function ask(): void
    {
        $token = $this->person->token();
        if ($this->askedPrograms !== null || ! $token instanceof CurrentToken) {
            return;
        }
        $this->askedPrograms = $this->pool->listPrograms(instructorId: $token->person->id, limit: self::MOST);
        $this->askedNeeding = $this->pool->listPrograms(needsMoreInstructors: true, limit: self::MOST);
        $this->askedApplications = $this->pool->listPersonInstructorApplications($token->person->id, status: InstructorApplicationStatus::Open, limit: self::MOST);
    }

    /**
     * Programs you teach: its rows, the refusal of its read, or null where it is not drawn; and the refusal
     * of the read of the person's open offers, or null.
     *
     * @return array{programs: list<TaughtProgram>|ShownRefusal|null, offersRefused: ?ShownRefusal}
     */
    public function cards(): array
    {
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return ['programs' => null, 'offersRefused' => null];
        }
        $programs = ($this->askedPrograms ?? $this->pool->listPrograms(instructorId: $token->person->id, limit: self::MOST))->answer();
        if ($programs instanceof Refusal) {
            return ['programs' => $this->refusals->forPerson($programs, 'listPrograms'), 'offersRefused' => null];
        }
        if ($programs->items === []) {
            return ['programs' => null, 'offersRefused' => null];
        }
        $offers = $this->pool->listPersonTeachingOffers($token->person->id, status: TeachingOfferStatus::Open, limit: self::MOST)->answer();
        if ($offers instanceof Refusal) {
            return ['programs' => $this->taught($programs->items, []), 'offersRefused' => $this->refusals->forPerson($offers, 'listPersonTeachingOffers')];
        }

        return ['programs' => $this->taught($programs->items, array_values(array_filter($offers->items, static fn (TeachingOffer $offer): bool => $offer->status === TeachingOfferStatus::Open))), 'offersRefused' => null];
    }

    /**
     * The lines of the organization's words about teaching, as it wrote them; empty while none are
     * written or the organization cannot be read.
     *
     * @return list<string>
     */
    public function aboutTeaching(): array
    {
        $about = $this->organization->organization()?->aboutTeaching;

        return $about === null || trim($about) === '' ? [] : explode("\n", str_replace(["\r\n", "\r"], "\n", rtrim($about, "\r\n")));
    }

    /**
     * The cards of "Programs that need teachers", in the order listed, a program the person teaches
     * actively left out; the refusal of its read; or null where who is calling cannot be read.
     *
     * @return list<ProgramNeedingTeachers>|ShownRefusal|null
     */
    public function programsNeedingTeachers(): array|ShownRefusal|null
    {
        if (! $this->person->token() instanceof CurrentToken) {
            return null;
        }
        $programs = ($this->askedNeeding ?? $this->pool->listPrograms(needsMoreInstructors: true, limit: self::MOST))->answer();
        if ($programs instanceof Refusal) {
            return $this->refusals->forPerson($programs, 'listPrograms');
        }
        $cards = [];
        foreach ($programs->items as $program) {
            $card = ProgramNeedingTeachers::of(
                $program,
                $this->urls->route('portal.teaching.programs.instructor', ['programId' => $program->id]),
            );
            if ($card !== null) {
                $cards[] = $card;
            }
        }

        return $cards;
    }

    /**
     * The rows of "Your applications": the person's open applications to teach; the refusal of its read;
     * or null where who is calling cannot be read.
     *
     * @return list<OpenInstructorApplication>|ShownRefusal|null
     */
    public function applications(): array|ShownRefusal|null
    {
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return null;
        }
        $applications = ($this->askedApplications ?? $this->pool->listPersonInstructorApplications($token->person->id, status: InstructorApplicationStatus::Open, limit: self::MOST))->answer();
        if ($applications instanceof Refusal) {
            return $this->refusals->forPerson($applications, 'listPersonInstructorApplications');
        }
        $zone = $this->organization->zone();

        return array_values(array_map(fn (InstructorApplication $application): OpenInstructorApplication => new OpenInstructorApplication(
            $application->program->name,
            $application->note,
            $application->createdAt->setTimezone($zone)->format(ProgramCard::DAY),
            $this->urls->route('portal.teaching.applications.withdraw', ['instructorApplicationId' => $application->id]),
            $application->id,
            $application->etag,
        ), array_filter($applications->items, static fn (InstructorApplication $application): bool => $application->status === InstructorApplicationStatus::Open)));
    }

    /**
     * The rows of Programs you teach.
     *
     * @param  list<Program>  $programs  The programs the person is an instructor of.
     * @param  list<TeachingOffer>  $offers  The person's open offers.
     * @return list<TaughtProgram>
     */
    private function taught(array $programs, array $offers): array
    {
        $zone = $this->organization->zone();

        return array_map(fn (Program $program): TaughtProgram => new TaughtProgram(
            $program->name,
            $program->yours?->instructor?->active === true,
            $this->urls->route('portal.teaching.programs.instructor', ['programId' => $program->id]),
            $this->urls->route('portal.teaching.programs.text', ['programId' => $program->id]),
            $program->yours?->instructor !== null,
            $this->urls->route('portal.classes.program', ['programId' => $program->id]),
            array_values(array_map(fn (TeachingOffer $offer): OpenTeachingOffer => OpenTeachingOffer::of(
                $offer,
                $this->urls->route('portal.teaching.offers.withdraw', ['teachingOfferId' => $offer->id]),
                $zone,
            ), array_filter($offers, static fn (TeachingOffer $offer): bool => $offer->program->id === $program->id))),
        ), $programs);
    }
}

<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Enums\Sessions\SessionPlaceType;
use App\Enums\Sessions\SessionRegistration;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Models\Sessions\Session;
use App\Services\Programs\Programs;
use App\Services\Sessions\SessionRepository;
use App\Support\Refusal;
use App\Support\Sessions\ProgramDetails;
use App\Support\Sessions\SessionPlaceInput;
use Psr\Clock\ClockInterface;

/**
 * What the browser specs of one session's own page build on (docs/codingStandards.md, Browser tests;
 * docs/design.md EVT-2, EVT-12, EVT-28): one session of each state the page draws, each made through the
 * events part's services as an operation would make it, from the clock, under placeholder names; and a
 * member in good standing and a person with no membership, each signing in with a password.
 *
 * Every call makes areas, a category and programs of its own, each name with a random tail through the
 * fixtures it leans on, so what one spec makes never meets what another made and no two sessions clash in
 * an area. The caller sets who is acting, as with {@see SessionFixture}.
 */
final readonly class PublicSessionScreensFixture
{
    /**
     * @param  AreaFixture  $areas  The areas.
     * @param  CategoryFixture  $categories  The categories.
     * @param  ProgramFixture  $programs  The programs' shapes.
     * @param  Programs  $programsPart  Answers a program's facts.
     * @param  SessionFixture  $sessions  The sessions.
     * @param  SessionRepository  $repository  Cancels one.
     * @param  SignInPagesFixture  $signIns  People who sign in with a password.
     * @param  MembershipFixture  $memberships  A membership in good standing.
     * @param  ClockInterface  $clock  Now, from which every session is placed.
     */
    public function __construct(
        private AreaFixture $areas,
        private CategoryFixture $categories,
        private ProgramFixture $programs,
        private Programs $programsPart,
        private SessionFixture $sessions,
        private SessionRepository $repository,
        private SignInPagesFixture $signIns,
        private MembershipFixture $memberships,
        private ClockInterface $clock,
    ) {}

    /**
     * One event of each state the session's page draws, from tomorrow on: a class for everyone with two
     * prices and a materials fee; a class for everyone that is free for members; an open night nobody
     * registers for; an event at a place elsewhere that a person just comes to; a long evening class;
     * a class for members; a class that was canceled, with its reason; a draft; and a private
     * booking of an area.
     *
     * @return array{twoPriceClass: Session, freeForMembers: Session, openNight: Session, elsewhere: Session, longClass: Session, forMembers: Session, canceled: Session, draft: Session, privateBooking: Session}
     *
     * @throws \LogicException When the part refuses a session or the canceling.
     */
    public function events(): array
    {
        $area = $this->areas->area('Area one');
        $classroom = $this->areas->area('Area two');
        $category = $this->categories->category('Sample category');
        $twoPrices = $this->getDetails($this->programs->withTwoPrices(2000, 3500, 1500, 8));
        $freeForMembers = $this->getDetails($this->programs->withTwoPrices(0, 4000, 0, 8));
        $membersProgram = $this->getDetails($this->programs->forMembers(6, 0));
        $day = fn (int $days, int $hour): \DateTimeImmutable => \DateTimeImmutable::createFromInterface($this->clock->now())
            ->setTimezone(new \DateTimeZone('UTC'))->setTime($hour, 0)->modify("+{$days} days");
        $canceled = $this->sessions->event('Canceled class', [$category], SessionFixture::area($area), $day(6, 18), ['programId' => $twoPrices->id]);
        $canceled = $this->repository->cancel($canceled, 'The instructor is unwell.');
        if ($canceled instanceof Refusal) {
            throw new \LogicException("The sample canceling was refused: {$canceled->devMessage}");
        }

        return [
            'twoPriceClass' => $this->sessions->twoPriceClass($area, $category, $twoPrices, $day(1, 18)),
            'freeForMembers' => $this->sessions->event('Sample class', [$category], SessionFixture::area($area), $day(2, 14), ['programId' => $freeForMembers->id]),
            'openNight' => $this->sessions->openNights($area, $category, $day(3, 22), 1)[0],
            'elsewhere' => $this->sessions->event('Outside fair', [$category], new SessionPlaceInput(SessionPlaceType::Elsewhere, words: 'The parking lot'), $day(4, 15), ['registration' => SessionRegistration::None, 'description' => 'A fair nearby, out in the parking lot. Just come.']),
            'longClass' => $this->sessions->event('Long evening class', [$category], SessionFixture::area($classroom), $day(1, 22), ['programId' => $twoPrices->id], 150),
            'forMembers' => $this->sessions->membersClass($classroom, $category, $membersProgram, $day(2, 18)),
            'canceled' => $canceled,
            'draft' => $this->sessions->event('Draft class', [$category], SessionFixture::area($area), $day(5, 18), ['programId' => $twoPrices->id], publish: false),
            'privateBooking' => $this->sessions->privateBooking($classroom, $category, $day(5, 12)),
        ];
    }

    /**
     * A member who signs in with a password and holds a membership in good standing today.
     *
     * @param  string  $password  Their password, long enough for any account.
     * @return array{person: Person, address: string, membership: Membership}
     */
    public function member(string $password): array
    {
        $made = $this->signIns->withPassword($password);

        return [...$made, 'membership' => $this->memberships->inGoodStanding(null, $made['person'])];
    }

    /**
     * A person who signs in with a password and holds no membership: a nonmember, outside the audience
     * of a session for members.
     *
     * @param  string  $password  Their password, long enough for any account.
     * @return array{person: Person, address: string}
     */
    public function nonmember(string $password): array
    {
        return $this->signIns->withPassword($password);
    }

    /**
     * A program's facts, as the events part reads them.
     *
     * @param  Program  $program  The program.
     *
     * @throws \LogicException When the program is not on record.
     */
    private function getDetails(Program $program): ProgramDetails
    {
        return $this->programsPart->find($program->public_id) ?? throw new \LogicException('The sample program is not on record.');
    }
}

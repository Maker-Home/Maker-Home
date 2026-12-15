<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Contracts\Sessions\ProgramRepository;
use App\Enums\Sessions\ProgramAudience;
use App\Enums\Sessions\SessionPlaceType;
use App\Enums\Sessions\SessionRegistration;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Models\Sessions\Session;
use App\Services\Sessions\SessionRepository;
use App\Support\Refusal;
use App\Support\Sessions\ProgramDetails;
use App\Support\Sessions\SessionPlaceInput;
use Psr\Clock\ClockInterface;

/**
 * What the browser specs of the calendar build on (docs/codingStandards.md, Browser tests; docs/design.md
 * EVT-2, EVT-28, POR-8): a calendar shaped like today's mix, from tomorrow on by the clock given, each
 * session made through the events part's services as an operation would make it, under placeholder words.
 *
 * Today's mix ({@see SessionFixture::todaysMix()}): an open night every week that nobody registers for, a
 * class for members with four seats, a class with two prices and a materials fee, a free public meetup
 * every other week, a members' social, two work days, an online class and a private booking. With it: a
 * second class for members with six seats and a price, a long class of two and a half hours, a night
 * that was canceled, and a fair at a place elsewhere that a person just comes to. Areas, categories and programs are
 * new for each call, with a random tail on every name, so what one spec makes never meets another's, and
 * nothing clashes with what another made. A category no session names gives a calendar that matches
 * nothing. The caller sets who is acting.
 */
final readonly class PublicCalendarScreensFixture
{
    /** The reason the canceled night gives. */
    public const string CANCEL_REASON = 'The room is closed that night.';

    /** The words of the place elsewhere. */
    public const string ELSEWHERE = 'At a hall across town';

    /**
     * @param  AreaFixture  $areas  The areas.
     * @param  CategoryFixture  $categories  The categories.
     * @param  ProgramFixture  $programs  The programs.
     * @param  ProgramRepository  $programRepository  A program's facts, as the events part reads them.
     * @param  SessionFixture  $sessions  The sessions.
     * @param  SessionRepository  $repository  Cancels the canceled night.
     * @param  PortalGroundScreensFixture  $portal  A member who signs in.
     * @param  ClockInterface  $clock  Today.
     */
    public function __construct(
        private AreaFixture $areas,
        private CategoryFixture $categories,
        private ProgramFixture $programs,
        private ProgramRepository $programRepository,
        private SessionFixture $sessions,
        private SessionRepository $repository,
        private PortalGroundScreensFixture $portal,
        private ClockInterface $clock,
    ) {}

    /**
     * The calendar, from tomorrow on: the two categories, each by its id and its name, and every session
     * made, by what it is.
     *
     * @return array{category: array{id: string, name: string}, otherCategory: array{id: string, name: string}, openNights: list<Session>, membersClass: Session, twoPriceClass: Session, meetups: list<Session>, membersSocial: Session, workDays: list<Session>, onlineClass: Session, privateBooking: Session, pricedMembersClass: Session, longClass: Session, canceledNight: Session, fairElsewhere: Session}
     *
     * @throws \LogicException When the part refuses one.
     */
    public function calendar(): array
    {
        $from = \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC'))->setTime(0, 0);
        $area = $this->areas->area('Area one');
        $classroom = $this->areas->area('Area two');
        $category = $this->categories->category('Sample category');
        $other = $this->categories->category('Another category');
        $twoPrices = $this->getDetails($this->programs->withTwoPrices());
        $mix = $this->sessions->todaysMix($area, $classroom, $category, $this->getDetails($this->programs->forMembers(4)), $twoPrices, $from);
        $canceled = $this->sessions->event('Canceled night', [$other], SessionFixture::area($area), $from->modify('+9 days 18 hours'), ['registration' => SessionRegistration::None]);
        $canceled = $this->repository->cancel($canceled, self::CANCEL_REASON);
        if ($canceled instanceof Refusal) {
            throw new \LogicException("The canceled night was refused: {$canceled->devMessage}");
        }

        return [
            'category' => ['id' => $category->id, 'name' => $category->name],
            'otherCategory' => ['id' => $other->id, 'name' => $other->name],
            ...$mix,
            'pricedMembersClass' => $this->sessions->event('Safety class two', [$category], SessionFixture::area($classroom), $from->modify('+10 days 18 hours'), ['programId' => $this->getDetails($this->programs->forMembers(6, 1000))->id, 'audience' => ProgramAudience::Members]),
            'longClass' => $this->sessions->event('Long class', [$category, $other], SessionFixture::area($classroom), $from->modify('+8 days 18 hours'), ['programId' => $twoPrices->id], 150),
            'canceledNight' => $canceled,
            'fairElsewhere' => $this->sessions->event('Fair elsewhere', [$other], new SessionPlaceInput(SessionPlaceType::Elsewhere, words: self::ELSEWHERE), $from->modify('+11 days 10 hours'), ['registration' => SessionRegistration::None]),
        ];
    }

    /**
     * A category that no session names, so the calendar filtered by it matches nothing.
     *
     * @return array{id: string, name: string}
     */
    public function categoryWithNothing(): array
    {
        $category = $this->categories->category('Sample category');

        return ['id' => $category->id, 'name' => $category->name];
    }

    /**
     * A member who signs in with a password and holds a membership in good standing today, who sees the
     * sessions for members.
     *
     * @param  string  $password  Their password, long enough for any account.
     * @return array{person: Person, address: string, membership: Membership}
     */
    public function member(string $password): array
    {
        return $this->portal->member($password);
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
        return $this->programRepository->find($program->public_id) ?? throw new \LogicException('The sample program is not on record.');
    }
}

<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Contracts\RandomSource;
use App\Enums\Sessions\SessionRegistration;
use App\Models\Programs\Program;
use App\Models\Sessions\Session;
use Psr\Clock\ClockInterface;

/**
 * What the browser specs of the admins' event screens build on (docs/codingStandards.md, Browser tests;
 * docs/design.md W-39, W-54, EVT-15): an area, a category and a program with two prices, which the spec
 * schedules a class of through the screens, and a published open night that nobody registers for, which
 * the spec repeats weekly through the screens. Each is made through the services an operation calls,
 * with every time taken from the clock, and every name carries a random tail through the fixtures it
 * leans on, so what one spec makes never meets what another made. The caller sets who is acting.
 */
final readonly class AdminSessionsScreensFixture
{
    /** How far ahead of now the open night meets, so it is on the coming weeks of the calendar. */
    private const string OPEN_NIGHT_AHEAD = '+2 days';

    /** How long the open night lasts. */
    private const int OPEN_NIGHT_MINUTES = 180;

    /**
     * @param  AreaFixture  $areas  The areas.
     * @param  CategoryFixture  $categories  The categories.
     * @param  ProgramFixture  $programs  The programs.
     * @param  SessionFixture  $sessions  The sessions.
     * @param  RandomSource  $random  The tail of the open night's title.
     * @param  ClockInterface  $clock  Now.
     */
    public function __construct(
        private AreaFixture $areas,
        private CategoryFixture $categories,
        private ProgramFixture $programs,
        private SessionFixture $sessions,
        private RandomSource $random,
        private ClockInterface $clock,
    ) {}

    /**
     * An area, a category and a program with a member's and a nonmember's price, each as its public id and
     * its name, which a spec picks on the session form.
     *
     * @return array{area: array{publicId: string, name: string}, category: array{publicId: string, name: string}, program: array{publicId: string, name: string}}
     */
    public function ground(): array
    {
        $area = $this->areas->area();
        $category = $this->categories->category();
        $program = $this->programs->withTwoPrices();

        return [
            'area' => ['publicId' => $area->id, 'name' => $area->name],
            'category' => ['publicId' => $category->id, 'name' => $category->name],
            'program' => self::named($program),
        ];
    }

    /**
     * A published open night that nobody registers for, for everyone and free, in an area of its own,
     * two days from now on the hour; a spec repeats it.
     *
     * @return array{event: Session, title: string, area: string, categoryId: string}
     *
     * @throws \LogicException When the events part refuses it.
     */
    public function openNight(): array
    {
        $area = $this->areas->area();
        $title = 'Open night '.bin2hex($this->random->bytes(4));
        $now = \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC'));
        $start = $now->modify(self::OPEN_NIGHT_AHEAD)->setTime((int) $now->format('H'), 0);
        $category = $this->categories->category();
        $session = $this->sessions->event($title, [$category], SessionFixture::area($area), $start, ['registration' => SessionRegistration::None], self::OPEN_NIGHT_MINUTES);

        return ['event' => $session, 'title' => $title, 'area' => $area->name, 'categoryId' => $category->id];
    }

    /**
     * A program as its public id and its name.
     *
     * @param  Program  $program  The program.
     * @return array{publicId: string, name: string}
     */
    private static function named(Program $program): array
    {
        return ['publicId' => $program->public_id, 'name' => $program->name];
    }
}

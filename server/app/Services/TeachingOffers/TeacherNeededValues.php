<?php

declare(strict_types=1);

namespace App\Services\TeachingOffers;

use App\Enums\Catalogue\HookName;
use App\Models\Programs\Program;
use App\Models\Sessions\Session;
use App\Services\Demand\Demand;
use App\Services\Sessions\SessionDays;
use App\Services\Sessions\SessionRules;
use App\Services\SignInPages\FrontendHome;
use App\Support\FrontendLinks;
use App\Support\FrontendPaths;
use App\Support\Hooks\HookAnnouncement;

/**
 * What a notice of a teacher being needed says (docs/design.md EVT-18, SLK-5, SLK-8, SLK-9): the program's
 * name, and how many people want it, or the session's title and day, and the address of the Teaching page,
 * where an instructor signs in and offers to teach. Both the notice to the program's instructors and the
 * post to the channels an admin chose read them here, so the two say the same. The hook is read as it
 * stands now: a retired program, a program that needs no teacher any more, or a class that needs none, gives
 * nothing to say. The demand is a number and names nobody who asked.
 */
final readonly class TeacherNeededValues
{
    /** The parameter that names the program. */
    public const string PROGRAM = 'program';

    /** The parameter that gives how many people want the program. */
    public const string WANTED = 'wanted';

    /** The parameter that names the class. */
    public const string CLASS_TITLE = 'class';

    /** The parameter that gives the class's first day. */
    public const string DAY = 'day';

    /** The parameter that gives the address of the page where an instructor offers to teach. */
    public const string LINK = 'link';

    /** The path of the Teaching page on the member's side, where an instructor offers to teach what needs a teacher, under the frontend's address. */
    public const string BOARD_PATH = FrontendPaths::PORTAL_TEACHING;

    /** How a day is written in the notice. */
    private const string DAY_WORDS = 'l, F j, Y';

    /**
     * @param  TeacherNeeds  $needs  Whether the class still needs a teacher, and its first start.
     * @param  Demand  $demand  How many people want the program.
     * @param  SessionRules  $rules  The session's title.
     * @param  SessionDays  $days  The organization's time of a moment.
     * @param  FrontendHome  $frontendHome  The first-party frontend on file, whose origin a link is made from.
     */
    public function __construct(
        private TeacherNeeds $needs,
        private Demand $demand,
        private SessionRules $rules,
        private SessionDays $days,
        private FrontendHome $frontendHome,
    ) {}

    /**
     * The program the hook names and what its notice says, while the program or the class still needs a
     * teacher; null when there is nothing to say.
     *
     * @param  HookAnnouncement  $hook  The hook `program.teacherNeeded` or `session.teacherNeeded`.
     * @param  string  $key  The notification's key, for the error.
     * @return ?array{0: Program, 1: array<string, string>} The program, and the values by parameter.
     *
     * @throws \LogicException When the hook names no program.
     */
    public function of(HookAnnouncement $hook, string $key): ?array
    {
        $programId = $hook->ids['programId'] ?? throw new \LogicException("The hook {$hook->name->value} names no program, so the notification {$key} has nothing to say.");
        $program = Program::query()->where('public_id', $programId)->first();
        if ($program === null) {
            return null;
        }
        $values = [self::PROGRAM => $program->name, self::LINK => $this->link()];
        if ($hook->name === HookName::SessionTeacherNeeded) {
            $session = Session::query()->where('public_id', (string) ($hook->ids['sessionId'] ?? ''))->first();
            if ($session === null || ! $this->needs->classNeedsOne($session)) {
                return null;
            }
            $first = $this->needs->firstStart($session);
            $values[self::CLASS_TITLE] = $this->rules->one($session)->title;
            $values[self::DAY] = $this->days->local($first)->format(self::DAY_WORDS);
        } else {
            $demand = $this->demand->of([$program])[$program->id] ?? null;
            if ($demand === null || ! $demand->needsTeacher || $program->retired_at !== null) {
                return null;
            }
            $values[self::WANTED] = (string) $demand->total;
        }

        return [$program, $values];
    }

    /**
     * The address of the Teaching page; empty while no first-party frontend is registered.
     */
    private function link(): string
    {
        $frontend = FrontendLinks::of($this->frontendHome);

        return $frontend->isSet() ? $frontend->to(self::BOARD_PATH) : '';
    }
}

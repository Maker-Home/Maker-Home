<?php

declare(strict_types=1);

namespace App\Services\Sessions;

use App\Contracts\Sessions\ProgramRepository;
use App\Contracts\SettingsReader;
use App\Enums\Sessions\ProgramAudience;
use App\Models\Sessions\Session;
use App\Support\Api\RequestMemo;
use App\Support\Sessions\PricingLevelDetails;
use App\Support\Sessions\ProgramDetails;
use App\Support\Sessions\SessionDetails;
use App\Support\Sessions\SessionRuleSet;
use App\Support\Sessions\SessionTermsSettings;
use App\Support\Sessions\WhoCanCome;
use App\Support\System\SystemSettings;

/**
 * The one place a session's title, text, categories, who can come, whether agreements are asked, its pricing
 * levels with their prices and tax classes and its seats are read (docs/design.md EVT-1, EVT-2, EVT-6,
 * EVT-43, PAY-67, R570, P6): from its program at this moment, so that a change to the program holds for every
 * session of it at once. A session that is over or canceled is answered from what it ran at, recorded on it
 * as its program gave it then ({@see SessionRecords}): its title, its text, who it was for, its seats and its
 * pricing levels, copied onto it then; its categories and its age lines are its program's still. The prices
 * of each level and the seats then pass the one rule of how a person comes and who it is for
 * ({@see SessionDetails::pricesOf()}), which the list's `free` filter applies in its query. Every answer,
 * every check at registering, every price charged and publishing read them here. It writes nothing.
 */
final readonly class SessionRules
{
    /**
     * @param  ProgramRepository  $programs  A session's program.
     * @param  SettingsReader  $settings  The organization's currency, for a price of zero, and until when a person changes their pricing level where a session follows the setting.
     * @param  RequestMemo  $memo  Keeps each session's rules for a request that only reads, so the answer, its checks and its prices read them once.
     * @param  PricingLevels  $levels  The pricing levels a session recorded.
     */
    public function __construct(private ProgramRepository $programs, private SettingsReader $settings, private RequestMemo $memo, private PricingLevels $levels) {}

    /**
     * What each session is and who can come.
     *
     * @param  list<Session>  $sessions  The sessions.
     * @return array<int, SessionRuleSet> By the sessions' row keys, every session given among them.
     */
    public function of(array $sessions): array
    {
        if ($sessions === []) {
            return [];
        }
        $byKey = [];
        foreach ($sessions as $session) {
            // A session not yet saved, or changed and not saved, is read as it is given, and never kept.
            if (! $session->exists || $session->isDirty()) {
                return $this->read($sessions);
            }
            $byKey[$session->id] ??= $session;
        }

        return $this->memo->many(self::class.'::of', array_keys($byKey), fn (array $missing): array => $this->read(array_map(static fn (int $key): Session => $byKey[$key], $missing)));
    }

    /**
     * What each session is and who can come, read.
     *
     * @param  list<Session>  $sessions  The sessions.
     * @return array<int, SessionRuleSet> By the sessions' row keys.
     */
    private function read(array $sessions): array
    {
        $programs = $this->programs->getByKeys(array_values(array_unique(array_map(static fn (Session $session): int => $session->program_id, $sessions))));
        $levels = $this->levels->ofSessions(array_values(array_map(static fn (Session $session): int => $session->id, array_filter($sessions, static fn (Session $session): bool => $session->recorded_at !== null && $session->exists))));
        $currency = $this->settings->text(SystemSettings::ORGANIZATION_CURRENCY);
        $rules = [];
        foreach ($sessions as $session) {
            $program = $programs[$session->program_id] ?? throw new \LogicException('A session names a program that is not on record.');
            // Its levels are its program's until it records the ones it ran at ({@see SessionRecords}).
            $own = $levels[$session->id] ?? [];
            $stated = $session->recorded_at !== null && $own !== [] ? $own : $program->pricingLevels;
            if ($session->recorded_at !== null) {
                $whoCanCome = new WhoCanCome($session->audience ?? $program->whoCanCome->audience, $program->whoCanCome->ageLines);
                $rules[$session->id] = new SessionRuleSet((string) $session->title, (string) $session->description, $program->categoryKeys, $whoCanCome, $program->agreementsAsked, $program,
                    SessionDetails::seatsFor($program->registration, $session->seat_limit, self::offeredOf($stated)), self::priced($stated, $session, $program, $whoCanCome->audience, $currency), $this->changeHoursOf($program), $program->keepsMaterialsFee);

                continue;
            }
            $rules[$session->id] = new SessionRuleSet($program->name, $program->description, $program->categoryKeys, $program->whoCanCome, $program->agreementsAsked, $program,
                SessionDetails::seatsFor($program->registration, $program->seats, self::offeredOf($stated)), self::priced($stated, $session, $program, $program->whoCanCome->audience, $currency), $this->changeHoursOf($program), $program->keepsMaterialsFee);
        }

        return $rules;
    }

    /**
     * Until how many hours before a session starts a person changes their pricing level, as its program
     * leaves it ({@see changeHours()}).
     *
     * @param  ProgramDetails  $program  The program.
     * @return ?int The hours; null where a person may not.
     */
    private function changeHoursOf(ProgramDetails $program): ?int
    {
        return $this->changeHours($program->pricingLevelChangeAllowed, $program->pricingLevelChangeHoursBefore);
    }

    /**
     * Until how many hours before the session starts a person changes their pricing level, derived and never
     * stored (EVT-44, P6): none where the record allows no change, its own hours where it states them, and
     * otherwise the organization's setting, which may allow none.
     *
     * @param  bool  $allowed  Whether the record allows a change.
     * @param  ?int  $hours  The hours it states; null for the setting.
     * @return ?int The hours; null where a person may not.
     */
    private function changeHours(bool $allowed, ?int $hours): ?int
    {
        if (! $allowed) {
            return null;
        }

        return $hours ?? SessionTermsSettings::pricingLevelChangeHours($this->settings->integer(SessionTermsSettings::PRICING_LEVEL_CHANGE_HOURS_BEFORE));
    }

    /**
     * The levels not retired, in order.
     *
     * @param  list<PricingLevelDetails>  $levels  The levels.
     * @return list<PricingLevelDetails>
     */
    private static function offeredOf(array $levels): array
    {
        return array_values(array_filter($levels, static fn (PricingLevelDetails $level): bool => ! $level->retired));
    }

    /**
     * Each level priced as how a person comes to the session and who it is for leave it.
     *
     * @param  list<PricingLevelDetails>  $levels  The levels as stated.
     * @param  Session  $session  The session.
     * @param  ProgramDetails  $program  Its program, which says how a person comes.
     * @param  ProgramAudience  $audience  Who it is for.
     * @param  string  $currency  The organization's currency.
     * @return list<PricingLevelDetails>
     */
    private static function priced(array $levels, Session $session, ProgramDetails $program, ProgramAudience $audience, string $currency): array
    {
        return array_map(static function (PricingLevelDetails $level) use ($session, $program, $audience, $currency): PricingLevelDetails {
            [$member, $nonmember, $materials] = SessionDetails::pricesOf($program->registration, $session->private, $audience, $currency, $level->memberPrice, $level->nonmemberPrice, $level->materialsFee);

            return $level->withPrices($member, $nonmember, $materials);
        }, $levels);
    }

    /**
     * What one session is and who can come.
     *
     * @param  Session  $session  The session.
     */
    public function one(Session $session): SessionRuleSet
    {
        return $this->of([$session])[$session->id];
    }
}

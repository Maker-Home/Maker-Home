<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\Activity\ActivitySource;
use App\Contracts\NoShows\NoShows;
use App\Enums\Activity\ActivityType;
use App\Enums\Catalogue\Permission;
use App\Enums\Registrations\RegistrationActivity;
use App\Models\People\Person;
use App\Models\Registrations\CheckIn;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use App\Services\Sessions\SessionRules;
use App\Support\Activity\ActivityLine;
use App\Support\Api\CursorPager;
use App\Support\Api\MergedBound;
use App\Support\PublicId;
use App\Support\Sessions\SessionRuleSet;
use Illuminate\Database\Eloquent\Builder;

/**
 * The registration lines of a person's activity (docs/design.md ADM-2, R525, EVT-7, EVT-9, EVT-10,
 * EVT-21): each registration of theirs made, canceled and marked completed, each check-in,
 * read from the registrations and check-ins this part keeps, and each no-show, at the end of the class
 * missed, as the no-show ladder works it out from the submitted attendance, the one place that decides
 * one. A guest, who has no registration of their own, has no line. The registrations are every one of
 * the person's, canceled ones included, as the list of their registrations gives an admin; a person
 * merged away has none, since a merge moves each to the person kept (MEM-14). Lines at one moment come
 * by their record's id, the greater first, compared byte by byte. A line names the session, by its id and
 * its title, and never a reason, an address or a price, which the
 * registration's own read gives. The page is read in the same few statements whatever the limit: one
 * for each of the four, the ladder's few, one for their sessions and the few the sessions' titles take.
 */
final readonly class RegistrationActivitySource implements ActivitySource
{
    /** The lines read from a registration itself, by what each says happened, and the column of its moment. */
    private const array REGISTRATION_MOMENTS = [
        'registered' => 'created_at',
        'canceled' => 'canceled_at',
        'completed' => 'completed_at',
    ];

    /**
     * @param  SessionRules  $rules  Each session's title, a class's its program's name.
     * @param  NoShows  $noShows  The person's no-shows, as the ladder works them out.
     */
    public function __construct(private SessionRules $rules, private NoShows $noShows) {}

    /**
     * The type of line it gives.
     */
    #[\Override]
    public function type(): ActivityType
    {
        return ActivityType::Registration;
    }

    /**
     * The permission that shows its lines: seeing the person's registrations.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::EventsRegistrationView, Permission::EventsRegistrationMineView];
    }

    /**
     * Its lines ask no reauthentication.
     */
    #[\Override]
    public function isReauthenticationRequired(): bool
    {
        return false;
    }

    /**
     * The person's registrations at each of their moments, check-ins and no-shows: one statement for each moment and the check-ins, and the no-shows as the ladder works them out.
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function count(Person $person): int
    {
        $total = CursorPager::cappedCount(self::checkIns($person)) + count($this->noShows->getByPerson([$person])[$person->id] ?? []);
        foreach (self::REGISTRATION_MOMENTS as $column) {
            $total += CursorPager::cappedCount(self::moments($person, $column));
        }

        return $total;
    }

    /**
     * The person's registrations that have one moment, in no order.
     *
     * @param  Person  $person  The person.
     * @param  string  $column  The moment's column.
     * @return Builder<Registration>
     */
    private static function moments(Person $person, string $column): Builder
    {
        return Registration::query()->where('registrations.person_id', $person->id)->whereNotNull('registrations.'.$column);
    }

    /**
     * The person's check-ins, each with its registration joined, in no order.
     *
     * @param  Person  $person  The person.
     * @return Builder<CheckIn>
     */
    private static function checkIns(Person $person): Builder
    {
        return CheckIn::query()
            ->join('registrations', 'registrations.id', '=', 'check_ins.registration_id')
            ->where('registrations.person_id', $person->id)
            ->whereNotNull('check_ins.checked_in_at');
    }

    /**
     * The person's registrations, cancels, check-ins, completions and no-shows that the bound lets
     * through, in its direction, at most the limit.
     *
     * @param  Person  $person  The person.
     * @param  MergedBound  $bound  Where the lines begin.
     * @param  int  $limit  The most lines to give.
     */
    #[\Override]
    public function listLines(Person $person, MergedBound $bound, int $limit): array
    {
        /** @var list<array{RegistrationActivity, \DateTimeImmutable, PublicId, int}> $found What happened, when, its record, and the session's row key. */
        $found = [];
        foreach (self::REGISTRATION_MOMENTS as $value => $column) {
            $query = self::moments($person, $column)
                ->select(['registrations.public_id', 'registrations.session_id', 'registrations.'.$column]);
            $bound->keep($query, 'registrations.'.$column, 'registrations.public_id');
            foreach ($bound->ordered($query, 'registrations.'.$column, 'registrations.public_id')->limit($limit)->get() as $registration) {
                $at = $registration->getAttribute($column);
                if (! $at instanceof \DateTimeInterface) {
                    throw new \LogicException('A registration line has its moment.');
                }
                $found[] = [RegistrationActivity::from($value), \DateTimeImmutable::createFromInterface($at), $registration->publicId(), $registration->session_id];
            }
        }
        $checkIns = self::checkIns($person)
            ->select(['check_ins.public_id', 'check_ins.checked_in_at', 'registrations.session_id as session_key']);
        $bound->keep($checkIns, 'check_ins.checked_in_at', 'check_ins.public_id');
        foreach ($bound->ordered($checkIns, 'check_ins.checked_in_at', 'check_ins.public_id')->limit($limit)->get() as $row) {
            $found[] = [RegistrationActivity::Attended, ($row->checked_in_at ?? throw new \LogicException('A check-in line has its moment.'))->toDateTimeImmutable(), $row->publicId(), (int) $row->getAttribute('session_key')];
        }
        // A no-show is what the ladder works out from the submitted attendance, and never a mark alone.
        foreach ($this->noShows->getByPerson([$person])[$person->id] ?? [] as $noShow) {
            $recordId = $noShow->registration->publicId();
            if ($bound->admits($noShow->sessionEndedAt, $recordId->value)) {
                $found[] = [RegistrationActivity::Missed, $noShow->sessionEndedAt, $recordId, $noShow->registration->session_id];
            }
        }
        usort($found, static fn (array $one, array $other): int => $bound->compare($one[1], $one[2]->value, $other[1], $other[2]->value));
        $found = array_slice($found, 0, $limit);
        if ($found === []) {
            return [];
        }
        $sessions = Session::query()->whereKey(array_values(array_unique(array_map(static fn (array $line): int => $line[3], $found))))->get()->keyBy('id')->all();
        $titles = array_map(static fn (SessionRuleSet $set): string => $set->title, $this->rules->of(array_values($sessions)));

        return array_map(static function (array $line) use ($sessions, $titles): ActivityLine {
            [$what, $at, $recordId, $sessionKey] = $line;
            $session = $sessions[$sessionKey] ?? throw new \LogicException('A registration names an event on file.');

            return new ActivityLine($what, $at, $recordId, ['sessionId' => $session->public_id, 'event' => $titles[$sessionKey]]);
        }, $found);
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Sessions;

use App\Contracts\Sessions\ProgramRepository;
use App\Models\Sessions\Session;
use App\Support\Sessions\ProgramDetails;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * The record of what a session ran at (docs/design.md EVT-1, P6, P7): the one writer of it. A session follows
 * its program until it is over, when it has ended, or until it is canceled. Then its program's name,
 * description, who it is for and seats are written once onto the session, each as the program gives it at
 * that moment, with the moment they were recorded. From then on they never change, and {@see SessionRules}
 * answers them in place of the program's, so a report on a past session shows it as it ran. Its pricing
 * levels are recorded too, as copies of its program's that are its own, and its registrations, the seats its
 * purchases hold and its places waiting move onto the copies ({@see PricingLevels::recordOnClass()}), so a
 * later change of the program's levels reaches none of it (EVT-43, P6). Its categories and age lines stay
 * its program's.
 *
 * It records in three places: a cancel, in its transaction ({@see SessionRepository::cancel()}); a change of a
 * program, which first records every session of it that is over ({@see recordOverOf()}), so that a change
 * never reaches one; and the scheduled job, a batch at a time ({@see recordSomeOver()}). A session recorded
 * already is left as it is, so each is safe to run again.
 */
final readonly class SessionRecords
{
    /** How many classes one batch of the job records. */
    public const int BATCH = 100;

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction a batch runs in. Its default connection is asked at each call.
     * @param  SessionDays  $days  The time now, the moment recorded.
     * @param  PricingLevels  $levels  Copies its program's pricing levels onto it.
     */
    public function __construct(private ConnectionResolverInterface $connections, private SessionDays $days, private PricingLevels $levels) {}

    /**
     * Record every session of a program that is over or canceled and has no record yet, from the program as it
     * stands, in the open transaction: before the program changes.
     *
     * @param  ProgramDetails  $program  The program, as it stands before the change.
     * @return int How many classes were recorded.
     *
     * @throws \LogicException When no transaction is open.
     */
    public function recordOverOf(ProgramDetails $program): int
    {
        if ($this->connections->connection()->transactionLevel() === 0) {
            throw new \LogicException('A class is recorded inside a transaction.');
        }
        $recorded = 0;
        foreach ($this->unrecordedOver()->where('program_id', $program->key)->orderBy('id')->lockForUpdate()->get()->all() as $session) {
            $recorded += $this->record($session, $program) ? 1 : 0;
        }

        return $recorded;
    }

    /**
     * Record one batch of the classes that are over or canceled and have no record yet, each from its
     * program as it stands, in a transaction of its own.
     *
     * @param  ProgramRepository  $programs  The classes' programs.
     * @return int How many classes were recorded; zero when none was left, or none of those found was over
     *             once its lock was taken.
     */
    public function recordSomeOver(ProgramRepository $programs): int
    {
        return $this->connections->connection()->transaction(function () use ($programs): int {
            $sessions = $this->unrecordedOver()->orderBy('id')->limit(self::BATCH)->lockForUpdate()->get()->all();
            $details = $programs->getByKeys(array_values(array_unique(array_map(static fn (Session $session): int => (int) $session->program_id, $sessions))));
            $recorded = 0;
            foreach ($sessions as $session) {
                $recorded += $this->record($session, $details[(int) $session->program_id] ?? throw new \LogicException('A class names a program that is not on record.')) ? 1 : 0;
            }

            return $recorded;
        });
    }

    /**
     * Record one class from its program, in the open transaction, and save it with whatever else it holds
     * unsaved: a cancel's moment and reason. A class recorded already is only saved, and so is one that,
     * read again now that its lock is held, is neither canceled nor over: it may have been moved while a
     * caller waited on the lock, after it had found the class over.
     *
     * @param  Session  $session  The class, locked.
     * @param  ProgramDetails  $program  Its program, as it stands.
     * @return bool Whether it was recorded now.
     *
     * @throws \LogicException When the event is no session of that program, or no transaction is open.
     */
    public function record(Session $session, ProgramDetails $program): bool
    {
        if ($session->program_id !== $program->key || $this->connections->connection()->transactionLevel() === 0) {
            throw new \LogicException('A class is recorded from its own program, inside a transaction.');
        }
        if ($session->recorded_at !== null || ($session->canceled_at === null && ! $this->over($session))) {
            if ($session->isDirty()) {
                $session->save();
            }

            return false;
        }
        $session->fill([
            'title' => $program->name,
            'description' => $program->description,
            'audience' => $program->whoCanCome->audience,
            'seat_limit' => $program->seats,
            'recorded_at' => CarbonImmutable::instance($this->days->now()),
        ]);
        $session->save();
        $this->levels->recordOnClass($session->id, $program->pricingLevels);

        return true;
    }

    /**
     * Whether a session has ended: its end, read afresh under its lock, is now or past.
     *
     * @param  Session  $session  The class, locked.
     */
    private function over(Session $session): bool
    {
        $now = CarbonImmutable::instance($this->days->now())->format('Y-m-d H:i:s.uP');

        return $this->connections->connection()->table('sessions')->where('id', $session->id)->where('ends_at', '<=', $now)->exists();
    }

    /**
     * The classes with no record yet that are canceled, or that have ended.
     *
     * @return Builder<Session>
     */
    private function unrecordedOver(): Builder
    {
        $now = CarbonImmutable::instance($this->days->now())->format('Y-m-d H:i:s.uP');

        return Session::query()->whereNull('recorded_at')
            ->where(static fn (Builder $over): Builder => $over->whereNotNull('canceled_at')->orWhere('ends_at', '<=', $now));
    }
}

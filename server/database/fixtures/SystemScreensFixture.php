<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Contracts\Permissions\SystemAdmins;
use App\Enums\Scheduling\Schedule;
use App\Models\People\Person;
use App\Models\Scheduling\ScheduledJob;
use App\Services\Scheduling\ScheduledJobs;
use App\Support\ActedBy;
use App\Support\Refusal;
use Illuminate\Database\ConnectionInterface;

/**
 * A system admin who signs in with a password and an authenticator app, and a job a person put on the
 * schedule, built through production services as the command line and the operations build them, for
 * browser specs. The caller sets who is acting.
 */
final readonly class SystemScreensFixture
{
    /** The job a person schedules here: one that takes no parameters and only purges old run rows. */
    public const string JOB = 'scheduling.purgeRuns';

    /**
     * @param  SignInPagesFixture  $signInPages  Makes a person who signs in with a password.
     * @param  SecondFactorPagesFixture  $secondFactors  Sets their authenticator app up.
     * @param  SystemAdmins  $systemAdmins  Makes them a system admin, as `mh admin add` does.
     * @param  ScheduledJobs  $scheduledJobs  Puts a job on the schedule, as scheduleJob does.
     * @param  ConnectionInterface  $database  The transaction a scheduled job is made in.
     */
    public function __construct(
        private SignInPagesFixture $signInPages,
        private SecondFactorPagesFixture $secondFactors,
        private SystemAdmins $systemAdmins,
        private ScheduledJobs $scheduledJobs,
        private ConnectionInterface $database,
    ) {}

    /**
     * A system admin with a sign-in address, a password and an authenticator app, with the app's secret
     * and recovery codes, so that the second factor can be given.
     *
     * @param  string  $password  Their password, long enough for any account.
     * @return array{person: Person, address: string, authenticatorSecret: string, recoveryCodes: list<string>}
     */
    public function admin(string $password): array
    {
        $made = $this->signInPages->withPassword($password);
        $this->systemAdmins->grant($made['person']);
        $app = $this->secondFactors->authenticatorFor($made['person']);

        return [...$made, 'authenticatorSecret' => $app['secret'], 'recoveryCodes' => $app['recoveryCodes']];
    }

    /**
     * A job put on the schedule by a person, to run every morning: a schedule no spec waits for.
     *
     * @param  ?Person  $by  Who scheduled it; the system when null.
     *
     * @throws \LogicException When the job cannot be scheduled.
     */
    public function scheduledJob(?Person $by = null): ScheduledJob
    {
        $row = $this->database->transaction(fn (): ScheduledJob|Refusal => $this->scheduledJobs->schedule(
            self::JOB,
            Schedule::Morning,
            null,
            [],
            ActedBy::personOrSystem($by),
        ));
        if ($row instanceof Refusal) {
            throw new \LogicException('The sample job could not be scheduled: '.$row->devMessage);
        }

        return $row;
    }
}

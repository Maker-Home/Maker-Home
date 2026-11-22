<?php

declare(strict_types=1);

namespace App\Services\NoShows;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\EventGround\Attendance;
use App\Jobs\NoShows\SendNoShowAppealNotice;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\People\StandingPeople;
use App\Services\Registrations\AttendanceReader;
use App\Support\ActedBy;
use App\Support\Audit\RecordGone;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * An admin's excuse of a no-show (docs/design.md EVT-21): who excused it, when and why, kept on the
 * registration, so it counts for nothing on the ladder. A repeat replaces the three, and clearing empties
 * them. Each is one transaction that takes its locks in the order every write of a registration takes them:
 * the registration's row for update first, as the check of the write's `If-Match` takes it, then its person
 * held, then the appeal of it that waits ({@see NoShowAppeals::lock()}), and the person's ladder settled in
 * the same transaction ({@see NoShowLadder::settle()}), so a waiting block whose
 * no-show was excused is withdrawn, and one comes back where clearing makes it call for one again. Neither
 * ends a block already approved. An excuse of a no-show whose appeal waits grants that appeal, and the
 * person is told ({@see NoShowAppealNotices}); clearing it makes the appeal wait again.
 */
final readonly class NoShowExcuses
{
    /**
     * @param  ConnectionResolverInterface  $connections  The transaction of each. Its default connection is asked at each call.
     * @param  StandingPeople  $people  Holds the registration's person.
     * @param  AttendanceReader  $attendance  Whether the registration is a no-show.
     * @param  NoShowLadder  $ladder  Settles the person.
     * @param  RegistrationBlockTerms  $terms  The moment now.
     * @param  NoShowAppeals  $appeals  The appeal an excuse grants.
     * @param  Dispatcher  $jobs  Pushes the notice of an appeal granted.
     * @param  KeyColumns  $keyColumns  Writes who excused it, the integration key's column once it is there.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private StandingPeople $people,
        private AttendanceReader $attendance,
        private NoShowLadder $ladder,
        private RegistrationBlockTerms $terms,
        private NoShowAppeals $appeals,
        private Dispatcher $jobs,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Excuse a no-show, or replace its excuse.
     *
     * @param  Registration  $registration  The registration.
     * @param  ActedBy  $by  The admin who excuses it, or the integration key.
     * @param  string  $reason  Why.
     * @return Registration|Refusal The registration as stored now; a refusal with code `notANoShow` for one that is not a no-show.
     *
     * @throws RecordGone When the person was merged into another.
     */
    public function excuse(Registration $registration, ActedBy $by, string $reason): Registration|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($registration, $by, $reason): Registration|Refusal {
            [$person, $locked] = $this->hold($registration);
            if (($this->attendance->of([$locked])[$locked->id] ?? null)?->attendance !== Attendance::NoShow) {
                return new Refusal(RefusalCode::NotANoShow, 'You can\'t excuse this registration, because it isn\'t a no-show.', 'The registration is not a no-show.');
            }
            $waiting = $this->appeals->waitingOf($person, $locked);
            $locked->fill(['no_show_excused_at' => CarbonImmutable::instance($this->terms->now()), ...$this->keyColumns->columns($by, 'event_registrations', 'no_show_excused'), 'no_show_excuse_reason' => $reason]);
            $locked->save();
            $this->ladder->settle($person);
            if ($waiting !== null) {
                $this->jobs->dispatch(new SendNoShowAppealNotice(NoShowAppealNotices::GRANTED, $waiting->public_id));
            }

            return $locked;
        });
    }

    /**
     * Clear a no-show's excuse, so it counts again. One with none is left as it is.
     *
     * @param  Registration  $registration  The registration.
     * @return Registration The registration as stored now.
     *
     * @throws RecordGone When the person was merged into another.
     */
    public function clear(Registration $registration): Registration
    {
        return $this->connections->connection()->transaction(function () use ($registration): Registration {
            [$person, $locked] = $this->hold($registration);
            if ($locked->no_show_excused_at === null) {
                return $locked;
            }
            $locked->fill(['no_show_excused_at' => null, ...$this->keyColumns->columns(ActedBy::system(), 'event_registrations', 'no_show_excused'), 'no_show_excuse_reason' => null]);
            $locked->save();
            $this->ladder->settle($person);

            return $locked;
        });
    }

    /**
     * Lock the registration's row, then hold its person, inside the transaction.
     *
     * @param  Registration  $registration  The registration.
     * @return array{0: Person, 1: Registration}
     *
     * @throws RecordGone When the person was merged into another.
     */
    private function hold(Registration $registration): array
    {
        $locked = Registration::query()->whereKey($registration->id)->lockForUpdate()->firstOrFail();
        $person = Person::query()->whereKey($locked->person_id)->firstOrFail();
        $this->people->hold($person);

        return [$person, $locked];
    }
}

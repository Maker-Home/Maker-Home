<?php

declare(strict_types=1);

namespace App\Services\NoShows;

use App\Contracts\NoShows\NoShows;
use App\Enums\Catalogue\RefusalCode;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Support\NoShows\NoShow;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * A person's acknowledgment of their warning for a missed class (docs/design.md EVT-21): the person, or
 * their guardian, says they have seen it. Only a no-show that counts at the first step of the ladder is
 * acknowledged, and once: when and by whom are written on the registration, and a repeat changes nothing.
 * It holds nothing back and lifts nothing.
 */
final readonly class NoShowAcknowledgments
{
    /**
     * @param  ConnectionResolverInterface  $connections  The transaction it is written in. Its default connection is asked at each call.
     * @param  NoShows  $noShows  Where the no-show stands on the ladder.
     * @param  ClockInterface  $clock  The time now.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private NoShows $noShows,
        private ClockInterface $clock,
        private LoggerInterface $log,
    ) {}

    /**
     * Acknowledge a registration's warning, under the registration's lock.
     *
     * @param  Registration  $registration  The registration.
     * @param  Person  $by  Who acknowledges it: its person or their guardian.
     * @return Registration|Refusal The registration as it now stands; a refusal with code `notANoShow` where
     *                              it is not a no-show that counts at the first step.
     */
    public function acknowledge(Registration $registration, Person $by): Registration|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($registration, $by): Registration|Refusal {
            $locked = Registration::query()->whereKey($registration->id)->lockForUpdate()->firstOrFail();
            if ($locked->no_show_acknowledged_at !== null) {
                return $locked;
            }
            $person = Person::query()->whereKey($locked->person_id)->firstOrFail();
            $found = array_values(array_filter($this->noShows->getByPerson([$person])[$person->id] ?? [], static fn (NoShow $noShow): bool => $noShow->registration->id === $locked->id));
            if (($found[0] ?? null)?->step !== 1) {
                return new Refusal(RefusalCode::NotANoShow, 'You can\'t acknowledge this class. Only a first missed class is acknowledged.', 'The registration is not a no-show that counts at step 1.');
            }
            $locked->fill(['no_show_acknowledged_at' => $this->clock->now(), 'no_show_acknowledged_by_person_id' => $by->id]);
            $locked->save();
            $this->log->info('A warning for a missed class was acknowledged', ['eventRegistrationId' => $locked->public_id]);

            return $locked;
        });
    }
}

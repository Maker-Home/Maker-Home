<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\SettingsReader;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use App\Support\Notifications\MessageNotYetSent;
use App\Support\Registrations\RegistrationSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Who is reminded, before a class, of what they still have to sign (AGR-5, NTF-4), worked
 * out at each run as things stand then, and nothing stored of it: each registration not canceled and
 * confirmed, of an event not canceled, which has not started and starts within the seconds
 * the setting `sessionSignReminderSeconds` gives, made before that window opened, since a registration made
 * inside it was told in its confirmation, and whose person {@see RegistrationChecks::toSignOfEach()} names
 * anything for. Each is handed to {@see RegistrationNotices::sendSignReminder()}, which reads what is left
 * again when it sends, so nothing goes once they have signed, and sends under an origin of the registration
 * and its session's start, so it goes once, and once more only where the session is moved to a new
 * start. While the setting `sessionSignRemindersEnabled` is off, a run reads nobody and sends nothing.
 *
 * Only the registrations inside the window are read, in chunks of {@see CHUNK}: the registrations, their
 * sessions and their people in one statement each, then what is left read once for each person of the chunk.
 */
final readonly class SignReminders
{
    /** How many registrations a run reads at once. */
    private const int CHUNK = 200;

    /** How a moment is given to the database. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /** The start of a registration's session. */
    private const string START = '(SELECT sessions.starts_at FROM sessions WHERE sessions.id = registrations.session_id)';

    /**
     * @param  SettingsReader  $settings  Whether people are reminded, and how long before.
     * @param  ClockInterface  $clock  The time now.
     * @param  RegistrationChecks  $checks  What each person still has to sign.
     * @param  RegistrationNotices  $notices  Sends each reminder.
     * @param  LoggerInterface  $log  Says a reminder waits.
     */
    public function __construct(
        private SettingsReader $settings,
        private ClockInterface $clock,
        private RegistrationChecks $checks,
        private RegistrationNotices $notices,
        private LoggerInterface $log,
    ) {}

    /**
     * Remind each registration due, once.
     *
     * @return int How many registrations were handed to the notifier in this run, those handed before among
     *             them.
     */
    public function remind(): int
    {
        if (! $this->settings->boolean(RegistrationSettings::SIGN_REMINDERS_ENABLED)) {
            return 0;
        }
        $seconds = $this->settings->integer(RegistrationSettings::SIGN_REMINDER_SECONDS);
        $now = CarbonImmutable::instance($this->clock->now())->utc();
        $reminded = 0;
        Registration::query()
            ->whereNull('canceled_at')
            ->whereNotNull('confirmed_at')
            ->whereExists(static function (QueryBuilder $session): void {
                $session->selectRaw('1')->from('sessions')->whereColumn('sessions.id', 'registrations.session_id')->whereNull('sessions.canceled_at');
            })
            ->whereRaw(self::START.' > ?::timestamptz', [$now->format(self::MOMENT_FORMAT)])
            ->whereRaw(self::START.' <= ?::timestamptz', [$now->addSeconds($seconds)->format(self::MOMENT_FORMAT)])
            ->whereRaw('registrations.created_at < '.self::START.' - make_interval(secs => ?)', [$seconds])
            ->chunkById(self::CHUNK, function (Collection $chunk) use (&$reminded): void {
                /** @var list<Registration> $registrations */
                $registrations = array_values($chunk->all());
                $reminded += $this->remindChunk($registrations);
            });

        return $reminded;
    }

    /**
     * Remind the registrations of one chunk whose person has anything left to sign for its session.
     *
     * @param  list<Registration>  $registrations  The registrations, inside the window.
     * @return int How many were handed to the notifier.
     */
    private function remindChunk(array $registrations): int
    {
        $sessions = Session::query()->whereKey(array_values(array_unique(array_map(static fn (Registration $one): int => $one->session_id, $registrations))))->get()->keyBy('id')->all();
        $people = Person::query()->whereKey(array_values(array_unique(array_map(static fn (Registration $one): int => $one->person_id, $registrations))))->get()->keyBy('id')->all();
        $byPerson = [];
        foreach ($registrations as $registration) {
            if (isset($sessions[$registration->session_id], $people[$registration->person_id])) {
                $byPerson[$registration->person_id][] = $registration;
            }
        }
        $reminded = 0;
        foreach ($byPerson as $personKey => $theirs) {
            $left = $this->checks->toSignOfEach(array_map(static fn (Registration $one): Session => $sessions[$one->session_id], $theirs), $people[$personKey]);
            foreach ($theirs as $registration) {
                if (($left[$registration->session_id] ?? []) === []) {
                    continue;
                }
                try {
                    if ($this->notices->sendSignReminder($registration->public_id)) {
                        $reminded++;
                    }
                } catch (MessageNotYetSent) {
                    $this->log->warning('A reminder of what is still to sign could not be handed over now; it waits for the next run', ['notificationKey' => RegistrationNotices::SIGN_REMINDER, 'registrationId' => $registration->public_id]);
                }
            }
        }

        return $reminded;
    }
}

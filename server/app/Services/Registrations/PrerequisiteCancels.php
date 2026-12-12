<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\NamedLock;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\Registrations\Registration;
use App\Services\Events\EventDays;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Psr\Log\LoggerInterface;

/**
 * The system's cancels of later registrations whose prerequisite class was not passed (docs/design.md CERT-5):
 * each confirmed registration taken with a certification on its way, in a class not canceled that meets
 * again, that the one decider ({@see PrerequisiteWindows}) says is due to be canceled, is canceled as the
 * system's own act ({@see Registrations::cancelForPrerequisiteNotPassed()}), and its person told. A cancel
 * refused, by a dispute or a payment company that cannot be reached, writes nothing and is tried again at
 * the next run; meanwhile the registration is an item of the task list of certifications not earned (QUE-3).
 *
 * A run calls the payment companies through the refunds, so it holds a claim, a named lock of the session:
 * a second run, by the schedule, by hand or pushed after an attendance is submitted, ends at once while one
 * is at work, and the claim is released when the run ends or its connection closes. A run decides nothing
 * derived and keeps nothing of its own: a registration is due or not whenever it is asked, so a run tried
 * again cancels nothing twice, and one after a gap cancels everything that came due meanwhile.
 */
final readonly class PrerequisiteCancels
{
    /** The claim's name. */
    public const string LOCK = 'registrations.prerequisiteCancels';

    /** How many registrations a run reads at once. */
    private const int CHUNK = 200;

    /**
     * @param  NamedLock  $locks  The claim.
     * @param  PrerequisiteWindows  $windows  Which registrations are due to be canceled.
     * @param  Registrations  $registrations  Cancels each.
     * @param  EventDays  $days  The moment now.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private NamedLock $locks,
        private PrerequisiteWindows $windows,
        private Registrations $registrations,
        private EventDays $days,
        private LoggerInterface $log,
    ) {}

    /**
     * Cancel every registration due to be canceled now.
     *
     * @return ?array{canceled: int, refused: int} How many were canceled and how many refused in this run;
     *                                             null where another run holds the claim.
     */
    public function cancelDue(): ?array
    {
        if (! $this->locks->acquireForSession(self::LOCK, 0)) {
            return null;
        }
        try {
            $counts = ['canceled' => 0, 'refused' => 0];
            $this->candidates()->chunkById(self::CHUNK, function (Collection $chunk) use (&$counts): void {
                foreach ($this->windows->of(array_values($chunk->all())) as $window) {
                    if ($window->due === null) {
                        continue;
                    }
                    $registration = $window->notPassed->later->registration;
                    $done = $this->registrations->cancelForPrerequisiteNotPassed($registration);
                    if ($done instanceof Refusal) {
                        $counts['refused']++;
                        $this->log->warning('A registration whose prerequisite class was not passed could not be canceled; it waits on the task list', ['eventRegistrationId' => $registration->public_id, 'code' => $done->code->value]);
                    } elseif ($done !== null) {
                        $counts['canceled']++;
                    }
                }
            });

            return $counts;
        } finally {
            $this->locks->releaseForSession(self::LOCK);
        }
    }

    /**
     * The confirmed registrations, not canceled, taken with a certification on its way, in classes not
     * canceled that meet again.
     *
     * @return Builder<Registration>
     */
    private function candidates(): Builder
    {
        return Registration::query()
            ->where('certification_on_its_way', true)
            ->whereNotNull('confirmed_at')
            ->whereNull('canceled_at')
            ->whereIn('event_id', Event::query()->select('id')->whereNotNull('course_id')->whereNull('canceled_at')
                ->whereIn('id', EventMeeting::query()->select('event_id')->where('starts_at', '>', CarbonImmutable::instance($this->days->now()))));
    }
}

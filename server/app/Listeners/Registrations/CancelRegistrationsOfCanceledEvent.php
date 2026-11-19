<?php

declare(strict_types=1);

namespace App\Listeners\Registrations;

use App\Contracts\Hooks\HookListener;
use App\Contracts\People\PersonRecords;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\RefusalCode;
use App\Models\People\Person;
use App\Services\Events\EventBook;
use App\Services\Registrations\Registrations;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Refusal;
use Psr\Log\LoggerInterface;

/**
 * Cancels every registration of an event the organization canceled (docs/design.md EVT-8; proposal N8 of the
 * plan): the registrations part's listener on `event.canceled`. Each is canceled with everything paid given
 * back, whatever the deadline, ordered by the admin who canceled the event, and its person is told. It runs
 * in a worker, as the system. A registration its person or an admin canceled already, before the event
 * was or since, is given back what is left of what was paid, and its person is told where anything is; what
 * is left is nothing where everything went back already, so a hook delivered twice refunds and tells each
 * registration once. A registration whose payment is still going through is left for the job to try
 * again, once every other has been canceled.
 */
final readonly class CancelRegistrationsOfCanceledEvent implements HookListener
{
    /** The hook it listens on. */
    public const HookName HOOK = HookName::EventCanceled;

    /**
     * @param  EventBook  $events  Finds the event.
     * @param  Registrations  $registrations  Cancels each registration.
     * @param  PersonRecords  $people  The admin who canceled the event, and each registrar.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private EventBook $events,
        private Registrations $registrations,
        private PersonRecords $people,
        private LoggerInterface $log,
    ) {}

    /**
     * Cancel the event's registrations.
     *
     * @param  HookAnnouncement  $hook  The hook; its `eventId` is the event's public id.
     *
     * @throws \RuntimeException When a registration's payment is still going through, so the job tries again.
     */
    #[\Override]
    public function handle(HookAnnouncement $hook): void
    {
        $eventId = $hook->ids['eventId'] ?? null;
        $event = $eventId === null ? null : $this->events->find($eventId);
        if ($event === null || $event->canceled_at === null) {
            return;
        }
        $admin = $hook->causedByPersonId === null ? null : $this->people->find($hook->causedByPersonId);
        $waiting = 0;
        foreach ($this->registrations->reachedByCancelOf($event) as $registration) {
            // Where no person canceled the event and a key registered the person, no person stands behind
            // the cancel, and none is named for it.
            $by = $admin ?? $this->registrations->registrarOf($registration);
            if (! $by instanceof Person && $registration->registered_by_person_id !== null) {
                continue;
            }
            $canceled = $this->registrations->cancelForCanceledEvent($registration, $by, (string) $event->cancel_reason);
            if ($canceled instanceof Refusal) {
                if ($canceled->code === RefusalCode::PaymentUnderWay) {
                    $waiting++;
                } else {
                    $this->log->error('A registration of a canceled event was not canceled', ['eventRegistrationId' => $registration->public_id, 'code' => $canceled->code->value]);
                }
            }
        }
        if ($waiting > 0) {
            throw new \RuntimeException("{$waiting} registrations of the canceled event wait on a payment still going through.");
        }
    }
}

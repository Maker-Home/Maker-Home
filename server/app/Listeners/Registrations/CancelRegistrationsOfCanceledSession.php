<?php

declare(strict_types=1);

namespace App\Listeners\Registrations;

use App\Contracts\Hooks\HookListener;
use App\Contracts\People\PersonRepository;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\RefusalCode;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Registrations\Registrations;
use App\Services\Sessions\SessionRepository;
use App\Support\ActedBy;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Refusal;
use Psr\Log\LoggerInterface;

/**
 * Cancels every registration of a session the organization canceled (docs/design.md EVT-8; proposal N8 of the
 * plan): the registrations part's listener on `session.canceled`. Each is canceled with everything paid given
 * back, whatever the deadline, ordered by the admin who canceled the session, or by the integration key that
 * did (API-22), one refund for each registration as for an admin's cancel, and its person is told. A key
 * revoked before this runs is named all the same, since revoking undoes nothing. Where neither a person nor
 * a key canceled the session, nobody is named: the cancel, the void of what was owed and the refund are the
 * system's own acts (PAY-10). Each is canceled whatever becomes of its refund: one the refunds part refuses
 * leaves the money on the paid line, for the treasurer's list. It runs in a worker, as the system. A
 * registration its person or an admin
 * canceled already, before the session was or since, is given back what is left of what was paid, and its
 * person is told where anything is; what is left is nothing where everything went back already, so a hook
 * delivered twice refunds and tells each registration once. A registration whose payment is still going
 * through is left for the job to try again, once every other has been canceled.
 */
final readonly class CancelRegistrationsOfCanceledSession implements HookListener
{
    /** The hook it listens on. */
    public const HookName HOOK = HookName::SessionCanceled;

    /**
     * @param  SessionRepository  $sessions  Finds the session.
     * @param  Registrations  $registrations  Cancels each registration.
     * @param  PersonRepository  $people  The admin who canceled the session.
     * @param  LoggerInterface  $log  The log.
     * @param  IntegrationKeyService  $keys  The integration key that canceled the session.
     */
    public function __construct(
        private SessionRepository $sessions,
        private Registrations $registrations,
        private PersonRepository $people,
        private LoggerInterface $log,
        private IntegrationKeyService $keys,
    ) {}

    /**
     * Cancel the session's registrations.
     *
     * @param  HookAnnouncement  $hook  The hook; its `sessionId` is the session's public id.
     *
     * @throws \RuntimeException When a registration's payment is still going through, so the job tries again.
     */
    #[\Override]
    public function handle(HookAnnouncement $hook): void
    {
        $sessionId = $hook->ids['sessionId'] ?? null;
        $session = $sessionId === null ? null : $this->sessions->find($sessionId);
        if ($session === null || $session->canceled_at === null) {
            return;
        }
        $by = $this->causedBy($hook);
        $waiting = 0;
        foreach ($this->registrations->reachedByCancelOf($session) as $registration) {
            $canceled = $this->registrations->cancelForCanceledSession($registration, $by, (string) $session->cancel_reason);
            if ($canceled instanceof Refusal) {
                if ($canceled->code === RefusalCode::PaymentUnderWay) {
                    $waiting++;
                } else {
                    $this->log->error('A registration of a canceled event was not canceled', ['registrationId' => $registration->public_id, 'code' => $canceled->code->value]);
                }
            }
        }
        if ($waiting > 0) {
            throw new \RuntimeException("{$waiting} registrations of the canceled event wait on a payment still going through.");
        }
    }

    /**
     * Who canceled the session, as the hook names them: the person, where one did, alone or beside a key;
     * otherwise the integration key that called alone; otherwise the system. One no longer on file is
     * the system.
     *
     * @param  HookAnnouncement  $hook  The hook.
     */
    private function causedBy(HookAnnouncement $hook): ActedBy
    {
        if ($hook->causedByPersonId !== null) {
            return ActedBy::personOrSystem($this->people->find($hook->causedByPersonId));
        }
        $key = $hook->causedByIntegrationKeyId === null ? null : $this->keys->find($hook->causedByIntegrationKeyId);

        return $key === null ? ActedBy::system() : ActedBy::key($key);
    }
}

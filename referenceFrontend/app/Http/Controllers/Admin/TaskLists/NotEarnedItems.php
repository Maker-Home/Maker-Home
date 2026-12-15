<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\TaskLists;

use App\ApiClient\ApiPool;
use App\ApiClient\CertificationHoldingList;
use App\ApiClient\CertificationState;
use App\ApiClient\Reference;
use App\ApiClient\Registration;
use App\ApiClient\Session;
use App\ApiClient\Task;
use App\ApiClient\TaskRecordType;
use App\Services\Admin\CurrentPerson;
use App\Support\Portal\OnItsWayWords;
use Illuminate\Contracts\Routing\UrlGenerator;

/**
 * What a task of the list "Certification not earned" says (docs/design.md QUE-3, CERT-5): the person,
 * the class and its first day, and the certification its program requires that the person does not hold,
 * "Router Table, Saturday, March 14. Needs Wood Shop Safety."; and where it opens: the registration's row
 * on the admins' page of its session, for an admin who may see every registration. The task names only the
 * registration, so each is read (`readRegistration`), with its session (`readSession`) and the person's
 * certifications (`listPersonCertificationHoldings`). Where the person's certifications cannot be read,
 * every certification the program requires is named; where the registration or its session cannot be, the
 * task says nothing more than the person.
 */
final readonly class NotEarnedItems
{
    /** How many of the person's certifications are read. */
    private const int HOLDINGS = 200;

    /** The states in which a certification counts as held. */
    private const array HELD = [CertificationState::Current, CertificationState::DueForRenewal];

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  CurrentPerson  $access  Whether the admin may open the session's registrations.
     * @param  UrlGenerator  $urls  The session's page.
     */
    public function __construct(
        private ApiPool $pool,
        private CurrentPerson $access,
        private UrlGenerator $urls,
    ) {}

    /**
     * What each task about a registration says, and where it leads.
     *
     * @param  list<Task>  $items  The page's tasks.
     * @return array<string, array{line: ?string, link: ?array{label: string, address: string}}> By the task's id, for the tasks about a registration alone.
     */
    public function of(array $items): array
    {
        $shown = [];
        foreach ($items as $item) {
            if ($item->record->type !== TaskRecordType::Registration) {
                continue;
            }
            $registration = $this->pool->readRegistration($item->record->id)->answer();
            $session = $registration instanceof Registration ? $this->pool->readSession($registration->session->id)->answer() : null;
            if (! $registration instanceof Registration || ! $session instanceof Session) {
                $shown[$item->id] = ['line' => null, 'link' => null];

                continue;
            }
            $shown[$item->id] = [
                'line' => $this->line($registration, $session, $item->person->id ?? null),
                'link' => $this->access->mayCall('listSessionRegistrations')
                    ? ['label' => 'The registration', 'address' => $this->urls->route('admin.sessions.show', ['sessionId' => $registration->session->id]).'#registrant-'.$registration->id]
                    : null,
            ];
        }

        return $shown;
    }

    /**
     * The task's line: the class and its first day, and what it needs that is not held.
     *
     * @param  Registration  $registration  The registration.
     * @param  Session  $session  Its session.
     * @param  ?string  $personId  The person, whose certifications are read; null where the task names nobody.
     */
    private function line(Registration $registration, Session $session, ?string $personId): string
    {
        $line = $registration->session->name.', '.OnItsWayWords::day($session->startsOn).'.';
        $needs = $this->notHeld($session->requiredCertifications ?? [], $personId);

        return $needs === [] ? $line : $line.' Needs '.implode(', ', array_map(static fn (Reference $certification): string => $certification->name, $needs)).'.';
    }

    /**
     * The certifications of a list that the person does not hold: all of them, where what they hold cannot be read.
     *
     * @param  list<Reference>  $required  What the program requires.
     * @param  ?string  $personId  The person.
     * @return list<Reference>
     */
    private function notHeld(array $required, ?string $personId): array
    {
        if ($required === [] || $personId === null) {
            return $required;
        }
        $holdings = $this->pool->listPersonCertificationHoldings($personId, null, self::HOLDINGS)->answer();
        if (! $holdings instanceof CertificationHoldingList) {
            return $required;
        }
        $held = [];
        foreach ($holdings->items as $holding) {
            if (in_array($holding->state, self::HELD, true)) {
                $held[] = $holding->certification->id;
            }
        }

        return array_values(array_filter($required, static fn (Reference $certification): bool => ! in_array($certification->id, $held, true)));
    }
}

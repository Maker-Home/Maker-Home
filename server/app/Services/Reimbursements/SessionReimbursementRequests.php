<?php

declare(strict_types=1);

namespace App\Services\Reimbursements;

use App\Contracts\Permissions\RecordAuthorization;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Http\Resources\Reimbursements\ReimbursementRequest as ReimbursementRequestResource;
use App\Models\People\Person;
use App\Models\Reimbursements\ReimbursementRequest;
use App\Models\Sessions\Session;
use App\Support\Api\Caller;
use App\Support\Api\TokenChoice;

/**
 * A person's own reimbursement requests on each of some sessions, as the read of a session gives them under
 * `yours` (docs/design.md PAY-78, POR-12, API-25): what listPersonReimbursementRequests filtered by the session
 * answers, oldest first, at most as many as a teaching card shows. Given to a person who may read their own
 * requests, by the list's own permission and with a token whose scopes reach the list, and to nobody else. Read
 * in one statement for every session asked, and the answers' own after it.
 */
final readonly class SessionReimbursementRequests
{
    /** The most requests given for one session: as many as a teaching card shows. */
    public const int MOST = 25;

    /**
     * @param  ReimbursementRequestResources  $resources  The answer of each.
     * @param  RecordAuthorization  $permissions  Whether the caller may read the person's requests, asked without stamping a use of a role, since building an answer is none (PRM-8).
     */
    public function __construct(
        private ReimbursementRequestResources $resources,
        private RecordAuthorization $permissions,
    ) {}

    /**
     * The person's own requests on each session; null where the caller may not read them.
     *
     * @param  Caller  $caller  Who is calling, signed in as the person.
     * @param  Person  $person  The person signed in.
     * @param  list<Session>  $sessions  The sessions read.
     * @return ?array<int, list<ReimbursementRequestResource>> By the sessions' row keys, every session given among them.
     */
    public function of(Caller $caller, Person $person, array $sessions): ?array
    {
        $permissions = [Permission::MoneyReimbursementRequestView, Permission::MoneyReimbursementRequestMineView];
        if ($this->permissions->checkRecordUnstamped($caller, $permissions, $person) !== true || ! TokenChoice::admits($caller, $permissions[0], false, TokenScope::Everything)) {
            return null;
        }
        $bySession = [];
        foreach ($sessions as $session) {
            $bySession[$session->id] = [];
        }
        $requests = $sessions === [] ? [] : ReimbursementRequest::query()->where('person_id', $person->id)->whereIn('session_id', array_keys($bySession))->orderBy('id')->get()->all();
        $kept = [];
        foreach ($requests as $request) {
            if (count($bySession[(int) $request->session_id] ?? []) < self::MOST) {
                $bySession[(int) $request->session_id][] = $request;
                $kept[] = $request;
            }
        }
        $answers = $this->resources->of($kept);
        $given = array_map(static fn (): array => [], $bySession);
        foreach ($kept as $index => $request) {
            $given[(int) $request->session_id][] = $answers[$index];
        }

        return $given;
    }
}

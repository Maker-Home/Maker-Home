<?php

declare(strict_types=1);

namespace App\Contracts\Sessions;

use App\Models\People\Person;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Whether a person teaches (POR-12, EVT-11, PRM-15), as the events part answers it: for the
 * read of who is calling, so the member's menu offers Teaching without a call of its own, and for the
 * permission function's relationship `instructor`. Worked out when asked, and stored nowhere.
 */
interface Teaching
{
    /**
     * Whether the person is an instructor of a session that counts now: published or private, not
     * canceled, taking registrations here, and not ended yet or with its attendance not submitted.
     *
     * @param  Person  $person  The person.
     */
    public function isInstructor(Person $person): bool;

    /**
     * Whether a person teaches one event now, by the same rule as {@see self::isInstructor()}: the question of
     * the relationship `instructor`, asked each time so a person taken off it, or a class done with,
     * reaches it no more at once.
     *
     * @param  int  $personKey  The person's row key.
     * @param  int  $sessionKey  The session's row key.
     */
    public function isSessionInstructor(int $personKey, int $sessionKey): bool;

    /**
     * Which of some sessions a person teaches now, by the rule {@see self::isSessionInstructor()} asks of one,
     * found once for all of them: the question of a list that shows on each session whether its instructor
     * may act on it.
     *
     * @param  int  $personKey  The person's row key.
     * @param  list<int>  $sessionKeys  The sessions' row keys.
     * @return list<int> The row keys of those they teach.
     */
    public function listTaught(int $personKey, array $sessionKeys): array;

    /**
     * Which of some sessions each of some people teaches now, as {@see self::listTaught()} answers for one, found
     * once for them all: the question of a list whose rows each name a person who must still teach their session.
     *
     * @param  list<int>  $personKeys  The people's row keys.
     * @param  list<int>  $sessionKeys  The sessions' row keys.
     * @return array<int, list<int>> By the person's row key, the row keys of the sessions they teach; one who teaches none is left out.
     */
    public function listTaughtByEach(array $personKeys, array $sessionKeys): array;

    /**
     * The query of the classes a person teaches now, by the rule {@see self::isSessionInstructor()} asks of one,
     * as their row keys (`sessions.id`), for a query to keep to: the programs part reads the people registered
     * for them as the person's students (EVT-1). Only those of a program, or of one program, where asked.
     *
     * @param  int  $personKey  The person's row key.
     * @param  ?int  $programKey  Only the sessions of this program; null for the classes of any program.
     */
    public function queryClassesTaughtNow(int $personKey, ?int $programKey = null): QueryBuilder;

    /**
     * Whether a person may write, and read, the messages about the registrations of one class now
     * (EVT-46): they are named on it, it is a class not canceled, and its time for messages has not passed,
     * the organization's number of days after it ends. Its attendance plays no part, so the
     * reach outlasts the roster's.
     *
     * @param  int  $personKey  The person's row key.
     * @param  int  $sessionKey  The session's row key.
     */
    public function canMessage(int $personKey, int $sessionKey): bool;

    /**
     * Whether a person is named an instructor of one class now, an event that teaches a program, whatever became
     * of it: canceled, done with or its attendance submitted, as a reimbursement request names it (PAY-74). A person
     * taken off it is named no more.
     *
     * @param  int  $personKey  The person's row key.
     * @param  int  $sessionKey  The session's row key.
     */
    public function isNamedInstructor(int $personKey, int $sessionKey): bool;
}

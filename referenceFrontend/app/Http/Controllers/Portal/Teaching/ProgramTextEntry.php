<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\ApiClient\ApiPool;
use App\ApiClient\PendingCall;
use App\ApiClient\Program;
use App\ApiClient\ProgramType;
use App\ApiClient\Session;
use Illuminate\Contracts\Routing\UrlGenerator;

/**
 * Edit the program among a class's card's rare acts ({@see ShowTeachingCard}): the address of the page where
 * a program's instructors change its description and picture ({@see ShowProgramText}), opened from the card,
 * and whether the person may use it. Only a person on the program's list of instructors may: the program's
 * own answer says so (`yours.instructor`), so the card reads the program, the one call it adds. Where the
 * program cannot be read the act is drawn disabled too. A session has no program, and no such act.
 */
final readonly class ProgramTextEntry
{
    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  UrlGenerator  $urls  The page's address.
     */
    public function __construct(
        private ApiPool $pool,
        private UrlGenerator $urls,
    ) {}

    /**
     * The class's program, added to the request's pool, as {@see of()} reads it; null for a session of an event.
     *
     * @param  Session  $session  The class, as the card read it.
     * @return ?PendingCall<Program>
     */
    public function ask(Session $session): ?PendingCall
    {
        return $session->type === ProgramType::Event ? null : $this->pool->readProgram($session->program->id);
    }

    /**
     * The act for a class; null for a session of an event.
     *
     * @param  Session  $session  The class, as the card read it.
     * @param  ?PendingCall<Program>  $asked  Its program, asked ({@see ask()}); null to read it here.
     * @return ?array{address: string, allowed: bool} Where the act leads, and whether the person may use it.
     */
    public function of(Session $session, ?PendingCall $asked = null): ?array
    {
        if ($session->type === ProgramType::Event) {
            return null;
        }
        $programId = $session->program->id;
        $program = ($asked ?? $this->pool->readProgram($programId))->answer();

        return [
            'address' => $this->urls->route('portal.teaching.programs.text', ['programId' => $programId, ShowProgramText::FROM_EVENT => $session->id]),
            'allowed' => $program instanceof Program && $program->yours?->instructor !== null,
        ];
    }
}

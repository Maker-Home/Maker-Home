<?php

declare(strict_types=1);

namespace Tests\Support;

use Tests\TestCase;

/**
 * What a scripted transport tells of the session or the program a test scripted it to answer, without taking
 * the answer: a test opens a session's or a program's page at the address with its words from it
 * ({@see TestCase::sessionPage()}, {@see TestCase::programAddress()}, docs/design.md POR-24).
 */
trait ScriptsSessionPages
{
    /**
     * The session a call is scripted to answer, not taken: the next answer of readSession for its id, or
     * else the session another scripted answer carries, as a session walk-in code's read does; null where
     * none is.
     *
     * @param  string  $sessionId  The session's id.
     * @return array<string, mixed>|null
     */
    public function scriptedSession(string $sessionId): ?array
    {
        $own = $this->peekResponse('GET', '/api/v1/sessions/'.$sessionId);
        foreach ([...($own === null ? [] : [$own[1]]), ...$this->waitingBodies()] as $json) {
            $body = $json === '' ? null : json_decode($json, true);
            $found = is_array($body) ? self::sessionIn($body, $sessionId) : null;
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /**
     * The name of the program readProgram is scripted to answer for its id, not taken; null where none is.
     *
     * @param  string  $programId  The program's id.
     */
    public function scriptedProgramName(string $programId): ?string
    {
        $own = $this->peekResponse('GET', '/api/v1/programs/'.$programId);
        $body = $own === null || $own[1] === '' ? null : json_decode($own[1], true);
        $name = is_array($body) ? ($body['name'] ?? null) : null;

        return is_string($name) ? $name : null;
    }

    /**
     * Every answer waiting, as JSON.
     *
     * @return list<string>
     */
    abstract private function waitingBodies(): array;

    /**
     * The session with an id in a body: the body itself, or its `session`.
     *
     * @param  array<array-key, mixed>  $body  The body.
     * @param  string  $sessionId  The session's id.
     * @return array<string, mixed>|null
     */
    private static function sessionIn(array $body, string $sessionId): ?array
    {
        foreach ([$body, $body['session'] ?? null] as $candidate) {
            if (is_array($candidate) && ($candidate['id'] ?? null) === $sessionId && isset($candidate['program'], $candidate['startsOn'])) {
                /** @var array<string, mixed> $candidate */
                return $candidate;
            }
        }

        return null;
    }
}

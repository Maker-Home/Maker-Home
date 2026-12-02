<?php

declare(strict_types=1);

namespace Tests\Support;

use App\ApiClient\AccountInclude;
use App\ApiClient\PersonInclude;

/**
 * A test transport's read of a person or of a payer's account that names includes, answered as the server
 * answers it (docs/design.md API-25): each include named is the first page of its list, the list under the
 * person's path that bears its name, as the test scripted that list's answer, given beside the record under
 * `included` and offered in `includable`; an include whose list the test scripted no answer for, or
 * refused as not found or not permitted, is left out, as the server leaves out one the caller may not be
 * given; one whose list the test scripted as failing otherwise is offered and not given, as the server
 * answers one it could not read just then. What the test scripted
 * in the record's own answer stands: an include it gives, offers or holds back is taken as scripted, and
 * its list is not read. The list's answer is taken as a call of it would take it, and no call is recorded,
 * since the page made none. An include the read does not name is offered all the same where its list's
 * answer would be, as the server offers every include the caller may be given; its list's answer is left
 * for the page's own call of it.
 */
trait GivesIncludes
{
    /** The reads whose includes are lists under the person's path: a person, and the account a payer has. */
    private const string READS_WITH_INCLUDES = '#^(/api/v1/people/[A-Za-z0-9]+)(/account)?$#';

    /**
     * The answer to a read with each include it names given as the server gives it.
     *
     * @param  string  $path  The read's path.
     * @param  array<string, string>  $query  The read's query.
     * @param  int  $status  The answer's status.
     * @param  string  $answer  The answer's JSON body as scripted.
     */
    private function withIncludes(string $path, array $query, int $status, string $answer): string
    {
        if ($status !== 200 || ! isset($query['include']) || preg_match(self::READS_WITH_INCLUDES, $path, $matched) !== 1) {
            return $answer;
        }
        $body = json_decode($answer, true);
        if (! is_array($body)) {
            return $answer;
        }
        $included = is_array($body['included'] ?? null) ? $body['included'] : [];
        $includable = is_array($body['includable'] ?? null) ? $body['includable'] : [];
        $waiting = is_array($body['includeWaiting'] ?? null) ? $body['includeWaiting'] : [];
        $named = explode(',', $query['include']);
        $every = array_map(static fn (\BackedEnum $include): string => (string) $include->value, ($matched[2] ?? '') === '' ? PersonInclude::cases() : AccountInclude::cases());
        foreach ($every as $name) {
            if (array_key_exists($name, $included) || in_array($name, $includable, true) || in_array($name, $waiting, true)) {
                continue;
            }
            $path = $matched[1].'/'.$name;
            $list = in_array($name, $named, true) ? $this->takeAnswer('GET', $path) : $this->peekAnswer('GET', $path);
            if ($list === null || in_array($list[0], [403, 404], true)) {
                continue;
            }
            if ($list[0] === 200 && in_array($name, $named, true)) {
                $included[$name] = json_decode($list[1], true);
            }
            $includable[] = $name;
        }
        $body['included'] = $included === [] ? new \stdClass : $included;
        $body['includable'] = $includable;
        $body['includeWaiting'] = $waiting;

        return (string) json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    /**
     * The answer a call of a list's first page would be given, taken as that call would take it; null where
     * nothing is scripted for it.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $path  The list's path.
     * @return array{0: int, 1: string, 2: array<string, string>}|null
     */
    abstract private function takeAnswer(string $method, string $path): ?array;

    /**
     * The answer a call of a list's first page would be given, left for that call; null where nothing is
     * scripted for it.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $path  The list's path.
     * @return array{0: int, 1: string, 2: array<string, string>}|null
     */
    abstract private function peekAnswer(string $method, string $path): ?array;
}

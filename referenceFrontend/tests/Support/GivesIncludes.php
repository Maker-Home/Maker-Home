<?php

declare(strict_types=1);

namespace Tests\Support;

use App\ApiClient\AccountInclude;
use App\ApiClient\CertificationInclude;
use App\ApiClient\DocumentInclude;
use App\ApiClient\ItemInclude;
use App\ApiClient\PersonInclude;
use App\ApiClient\ProgramInclude;
use App\ApiClient\SessionInclude;

/**
 * A test transport's read of a person, of a payer's account, of a session, of a program, of an item or of a document that names
 * includes, answered as the server answers it (docs/design.md API-25): each include named is the first page of its
 * list, the list under the record's path (the person's, for an account) that bears its name, or for a list of every
 * record of its type the list kept to the record, as the test scripted that list's answer, given beside the record under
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
    /** The reads whose includes are lists under the record's path: a person, the account a payer has, a session, a program, an item and a document. */
    private const string READS_WITH_INCLUDES = '#^(/api/v1/(people|sessions|programs|items|documents|certifications)/[A-Za-z0-9]+)(/account)?$#';

    /** The includes whose list is one of every record of its type, kept to the record by a filter: the list's path, by the read's part and the include's name. */
    private const array LISTS_OF_EVERY_RECORD = [
        'people registrationBlocks' => '/api/v1/registrationBlocks',
        'programs directorySyncs' => '/api/v1/directorySyncs',
        'certifications holdings' => '/api/v1/certificationHoldings',
    ];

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
        if ($path === '/api/v1/tokens/current') {
            return $this->withAppData($query, $status, $answer);
        }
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
        $cases = match (true) {
            ($matched[3] ?? '') !== '' => AccountInclude::cases(),
            $matched[2] === 'sessions' => SessionInclude::cases(),
            $matched[2] === 'programs' => ProgramInclude::cases(),
            $matched[2] === 'items' => ItemInclude::cases(),
            $matched[2] === 'documents' => DocumentInclude::cases(),
            $matched[2] === 'certifications' => CertificationInclude::cases(),
            default => PersonInclude::cases(),
        };
        $every = array_map(static fn (\BackedEnum $include): string => (string) $include->value, $cases);
        foreach ($every as $name) {
            if (array_key_exists($name, $included) || in_array($name, $includable, true) || in_array($name, $waiting, true)) {
                continue;
            }
            $path = self::LISTS_OF_EVERY_RECORD[$matched[2].' '.$name] ?? $matched[1].'/'.$name;
            $list = in_array($name, $named, true) ? $this->takeResponse('GET', $path) : $this->peekResponse('GET', $path);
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
     * The read of who is calling with the app data it names given as the server gives it: what the test scripted
     * for readAppData of the person and an app, taken as that call would take it, and no call recorded; left
     * out where nothing is scripted for it, or it was refused.
     *
     * @param  array<string, string>  $query  The read's query.
     * @param  int  $status  The answer's status.
     * @param  string  $answer  The answer's JSON body as scripted.
     */
    private function withAppData(array $query, int $status, string $answer): string
    {
        $body = json_decode($answer, true);
        if ($status !== 200 || ! in_array('appData', explode(',', $query['include'] ?? ''), true) || ! is_array($body) || array_key_exists('includable', $body) || ! is_string($body['person']['id'] ?? null)) {
            return $answer;
        }
        $given = null;
        foreach ($this->scriptedPaths('GET') as $path) {
            if (preg_match('#^/api/v1/people/'.preg_quote($body['person']['id'], '#').'/appData/[^/]+$#', $path) === 1) {
                $given = $this->takeResponse('GET', $path);

                break;
            }
        }
        $body['included'] = $given !== null && $given[0] === 200 ? ['appData' => json_decode($given[1], false, 512, JSON_THROW_ON_ERROR)] : new \stdClass;
        $body['includable'] = $given !== null && $given[0] === 200 ? ['appData'] : [];
        $body['includeWaiting'] = [];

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
    abstract private function takeResponse(string $method, string $path): ?array;

    /**
     * The paths an answer is scripted for under one method.
     *
     * @param  string  $method  The HTTP method.
     * @return list<string>
     */
    abstract private function scriptedPaths(string $method): array;

    /**
     * The answer a call of a list's first page would be given, left for that call; null where nothing is
     * scripted for it.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $path  The list's path.
     * @return array{0: int, 1: string, 2: array<string, string>}|null
     */
    abstract private function peekResponse(string $method, string $path): ?array;
}

<?php

declare(strict_types=1);

namespace Tests\Support\Standards;

use App\Enums\Catalogue\Verb;

/**
 * The path rule (docs/codingStandards.md, API; docs/design.md API-1): what a path's words may be, judged over a set
 * of routes. A word is judged by the address it stands at, its path with each id written `*`, never by the word
 * alone, since one word is a part at one address and a collection at another.
 *
 * 1. A segment is a word in lowerCamelCase, an id in braces, or `current`. An id or `current` follows a word.
 * 2. A collection is an address that ends in a word and that some path of the set follows with an id or
 *    `current`. A list is one whose GET answers a page. Every other address that ends in a word is a part, the
 *    one thing of its type that a record has, or a verb. A part may be a list too, where it is set whole.
 * 3. A verb is a case of {@see Verb}. It is the last word of its path, under POST, and nowhere else.
 * 4. GET ends on a collection, a list, an id, `current` or a part.
 * 5. PUT, PATCH and DELETE end on an id or `current`, or on a part whose address is a line of the census of parts.
 *    A PUT or a DELETE that ends on a collection sets or removes it whole, and passes only by name.
 * 6. POST ends on a verb, or on a collection or a list, where it makes a record of it. A POST that ends on any
 *    other word passes only by name: a create whose record is read at another address, or a step of a
 *    first-party frontend's sign-in flow. No address takes both a POST and a PUT.
 *
 * A line of a census whose route is not in the set fails too. A route is judged for its first failure alone: a
 * POST that fails for its own word is not failed again for the PUT at its address.
 */
final readonly class PathRule
{
    /**
     * @param  array<string, list<string>>  $parts  The census of parts: {@see PathCensus::PARTS}.
     * @param  array<string, array{method: string, path: string, reason: string}>  $wholeCollections  {@see PathCensus::WHOLE_COLLECTIONS}.
     * @param  array<string, array{path: string, reason: string}>  $createsElsewhere  {@see PathCensus::CREATES_READ_ELSEWHERE}.
     * @param  array<string, array{operations: list<string>, reason: string}>  $signInFlows  {@see PathCensus::SIGN_IN_FLOWS}.
     */
    public function __construct(
        private array $parts = PathCensus::PARTS,
        private array $wholeCollections = PathCensus::WHOLE_COLLECTIONS,
        private array $createsElsewhere = PathCensus::CREATES_READ_ELSEWHERE,
        private array $signInFlows = PathCensus::SIGN_IN_FLOWS,
    ) {}

    /**
     * Whether a segment is an id in braces or `current`.
     *
     * @param  string  $segment  The segment.
     */
    public static function isId(string $segment): bool
    {
        return $segment === 'current' || preg_match('/^\{[a-z][A-Za-z0-9]*\}$/', $segment) === 1;
    }

    /**
     * Whether a segment is a word in lowerCamelCase.
     *
     * @param  string  $segment  The segment.
     */
    public static function isWord(string $segment): bool
    {
        return $segment !== 'current' && preg_match('/^[a-z][A-Za-z0-9]*$/', $segment) === 1;
    }

    /**
     * Every failure of a set of routes, each with the route or the census line it is of.
     *
     * @param  list<PathRoute>  $routes  The routes.
     * @return list<array{route: string, failure: PathFailure}>
     */
    public function judge(array $routes): array
    {
        [$collections, $lists, $ends] = self::addresses($routes);
        $findings = [];
        $methodsAt = [];
        foreach ($routes as $route) {
            $failure = $this->failureOf($route, $collections, $lists, $ends);
            if ($failure !== null) {
                $findings[] = ['route' => $route->label(), 'failure' => $failure];
            }
            $methodsAt[$route->address(count($route->segments()))][$route->method] = $route;
        }
        foreach ($methodsAt as $methods) {
            if (isset($methods['POST'], $methods['PUT']) && ! in_array($methods['POST']->label(), array_column($findings, 'route'), true)) {
                $findings[] = ['route' => $methods['POST']->label(), 'failure' => PathFailure::PostAndPut];
            }
        }

        return [...$findings, ...$this->unusedLines($routes)];
    }

    /**
     * Each failure as a line: the route, and what is wrong.
     *
     * @param  list<PathRoute>  $routes  The routes.
     * @return list<string>
     */
    public function lines(array $routes): array
    {
        return array_map(static fn (array $finding): string => "{$finding['route']}: {$finding['failure']->words()}", $this->judge($routes));
    }

    /**
     * The collections, the lists and what each address is ended on by, over the set.
     *
     * @param  list<PathRoute>  $routes  The routes.
     * @return array{0: array<string, true>, 1: array<string, true>, 2: array<string, array<string, true>>} The
     *                                                                                                      collections, the lists, and the methods that end on each address.
     */
    private static function addresses(array $routes): array
    {
        $collections = [];
        $lists = [];
        $ends = [];
        foreach ($routes as $route) {
            $segments = $route->segments();
            foreach ($segments as $index => $segment) {
                if ($index > 0 && self::isId($segment) && self::isWord($segments[$index - 1])) {
                    $collections[$route->address($index)] = true;
                }
            }
            $address = $route->address(count($segments));
            $ends[$address][$route->method] = true;
            if ($route->method === 'GET' && $route->answersPage && $segments !== [] && self::isWord($segments[count($segments) - 1])) {
                $lists[$address] = true;
            }
        }

        return [$collections, $lists, $ends];
    }

    /**
     * What is wrong with one route; null where it passes.
     *
     * @param  PathRoute  $route  The route.
     * @param  array<string, true>  $collections  The collections of the set.
     * @param  array<string, true>  $lists  The lists of the set.
     * @param  array<string, array<string, true>>  $ends  The methods that end on each address of the set.
     */
    private function failureOf(PathRoute $route, array $collections, array $lists, array $ends): ?PathFailure
    {
        $segments = $route->segments();
        foreach ($segments as $index => $segment) {
            if (! self::isWord($segment) && ! self::isId($segment)) {
                return PathFailure::NotASegment;
            }
            if (self::isId($segment) && ($index === 0 || ! self::isWord($segments[$index - 1]))) {
                return PathFailure::IdFollowsNoWord;
            }
            if ($index < count($segments) - 1 && Verb::tryFrom($segment) !== null) {
                return PathFailure::VerbNotLast;
            }
        }
        if ($segments === []) {
            return null;
        }
        $last = $segments[count($segments) - 1];
        $address = $route->address(count($segments));
        if (Verb::tryFrom($last) !== null && $route->method !== 'POST') {
            return PathFailure::VerbNotPost;
        }

        return match ($route->method) {
            'GET', 'HEAD' => null,
            'POST' => $this->postFailure($route, $last, $address, $collections, $lists, $ends),
            default => $this->changeFailure($route, $last, $address, $collections),
        };
    }

    /**
     * What is wrong with a POST; null where it passes.
     *
     * @param  PathRoute  $route  The route.
     * @param  string  $last  Its last segment.
     * @param  string  $address  Its address.
     * @param  array<string, true>  $collections  The collections of the set.
     * @param  array<string, true>  $lists  The lists of the set.
     * @param  array<string, array<string, true>>  $ends  The methods that end on each address of the set.
     */
    private function postFailure(PathRoute $route, string $last, string $address, array $collections, array $lists, array $ends): ?PathFailure
    {
        if (self::isId($last)) {
            return PathFailure::PostOnId;
        }
        if (Verb::tryFrom($last) !== null || isset($collections[$address]) || isset($lists[$address])) {
            return null;
        }
        if (($this->createsElsewhere[$route->operationId]['path'] ?? null) === $route->path || ($route->firstParty && $this->underSignInFlow($address))) {
            return null;
        }
        if (isset($this->parts[$address]) || array_diff(array_keys($ends[$address] ?? []), ['POST']) !== []) {
            return PathFailure::PostOnPart;
        }
        foreach (array_keys($collections) as $collection) {
            if (str_ends_with($collection, '/'.$last)) {
                return PathFailure::CollectionElsewhere;
            }
        }

        return PathFailure::UndeclaredVerb;
    }

    /**
     * What is wrong with a PUT, a PATCH or a DELETE; null where it passes.
     *
     * @param  PathRoute  $route  The route.
     * @param  string  $last  Its last segment.
     * @param  string  $address  Its address.
     * @param  array<string, true>  $collections  The collections of the set.
     */
    private function changeFailure(PathRoute $route, string $last, string $address, array $collections): ?PathFailure
    {
        if (self::isId($last)) {
            return null;
        }
        if (isset($collections[$address])) {
            $named = $this->wholeCollections[$route->operationId] ?? null;

            return $route->method !== 'PATCH' && $named !== null && $named['method'] === $route->method && $named['path'] === $route->path ? null : PathFailure::CollectionNotNamed;
        }

        return in_array($route->method, $this->parts[$address] ?? [], true) ? null : PathFailure::PartNotInCensus;
    }

    /**
     * Whether an address is one of the sign-in flows' or under one.
     *
     * @param  string  $address  The address.
     */
    private function underSignInFlow(string $address): bool
    {
        foreach (array_keys($this->signInFlows) as $flow) {
            if ($address === $flow || str_starts_with($address, $flow.'/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Each line of a census whose route is not in the set.
     *
     * @param  list<PathRoute>  $routes  The routes.
     * @return list<array{route: string, failure: PathFailure}>
     */
    private function unusedLines(array $routes): array
    {
        $at = [];
        $byOperation = [];
        $flows = [];
        foreach ($routes as $route) {
            $address = $route->address(count($route->segments()));
            $at[$route->method.' '.$address] = true;
            $byOperation[$route->operationId] = $route;
            foreach (array_keys($this->signInFlows) as $flow) {
                if ($route->method === 'POST' && $route->firstParty && ($address === $flow || str_starts_with($address, $flow.'/'))) {
                    $flows[$flow] = true;
                }
            }
        }
        $unused = [];
        foreach ($this->parts as $address => $methods) {
            foreach ($methods as $method) {
                if (! isset($at[$method.' '.$address])) {
                    $unused[] = "the census of parts' line {$method} {$address}";
                }
            }
        }
        foreach ($this->wholeCollections as $operation => $line) {
            $route = $byOperation[$operation] ?? null;
            if ($route === null || $route->method !== $line['method'] || $route->path !== $line['path']) {
                $unused[] = "the census of collections set whole's line {$operation} ({$line['method']} {$line['path']})";
            }
        }
        foreach ($this->createsElsewhere as $operation => $line) {
            $route = $byOperation[$operation] ?? null;
            if ($route === null || $route->method !== 'POST' || $route->path !== $line['path']) {
                $unused[] = "the census of creates read elsewhere's line {$operation} (POST {$line['path']})";
            }
        }
        foreach (array_keys($this->signInFlows) as $flow) {
            if (! isset($flows[$flow])) {
                $unused[] = "the census of sign-in flows' line {$flow}";
            }
        }

        return array_map(static fn (string $line): array => ['route' => $line, 'failure' => PathFailure::CensusLineUnused], $unused);
    }
}

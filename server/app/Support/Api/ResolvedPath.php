<?php

declare(strict_types=1);

namespace App\Support\Api;

use Illuminate\Http\Request;

/**
 * The records an operation's path named, as the path-resolving step found them, kept on the request for
 * the record-permission and reauthentication steps.
 */
final readonly class ResolvedPath
{
    /** The request attribute it is kept under. */
    private const string ATTRIBUTE = 'mh.resolvedPath';

    /**
     * @param  array<string, object>  $records  Each path parameter's record, in path order.
     * @param  list<string>  $ids  The ids as the path gave them, in the same order.
     */
    public function __construct(
        public array $records,
        public array $ids,
    ) {}

    /**
     * What the step kept on a request.
     *
     * @param  Request  $request  A request that has passed that step.
     *
     * @throws \LogicException When the step has not run.
     */
    public static function of(Request $request): self
    {
        $resolved = $request->attributes->get(self::ATTRIBUTE);
        if (! $resolved instanceof self) {
            throw new \LogicException("The path's records are asked for before the API layer resolved them.");
        }

        return $resolved;
    }

    /**
     * What the step kept on a request; null where it kept nothing.
     *
     * @param  Request  $request  The request.
     */
    public static function find(Request $request): ?self
    {
        $resolved = $request->attributes->get(self::ATTRIBUTE);

        return $resolved instanceof self ? $resolved : null;
    }

    /**
     * Keep these on a request.
     *
     * @param  Request  $request  The request.
     */
    public function keepOn(Request $request): void
    {
        $request->attributes->set(self::ATTRIBUTE, $this);
    }
}

<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Contracts\PathRecordResolver;
use Closure;

/**
 * Which resolver turns each path parameter into its record (docs/design.md SEC-10): one per parameter
 * name, registered by the part that owns the record, in its service provider's `boot()`:
 *
 *     $this->app->make(PathRecords::class)->register('personId', fn (): PathRecordResolver => $this->app->make(PersonPathResolver::class));
 *
 * A parameter means one thing everywhere, so registering a name twice is a bug in a part and throws. The
 * route walk fails an operation whose path has a parameter that nothing resolves.
 */
final class PathRecords
{
    /** @var array<string, Closure(): PathRecordResolver> */
    private array $factories = [];

    /** @var array<string, PathRecordResolver> */
    private array $made = [];

    /**
     * Register the resolver of one path parameter.
     *
     * @param  string  $parameter  The parameter's name, as the path writes it: `personId`.
     * @param  Closure(): PathRecordResolver  $factory  Makes the resolver when it is first needed.
     *
     * @throws \LogicException When the name is registered already.
     */
    public function register(string $parameter, Closure $factory): void
    {
        if (isset($this->factories[$parameter])) {
            throw new \LogicException("The path parameter {$parameter} is resolved twice.");
        }
        $this->factories[$parameter] = $factory;
    }

    /**
     * Whether a parameter has a resolver.
     *
     * @param  string  $parameter  The parameter's name.
     */
    public function has(string $parameter): bool
    {
        return isset($this->factories[$parameter]);
    }

    /**
     * The resolver of a parameter.
     *
     * @param  string  $parameter  The parameter's name.
     *
     * @throws \LogicException When nothing resolves it: the operation is not whole.
     */
    public function resolverFor(string $parameter): PathRecordResolver
    {
        if (! isset($this->factories[$parameter])) {
            throw new \LogicException("Nothing resolves the path parameter {$parameter}.");
        }

        return $this->made[$parameter] ??= ($this->factories[$parameter])();
    }
}

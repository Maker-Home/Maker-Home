<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Contracts\PathRecordResolver;
use App\Contracts\PathRecordResource;
use Closure;

/**
 * Which resolver turns each path parameter into its record (docs/design.md SEC-10): one per parameter
 * name, registered by the part that owns the record, in its service provider's `boot()`:
 *
 *     $this->app->make(PathRecords::class)->register('personId', fn (): PathRecordResolver => $this->app->make(PersonPathResolver::class));
 *
 * A parameter means one thing everywhere, so registering a name twice is a bug in a part and throws. The
 * route walk fails an operation whose path has a parameter that nothing resolves.
 *
 * Beside its resolver, a part registers the answer of each record a write's `If-Match` may name
 * ({@see PathRecordResource}, docs/design.md API-26): under the path parameter that names the record, or, for a
 * record named by nothing of its own, under its type in lowerCamelCase (`checkoutState`). One name means one
 * thing everywhere here too, so it is registered once, and the route walk fails a write that declares
 * `If-Match` of a name with no answer.
 */
final class PathRecords
{
    /** @var array<string, Closure(): PathRecordResolver> */
    private array $factories = [];

    /** @var array<string, PathRecordResolver> */
    private array $made = [];

    /** @var array<string, Closure(): PathRecordResource> */
    private array $resourceFactories = [];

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

    /**
     * Register the answer of the record one name stands for, which a write's `If-Match` is compared with.
     *
     * @param  string  $name  The path parameter that names the record, `documentId`, or the record's type in
     *                        lowerCamelCase where nothing of its own names it, `checkoutState`.
     * @param  Closure(): PathRecordResource  $factory  Makes the answer each time a write needs it, so it is built
     *                                                  from the services as they stand.
     *
     * @throws \LogicException When the name is registered already.
     */
    public function registerResource(string $name, Closure $factory): void
    {
        if (isset($this->resourceFactories[$name])) {
            throw new \LogicException("The record {$name} is answered twice.");
        }
        $this->resourceFactories[$name] = $factory;
    }

    /**
     * Whether a name has a record's answer.
     *
     * @param  string  $name  The path parameter, or the record's type.
     */
    public function hasResource(string $name): bool
    {
        return isset($this->resourceFactories[$name]);
    }

    /**
     * The record's answer a name stands for.
     *
     * @param  string  $name  The path parameter, or the record's type.
     *
     * @throws \LogicException When nothing answers it: the operation is not whole.
     */
    public function getResource(string $name): PathRecordResource
    {
        if (! isset($this->resourceFactories[$name])) {
            throw new \LogicException("Nothing answers the record {$name}.");
        }

        return ($this->resourceFactories[$name])();
    }
}

<?php

declare(strict_types=1);

namespace App\Support\Contract;

/**
 * The named schemas of one contract as it is written: each name is defined once, by one origin (a class,
 * or an operation's input), and a second origin under a name already taken stops the generator. A
 * schema's name is reserved before its body is written, so a class that names itself through a field is written once.
 */
final class SchemaRegistry
{
    /** @var array<string, array<string, mixed>> */
    private array $schemas = [];

    /** @var array<string, string> Name to what defined it. */
    private array $origins = [];

    /**
     * @param  array<string, array<string, mixed>>  $shared  The schemas the frame gives, defined by nobody.
     */
    public function __construct(array $shared = [])
    {
        foreach ($shared as $name => $schema) {
            $this->schemas[$name] = $schema;
            $this->origins[$name] = 'the contract frame';
        }
    }

    /**
     * A reference to a named schema, built the first time its origin asks.
     *
     * @param  string  $name  The schema's name.
     * @param  string  $origin  What defines it, such as a class name.
     * @param  \Closure(): array<string, mixed>  $build  Builds the schema.
     * @return array{'$ref': string}
     *
     * @throws ContractError When another origin has the name.
     */
    public function reference(string $name, string $origin, \Closure $build): array
    {
        if (isset($this->origins[$name])) {
            if ($this->origins[$name] !== $origin) {
                throw new ContractError(["the schema {$name} is both {$this->origins[$name]} and {$origin}"]);
            }

            return self::refTo($name);
        }
        $this->origins[$name] = $origin;
        $this->schemas[$name] = $build();

        return self::refTo($name);
    }

    /**
     * The reference to a schema by name.
     *
     * @param  string  $name  The schema's name.
     * @return array{'$ref': string}
     */
    public static function refTo(string $name): array
    {
        return ['$ref' => '#/components/schemas/'.$name];
    }

    /**
     * A named schema written so far, by its name; null where none has the name.
     *
     * @param  string  $name  The schema's name.
     * @return ?array<string, mixed>
     */
    public function schema(string $name): ?array
    {
        return $this->schemas[$name] ?? null;
    }

    /**
     * What defined a named schema, such as its resource class; null where none has the name.
     *
     * @param  string  $name  The schema's name.
     */
    public function origin(string $name): ?string
    {
        return $this->origins[$name] ?? null;
    }

    /**
     * Every schema, by name in name order.
     *
     * @return array<string, array<string, mixed>>
     */
    public function all(): array
    {
        $schemas = $this->schemas;
        ksort($schemas, SORT_STRING);

        return $schemas;
    }
}

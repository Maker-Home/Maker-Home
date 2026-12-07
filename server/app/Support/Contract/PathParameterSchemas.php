<?php

declare(strict_types=1);

namespace App\Support\Contract;

/**
 * What each path parameter holds, as the contract writes it (docs/design.md API-1, SEC-10).
 *
 * Every id in a path is a public id, so a parameter whose name ends in `Id` is one, with nothing to
 * declare. Any other parameter is declared by the part that owns it, in its service provider's `boot()`,
 * with an enum of its values or a pattern its text keeps:
 *
 *     $this->app->make(PathParameterSchemas::class)->declare('taskListKey', 'The task list\'s key.', enum: TaskListKey::class);
 *
 * A parameter means one thing everywhere, so declaring a name twice throws, and the generator stops at a
 * parameter that is neither an id nor declared.
 */
final class PathParameterSchemas
{
    /** @var array<string, array{description: string, enum: ?class-string<\BackedEnum>, pattern: ?string, maxLength: ?int}> */
    private array $declared = [];

    /**
     * Declare one path parameter that is not an id.
     *
     * @param  string  $parameter  The parameter's name, as the path writes it: `taskListKey`.
     * @param  string  $description  What it names, for the contract.
     * @param  ?class-string<\BackedEnum>  $enum  The enum whose values it takes; null when a pattern says it.
     * @param  ?string  $pattern  The regular expression its text keeps, without delimiters.
     * @param  ?int  $maxLength  The most characters it has.
     *
     * @throws \LogicException When the name is declared already, or neither an enum nor a pattern is given.
     */
    public function declare(string $parameter, string $description, ?string $enum = null, ?string $pattern = null, ?int $maxLength = null): void
    {
        if (isset($this->declared[$parameter])) {
            throw new \LogicException("The path parameter {$parameter} is declared twice.");
        }
        if (($enum === null) === ($pattern === null)) {
            throw new \LogicException("The path parameter {$parameter} is declared with an enum or a pattern, and not both.");
        }
        $this->declared[$parameter] = ['description' => $description, 'enum' => $enum, 'pattern' => $pattern, 'maxLength' => $maxLength];
    }

    /**
     * What a parameter was declared as, if it was.
     *
     * @param  string  $parameter  The parameter's name.
     * @return ?array{description: string, enum: ?class-string<\BackedEnum>, pattern: ?string, maxLength: ?int}
     */
    public function declared(string $parameter): ?array
    {
        return $this->declared[$parameter] ?? null;
    }
}

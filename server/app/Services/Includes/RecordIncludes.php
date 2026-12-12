<?php

declare(strict_types=1);

namespace App\Services\Includes;

use App\Contracts\Includes\RecordInclude;
use App\Contracts\Includes\RecordIncludeName;
use App\Enums\Catalogue\Reauthentication;
use App\Support\Api\PageRequest;
use Illuminate\Container\Attributes\Singleton;

/**
 * Every include of every record's read, each with what gives it (docs/design.md API-25, R578, P12). The
 * part that keeps an include's records adds it once, under its name, from its own service provider's
 * `boot()`, and the read changes no line when a part lands.
 *
 * A part adds a closure that makes its include, so nothing an include depends on is built at boot in
 * every process: it is made the first time its read is asked, and once. An include declares itself
 * whole or is refused when it is made: under the name it was added with, with a reauthentication of none or a
 * recent one, and as a list, with the operation that continues it and a size from 1 to 200, or as an
 * object, with its resource class, and never both.
 *
 * One per process, so what the parts added is kept.
 */
#[Singleton]
final class RecordIncludes
{
    /** @var array<string, array<string, array{name: RecordIncludeName, make: \Closure(): RecordInclude}>> What makes each include, by its read and then its name's value. */
    private array $makers = [];

    /** @var array<string, array<string, RecordInclude>> Each include made so far, by its read and then its name's value. */
    private array $made = [];

    /**
     * Add one include.
     *
     * @param  RecordIncludeName  $name  The name it is asked for by, whose enum names its read.
     * @param  \Closure(): RecordInclude  $make  What makes it, called the first time its read is asked.
     *
     * @throws \LogicException When an include of that name is added already.
     */
    public function add(RecordIncludeName $name, \Closure $make): void
    {
        $read = $name::read();
        if (isset($this->makers[$read][(string) $name->value])) {
            throw new \LogicException("The include {$name->value} of {$read} is added twice: one part gives an include.");
        }
        $this->makers[$read][(string) $name->value] = ['name' => $name, 'make' => $make];
    }

    /**
     * The reads an include is added for, in the order they were first added to.
     *
     * @return list<string> Operation ids.
     */
    public function reads(): array
    {
        return array_keys($this->makers);
    }

    /**
     * The includes of a read, in the order of their enum's cases, each made once.
     *
     * @param  string  $read  The read's operation id.
     * @return list<RecordInclude> None for a read no include is added for.
     *
     * @throws \LogicException When an include made does not declare itself whole.
     */
    public function of(string $read): array
    {
        $makers = $this->makers[$read] ?? [];
        if ($makers === []) {
            return [];
        }
        $first = reset($makers)['name'];
        $includes = [];
        foreach ($first::cases() as $case) {
            /** @var RecordIncludeName $case */
            $value = (string) $case->value;
            if (! isset($makers[$value])) {
                continue;
            }
            if (! isset($this->made[$read][$value])) {
                $this->made[$read][$value] = self::checked($case, ($makers[$value]['make'])());
            }
            $includes[] = $this->made[$read][$value];
        }

        return $includes;
    }

    /**
     * An include as made, once it is seen to declare itself whole.
     *
     * @param  RecordIncludeName  $name  The name it was added under.
     * @param  RecordInclude  $include  What was made.
     *
     * @throws \LogicException For each way it does not.
     */
    private static function checked(RecordIncludeName $name, RecordInclude $include): RecordInclude
    {
        $read = $name::read();
        if ($include->name() !== $name) {
            throw new \LogicException("The include added as {$name->value} of {$read} gives {$include->name()->value}.");
        }
        if ($include->reauthentication() === Reauthentication::Each) {
            throw new \LogicException("The include {$name->value} of {$read} asks a reauthentication for each call, which the layer claims before the read runs; an include asks none or a recent one.");
        }
        if (($include->getListOperationId() === null) === ($include->resource() === null)) {
            throw new \LogicException("The include {$name->value} of {$read} is a list, with the operation that continues it, or an object, with its resource class, and not both or neither.");
        }
        $size = $include->size();
        if ($include->getListOperationId() !== null && ($size === null || $size < 1 || $size > PageRequest::MAXIMUM_LIMIT)) {
            throw new \LogicException("The include {$name->value} of {$read} is a list, and declares a size from 1 to ".PageRequest::MAXIMUM_LIMIT.'.');
        }
        if ($include->resource() !== null && $size !== null) {
            throw new \LogicException("The include {$name->value} of {$read} is an object, which has no size.");
        }

        return $include;
    }
}

<?php

declare(strict_types=1);

namespace App\Support\Stage;

use App\Enums\Catalogue\RefusalCode;
use App\Support\Refusal;
use Closure;
use Illuminate\Database\Eloquent\Model;

/**
 * Runs one method of a fixture class by name, for the browser stage's fixture address
 * (App\Http\Controllers\Stage\RunFixture), and turns what it made into plain values.
 *
 * A fixture is any class `<Name>Fixture` in the fixtures' namespace, named here in lowerCamelCase
 * (`person` is `PersonFixture`), so a part that adds a fixture adds nothing here. A method can be called
 * when the class itself declares it, public and not static; the arguments are named, JSON values only,
 * each a parameter of the method. The fixture is made by the container, so it takes its services as an
 * operation would. What it made is answered as plain values: a record as its type and its public id,
 * never its row key; an enum as its value; a moment in ISO 8601; a list or a map of those, item by item.
 */
final readonly class FixtureCaller
{
    /** The namespace the fixture classes are in. */
    public const string FIXTURES = 'Database\\Fixtures\\';

    /** The pattern of a fixture's or a method's name. */
    public const string NAME_PATTERN = '/^[a-z][A-Za-z0-9]*$/';

    /**
     * @param  Closure(class-string): object  $make  Makes a fixture with its services: the container.
     * @param  string  $namespace  The namespace the fixture classes are in.
     */
    public function __construct(
        private Closure $make,
        private string $namespace = self::FIXTURES,
    ) {}

    /**
     * Run a fixture's method with named arguments.
     *
     * @param  string  $fixture  The fixture's name, lowerCamelCase.
     * @param  string  $method  The method's name.
     * @param  array<array-key, mixed>  $arguments  The arguments by parameter name, as decoded from JSON.
     * @return FixtureResult|Refusal What the method made; notFound for a fixture or a method that cannot
     *                               be called, malformed for arguments the method does not take.
     *
     * @throws \UnexpectedValueException When the method made something that has no plain form, or a record
     *                                   with no public id.
     */
    public function call(string $fixture, string $method, array $arguments): FixtureResult|Refusal
    {
        $className = $this->namespace.ucfirst($fixture).'Fixture';
        if (preg_match(self::NAME_PATTERN, $fixture) !== 1 || preg_match(self::NAME_PATTERN, $method) !== 1 || ! class_exists($className)) {
            return new Refusal(RefusalCode::NotFound, 'There is no such fixture.', "There is no fixture named {$fixture}.");
        }
        $reflection = new \ReflectionClass($className);
        $callable = $reflection->hasMethod($method) ? $reflection->getMethod($method) : null;
        if ($callable === null || ! $callable->isPublic() || $callable->isStatic() || $callable->isConstructor()
            || $callable->getDeclaringClass()->getName() !== $className) {
            return new Refusal(RefusalCode::NotFound, 'There is no such fixture.', "The fixture {$fixture} has no method {$method} to call.");
        }
        $parameters = array_map(static fn (\ReflectionParameter $parameter): string => $parameter->getName(), $callable->getParameters());
        $wrong = [];
        foreach ($arguments as $argumentName => $value) {
            if (! is_string($argumentName) || ! in_array($argumentName, $parameters, true)) {
                $wrong[(string) $argumentName] = "{$method} takes no argument of this name.";
            } elseif (! $this->isJsonValue($value)) {
                $wrong[$argumentName] = 'An argument is a JSON value.';
            }
        }
        if ($wrong !== []) {
            return new Refusal(RefusalCode::InvalidArgument, 'The fixture was called wrongly.', "The arguments do not fit {$fixture}.{$method}.", $wrong);
        }

        $instance = ($this->make)($className);
        try {
            $made = $callable->invokeArgs($instance, $arguments);
        } catch (\TypeError $failure) {
            if (! $this->raisedByTheCall($failure, $callable)) {
                throw $failure;
            }

            return new Refusal(RefusalCode::InvalidArgument, 'The fixture was called wrongly.', "An argument is missing or has the wrong type for {$fixture}.{$method}.");
        }

        return new FixtureResult($this->plain($made));
    }

    /**
     * Whether a type error was raised in passing the arguments to the method, and not further in: told
     * by the error itself, since one raised in the method's own body (a return value of the wrong type,
     * an operator on the wrong types) has the same place in the trace as a wrong argument. PHP words a
     * wrong argument `Class::method(): Argument #1 ...` and a missing one `Too few arguments to function
     * Class::method(), ...`, with the class that declares the method.
     *
     * @param  \TypeError  $failure  The error.
     * @param  \ReflectionMethod  $callable  The method called.
     */
    private function raisedByTheCall(\TypeError $failure, \ReflectionMethod $callable): bool
    {
        $called = $callable->getDeclaringClass()->getName().'::'.$callable->getName().'()';
        $frame = $failure->getTrace()[0] ?? [];
        $atTheCall = ($frame['function'] ?? null) === $callable->getName() && ($frame['class'] ?? null) === $callable->getDeclaringClass()->getName();
        $message = $failure->getMessage();

        return $atTheCall && ($failure instanceof \ArgumentCountError
            ? str_starts_with($message, 'Too few arguments to function '.$called.',')
            : str_starts_with($message, $called.': Argument #'));
    }

    /**
     * Whether a decoded value is one JSON can carry.
     *
     * @param  null|bool|int|float|string|array<array-key, mixed>|object  $value  A value as decoded, an
     *                                                                            object never one JSON gives.
     */
    private function isJsonValue(mixed $value): bool
    {
        if (is_array($value)) {
            foreach ($value as $item) {
                if (! $this->isJsonValue($item)) {
                    return false;
                }
            }

            return true;
        }

        return $value === null || is_scalar($value);
    }

    /**
     * What a fixture made, as plain values.
     *
     * @param  null|bool|int|float|string|array<array-key, mixed>|object  $made  What the method returned: a
     *                                                                           record, an enum, a moment, a
     *                                                                           scalar, or a list or map of those.
     * @return null|bool|int|float|string|array<array-key, mixed>
     *
     * @throws \UnexpectedValueException When it has no plain form, or is a record with no public id.
     */
    private function plain(mixed $made): null|bool|int|float|string|array
    {
        return match (true) {
            $made === null, is_scalar($made) => $made,
            is_array($made) => array_map($this->plain(...), $made),
            $made instanceof \BackedEnum => $made->value,
            $made instanceof \DateTimeInterface => $made->format(DATE_ATOM),
            $made instanceof Model => $this->record($made),
            default => throw new \UnexpectedValueException('A fixture made a '.get_debug_type($made).', which the stage cannot answer with.'),
        };
    }

    /**
     * A record as its type and its public id.
     *
     * @param  Model  $record  The record.
     * @return array{type: string, publicId: string}
     *
     * @throws \UnexpectedValueException When the record has no public id: its row key never leaves.
     */
    private function record(Model $record): array
    {
        $publicId = $record->getRouteKey();
        if ($record->getRouteKeyName() !== 'public_id' || ! is_string($publicId)) {
            throw new \UnexpectedValueException('A fixture made a '.$record::class.', which has no public id to answer with.');
        }

        return ['type' => (new \ReflectionClass($record))->getShortName(), 'publicId' => $publicId];
    }
}

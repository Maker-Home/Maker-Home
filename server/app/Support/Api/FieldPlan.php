<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Services\Contract\DeclaredTypes;
use App\Support\Contract\Derived;
use App\Support\Contract\FieldPresence;
use App\Support\Contract\IncludeDependent;
use App\Support\Contract\MayBeLeftOut;
use App\Support\Contract\ReadAlone;
use App\Support\Contract\References;
use App\Support\Contract\ShownWith;

/**
 * What the answer writer reads of one field of one resource class, read once from the field's marks and
 * its doc type ({@see ResourceFieldCatalogue}): the marks the contract is written from, kept as plain
 * values so a compiled catalogue can hold them.
 */
final readonly class FieldPlan
{
    /**
     * @param  string  $name  The field's name.
     * @param  bool  $readAlone  Whether a row of a list leaves it out ({@see ReadAlone}).
     * @param  bool  $includeDependent  Whether only a read that sent `include` carries it ({@see IncludeDependent}).
     * @param  bool  $mayBeLeftOut  Whether it is left out where it is null ({@see MayBeLeftOut}).
     * @param  bool  $derived  Whether the record's tag leaves it out: a field worked out at each read ({@see Derived}), or a secret shown once (`#[\SensitiveParameter]`).
     * @param  bool  $visibleOutsideClass  Whether a record read with its page may give it beyond its class ({@see VisibleOutsideClass}).
     * @param  ?VisibilityClass  $visibility  The visibility class of a person's private field ({@see Visibility}); null for none.
     * @param  ?list<Permission>  $shownWith  The permissions that show it, any one enough ({@see ShownWith}); null where it carries no such mark.
     * @param  bool  $countsAsUse  Whether deciding it for every record stamps a role as used ({@see ShownWith::$countsAsUse}).
     * @param  ?string  $references  The type of record it mentions ({@see References}); null for none.
     * @param  bool  $declaresMap  Whether its doc type declares a map, `array<K, T>`, written as an object even when empty.
     * @param  bool  $allowsNull  Whether its doc type, or its PHP type where it has no doc type, allows null.
     * @param  bool  $withholdsOfPerson  Whether, in a person's record, it is always there and so withholds the record where it cannot be written ({@see FieldPresence::withholdsItsRecord()}).
     * @param  bool  $withholdsOfOther  The same, in a record that is not a person's.
     */
    public function __construct(
        public string $name,
        public bool $readAlone,
        public bool $includeDependent,
        public bool $mayBeLeftOut,
        public bool $derived,
        public bool $visibleOutsideClass,
        public ?VisibilityClass $visibility,
        public ?array $shownWith,
        public bool $countsAsUse,
        public ?string $references,
        public bool $declaresMap,
        public bool $allowsNull,
        public bool $withholdsOfPerson,
        public bool $withholdsOfOther,
    ) {}

    /**
     * Whether a field that cannot be written makes the record holding it not given.
     *
     * @param  bool  $ofPerson  Whether the record that holds it is a person's.
     */
    public function withholds(bool $ofPerson): bool
    {
        return $ofPerson ? $this->withholdsOfPerson : $this->withholdsOfOther;
    }

    /**
     * The plan as scalars and enum values, as a compiled catalogue holds it.
     *
     * @return array{name: string, readAlone: bool, includeDependent: bool, mayBeLeftOut: bool, derived: bool, visibleOutsideClass: bool, visibility: ?string, shownWith: ?list<string>, countsAsUse: bool, references: ?string, declaresMap: bool, allowsNull: bool, withholdsOfPerson: bool, withholdsOfOther: bool}
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'readAlone' => $this->readAlone,
            'includeDependent' => $this->includeDependent,
            'mayBeLeftOut' => $this->mayBeLeftOut,
            'derived' => $this->derived,
            'visibleOutsideClass' => $this->visibleOutsideClass,
            'visibility' => $this->visibility?->value,
            'shownWith' => $this->shownWith === null ? null : array_map(static fn (Permission $permission): string => $permission->value, $this->shownWith),
            'countsAsUse' => $this->countsAsUse,
            'references' => $this->references,
            'declaresMap' => $this->declaresMap,
            'allowsNull' => $this->allowsNull,
            'withholdsOfPerson' => $this->withholdsOfPerson,
            'withholdsOfOther' => $this->withholdsOfOther,
        ];
    }

    /**
     * A plan from what {@see toArray()} gave.
     *
     * @param  array<mixed>  $values  The plan's values.
     *
     * @throws \UnexpectedValueException When a value is missing or not of its type.
     */
    public static function fromArray(array $values): self
    {
        $shownWith = $values['shownWith'] ?? null;
        if ($shownWith !== null && ! is_array($shownWith)) {
            throw new \UnexpectedValueException('A compiled field plan\'s shownWith is a list or null.');
        }

        return new self(
            self::text($values, 'name'),
            self::flag($values, 'readAlone'),
            self::flag($values, 'includeDependent'),
            self::flag($values, 'mayBeLeftOut'),
            self::flag($values, 'derived'),
            self::flag($values, 'visibleOutsideClass'),
            ($values['visibility'] ?? null) === null ? null : VisibilityClass::from(self::text($values, 'visibility')),
            $shownWith === null ? null : array_values(array_map(static fn (mixed $permission): Permission => Permission::from(is_string($permission) ? $permission : ''), $shownWith)),
            self::flag($values, 'countsAsUse'),
            ($values['references'] ?? null) === null ? null : self::text($values, 'references'),
            self::flag($values, 'declaresMap'),
            self::flag($values, 'allowsNull'),
            self::flag($values, 'withholdsOfPerson'),
            self::flag($values, 'withholdsOfOther'),
        );
    }

    /**
     * The plan of one public, non-static field of a resource class, read from its marks and its doc type.
     *
     * @param  \ReflectionProperty  $property  The field.
     * @param  DeclaredTypes  $types  Reads the field's doc type.
     */
    public static function of(\ReflectionProperty $property, DeclaredTypes $types): self
    {
        $visibility = $property->getAttributes(Visibility::class);
        $shownWith = $property->getAttributes(ShownWith::class);
        $shown = $shownWith === [] ? null : $shownWith[0]->newInstance();
        $references = $property->getAttributes(References::class);

        return new self(
            $property->getName(),
            $property->getAttributes(ReadAlone::class) !== [],
            $property->getAttributes(IncludeDependent::class) !== [],
            $property->getAttributes(MayBeLeftOut::class) !== [],
            $property->getAttributes(Derived::class) !== [] || self::isSecret($property),
            $property->getAttributes(VisibleOutsideClass::class) !== [],
            $visibility === [] ? null : $visibility[0]->newInstance()->class,
            $shown?->permissions,
            $shown === null || $shown->countsAsUse,
            $references === [] ? null : $references[0]->newInstance()->type,
            self::declaresMap($property, $types),
            $types->allowsNull($property),
            FieldPresence::withholdsItsRecord($property, true),
            FieldPresence::withholdsItsRecord($property, false),
        );
    }

    /**
     * Whether a field is a secret shown once, a promoted parameter marked `#[\SensitiveParameter]`: no part of the
     * record's version, so the read that never gives it draws the same tag as the write that shows it.
     *
     * @param  \ReflectionProperty  $property  The field.
     */
    private static function isSecret(\ReflectionProperty $property): bool
    {
        $constructor = $property->getDeclaringClass()->getConstructor();
        if (! $property->isPromoted() || $constructor === null) {
            return false;
        }
        foreach ($constructor->getParameters() as $parameter) {
            if ($parameter->getName() === $property->getName()) {
                return $parameter->getAttributes(\SensitiveParameter::class) !== [];
            }
        }

        return false;
    }

    /**
     * Whether a property's doc type declares it a map, `array<string, T>`, which is an object even when
     * it is empty; a nested array that is not a list is written as an object whatever it declares.
     *
     * @param  \ReflectionProperty  $property  The property.
     * @param  DeclaredTypes  $types  Reads its doc type.
     */
    private static function declaresMap(\ReflectionProperty $property, DeclaredTypes $types): bool
    {
        $doc = $types->property($property);
        $constructor = $property->getDeclaringClass()->getConstructor();
        if ($doc === null && $constructor !== null && $property->isPromoted()) {
            $doc = $types->parameter($constructor, $property->getName());
        }
        if ($doc === null) {
            return false;
        }
        try {
            $union = $types->parse($doc['type'], $property->getDeclaringClass());
        } catch (\InvalidArgumentException) {
            return false;
        }
        foreach ($union as $type) {
            if ($type->name === 'array' && count($type->arguments) === 2) {
                return true;
            }
        }

        return false;
    }

    /**
     * A text value of a compiled plan.
     *
     * @param  array<mixed>  $values  The plan's values.
     * @param  string  $key  The value's name.
     *
     * @throws \UnexpectedValueException When it is not text.
     */
    private static function text(array $values, string $key): string
    {
        $value = $values[$key] ?? null;

        return is_string($value) ? $value : throw new \UnexpectedValueException("A compiled field plan's {$key} is text.");
    }

    /**
     * A yes or no of a compiled plan.
     *
     * @param  array<mixed>  $values  The plan's values.
     * @param  string  $key  The value's name.
     *
     * @throws \UnexpectedValueException When it is not a boolean.
     */
    private static function flag(array $values, string $key): bool
    {
        $value = $values[$key] ?? null;

        return is_bool($value) ? $value : throw new \UnexpectedValueException("A compiled field plan's {$key} is true or false.");
    }
}

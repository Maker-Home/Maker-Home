<?php

declare(strict_types=1);

namespace Tests\Support\Stage;

use App\Enums\EnvironmentName;
use App\Support\Stage\FixtureCaller;

/**
 * A fixture for the fixture caller's tests ({@see FixtureCaller}), named `sample` there.
 */
final class SampleFixture extends SampleFixtureBase
{
    /** @var array<string, mixed> What the broken method passes on, as decoded input would be. */
    private array $inputs = ['count' => 'two'];

    /**
     * A record with a public id, a moment and an enum, the record's id made from the name given and the
     * moment that many seconds into the Unix epoch.
     *
     * @param  string  $name  Goes into the record's id.
     * @param  int  $count  How many copies of the name.
     * @return array{record: SampleRecord, at: \DateTimeImmutable, environment: EnvironmentName, count: int}
     */
    public function made(string $name, int $count = 1): array
    {
        $record = new SampleRecord;
        $record->setAttribute('public_id', str_pad(str_repeat($name, $count), 22, 'x'));

        return [
            'record' => $record,
            'at' => new \DateTimeImmutable('@'.$count),
            'environment' => EnvironmentName::Testing,
            'count' => $count,
        ];
    }

    /**
     * A model with no public id.
     */
    public function keyless(): KeylessRecord
    {
        return new KeylessRecord;
    }

    /**
     * Something that has no plain form.
     */
    public function opaque(): \stdClass
    {
        return new \stdClass;
    }

    /**
     * A fixture whose own code fails with a type error, past its arguments.
     */
    public function brokenInside(): int
    {
        $take = static fn (int $count): int => $count;

        return $take($this->inputs['count']);
    }

    /**
     * A fixture whose own body returns a value of the wrong type for its return.
     */
    public function wrongReturn(): int
    {
        return $this->inputs['count'];
    }

    /**
     * A fixture whose own body uses an operator on the wrong types.
     */
    public function wrongOperand(): int
    {
        return 1 + $this->inputs['count'];
    }

    /**
     * Not callable from the stage: static.
     */
    public static function shared(): string
    {
        return 'shared';
    }
}

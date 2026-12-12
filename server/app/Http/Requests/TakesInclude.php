<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Contracts\Includes\RecordIncludeName;
use Illuminate\Validation\Validator;

/**
 * The query field `include` of a read of one record (docs/design.md API-25, R577): the names of the
 * includes asked for, each once, with a comma between, as `messages,agreements`. A name the read does
 * not declare, an empty one and a trailing comma fail the rule, and a name sent twice fails the check
 * of {@see self::includeChecks()}: each is refused as invalidArgument. A request that uses it names the enum of
 * its record's includes.
 */
trait TakesInclude
{
    /** The longest `include` taken. */
    private const int INCLUDE_MAX_LENGTH = 512;

    /**
     * The enum of the record's includes.
     *
     * @return class-string<RecordIncludeName>
     */
    abstract protected static function includeNames(): string;

    /**
     * The rule of `include`, from the enum's cases.
     *
     * @return array{include: list<string>}
     */
    protected function includeRules(): array
    {
        $enum = static::includeNames();
        $name = '(?:'.implode('|', array_map(static fn (RecordIncludeName $case): string => preg_quote((string) $case->value, '/'), $enum::cases())).')';

        return ['include' => ['sometimes', 'string', 'max:'.self::INCLUDE_MAX_LENGTH, 'regex:/^'.$name.'(?:,'.$name.')*$/']];
    }

    /**
     * The check of `include` its rule cannot state: no name is sent twice.
     *
     * @return array{include: \Closure(Validator): void}
     */
    protected function includeChecks(): array
    {
        return [
            'include' => static function (Validator $validator): void {
                $sent = $validator->getData()['include'] ?? null;
                if (! is_string($sent)) {
                    return;
                }
                $names = explode(',', $sent);
                if (count($names) !== count(array_unique($names))) {
                    $validator->errors()->add('include', 'Name each include once.');
                }
            },
        ];
    }

    /**
     * Whether the call sent `include`.
     */
    public function sentInclude(): bool
    {
        return is_string($this->validated('include'));
    }

    /**
     * The includes asked for, each once, in the order of the enum; none where `include` was not sent.
     *
     * @return list<RecordIncludeName>
     */
    public function includes(): array
    {
        $sent = $this->validated('include');
        if (! is_string($sent)) {
            return [];
        }
        $named = explode(',', $sent);
        $enum = static::includeNames();

        $includes = [];
        foreach ($enum::cases() as $case) {
            if (in_array((string) $case->value, $named, true)) {
                $includes[] = $case;
            }
        }

        return $includes;
    }
}

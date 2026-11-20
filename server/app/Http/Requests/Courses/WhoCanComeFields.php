<?php

declare(strict_types=1);

namespace App\Http\Requests\Courses;

use App\Enums\EventGround\AgeLine;
use App\Enums\Events\EventAudience;
use App\Http\Requests\ApiRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Who can come, as it is sent (docs/design.md R570, AGE-4): one object, `whoCanCome`, in one shape on every
 * operation that states it, a course's and a general event's. It holds who it is for and the line for each
 * age band, and is sent whole: what it holds from then is what was sent, and a band left out takes part
 * alone. Its words, said once here, are the words of every operation that takes it.
 */
final class WhoCanComeFields
{
    /** The field. */
    public const string FIELD = 'whoCanCome';

    /** The name of its schema in the contract. */
    public const string SCHEMA = 'whoCanComeInput';

    /** What the group is. */
    public const string WORDS = 'Who can come, sent whole: who it is for, and the line for each age band. What it holds from then is what is sent.';

    /** What who it is for is. */
    public const string AUDIENCE_WORDS = 'Who it is for: everyone, or members in good standing or in grace.';

    /** What the lines are. */
    public const string LINES_WORDS = 'The line for each age band, at most one for a band: a band left out takes part alone, except on a new course, where it starts from its default line, the setting ageBandDefaultLines. A line for an age that starts no band as the bands are set now is refused with ageBandUnknown.';

    /**
     * The words of a new course's who can come. Its lines are the schema every operation shares, so a new
     * course says here that a band left out starts from its default, in place of alone.
     */
    public const string NEW_WORDS = 'Who can come, sent whole: who it is for, and the line for each age band, at most one for a band. A band left out of ageLines starts from its default line, the setting ageBandDefaultLines, and not alone; left out entirely, every band starts from its default. A line for an age that starts no band as the bands are set now is refused with ageBandUnknown.';

    /** What a line's age is. */
    public const string FROM_AGE_WORDS = 'The age the band starts at, in whole years: the band\'s name.';

    /** What a line says. */
    public const string LINE_WORDS = 'What a person of the band may do.';

    /** The most lines sent at once. */
    public const int MOST_LINES = 20;

    /** The highest age a band can start at. */
    public const int MOST_FROM_AGE = 150;

    /**
     * The rules of the group.
     *
     * @param  bool  $required  Whether it must be sent.
     * @return array<string, list<mixed>>
     */
    public static function rules(bool $required): array
    {
        return [
            self::FIELD => [$required ? 'required' : 'sometimes', 'array', 'min:1'],
            self::FIELD.'.audience' => ['required_with:'.self::FIELD, Rule::enum(EventAudience::class)],
            self::FIELD.'.ageLines' => ['present_with:'.self::FIELD, 'list', 'max:'.self::MOST_LINES],
            self::FIELD.'.ageLines.*' => ['array'],
            self::FIELD.'.ageLines.*.fromAge' => ['required', 'integer:strict', 'min:0', 'max:'.self::MOST_FROM_AGE],
            self::FIELD.'.ageLines.*.line' => ['required', Rule::enum(AgeLine::class)],
        ];
    }

    /**
     * The check the rules cannot state: no band is given two lines.
     *
     * @param  ApiRequest  $request  The request, its input as sent.
     * @return \Closure(Validator): void
     */
    public static function after(ApiRequest $request): \Closure
    {
        $lines = $request->input(self::FIELD.'.ageLines');

        return static function (Validator $validator) use ($lines): void {
            if (! is_array($lines)) {
                return;
            }
            $ages = [];
            foreach ($lines as $line) {
                $ages[] = is_array($line) && is_int($line['fromAge'] ?? null) ? $line['fromAge'] : -1;
            }
            if (count($ages) !== count(array_unique($ages))) {
                $validator->errors()->add(self::FIELD.'.ageLines', 'Each band is given one line.');
            }
        };
    }

    /**
     * Who it is for, as validated; null where the group was not sent.
     *
     * @param  ApiRequest  $request  The request, validated.
     */
    public static function audience(ApiRequest $request): ?EventAudience
    {
        $audience = $request->validated(self::FIELD.'.audience');

        return is_string($audience) ? EventAudience::from($audience) : null;
    }

    /**
     * The lines as validated, in the order sent; null where the group was not sent.
     *
     * @param  ApiRequest  $request  The request, validated.
     * @return ?list<array{fromAge: int, line: AgeLine}>
     */
    public static function ageLines(ApiRequest $request): ?array
    {
        $group = $request->validated(self::FIELD);
        if (! is_array($group)) {
            return null;
        }
        $lines = [];
        foreach ((array) ($group['ageLines'] ?? []) as $line) {
            $line = (array) $line;
            $lines[] = ['fromAge' => (int) $line['fromAge'], 'line' => AgeLine::from((string) $line['line'])];
        }

        return $lines;
    }
}

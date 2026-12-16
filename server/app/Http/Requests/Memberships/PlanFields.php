<?php

declare(strict_types=1);

namespace App\Http\Requests\Memberships;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Places\PlaceFields;
use App\Services\Memberships\PlanAccessLimits;
use App\Services\Memberships\PlanService;
use App\Support\Api\InputIdNames;

/**
 * What the input of the memberships operations shares: what a public id, a currency code and a day are,
 * how many people a plan covers at most, what a plan's description is, and the areas a plan grants and
 * the program its first term starts after (docs/design.md MEM-3, MEM-24), which making a plan and changing
 * one take alike.
 */
final class PlanFields
{
    /** The words of the areas a plan grants. */
    public const string AREAS_WORDS = 'The areas a membership on the plan lets its people into, at most twenty-five, each once, sent whole; empty for every area. An area granted covers every area inside it and every tool in them, and lets the person through the areas above it on the way in. An id that is no area, or a retired area the plan does not grant already, is refused with unknownReference naming it.';

    /** The words of one area the plan grants. */
    public const string AREA_ID_WORDS = 'An area\'s id.';

    /** The field of the program a plan's first term starts after. */
    public const string FIRST_TERM_PROGRAM_FIELD = PlanService::FIRST_TERM_PROGRAM_FIELD;

    /** The words of the program a plan's first term starts after. */
    public const string FIRST_TERM_PROGRAM_WORDS = 'The program a new member\'s first term starts after (MEM-24): their first term, and the day they are paid through, count from the day they complete it, that is hold every certification it grants. Until then they are a member in good standing and nothing more is charged; the term starts anyway once the days the setting firstTermStartsWithinDays gives have run from their first day of cover. Null for none. An id that is no program, or a retired program the plan does not name already, is refused with unknownReference, and a program that grants no certification with programGrantsNothing.';

    /** A public id. */
    public const string ID_PATTERN = 'regex:'.InputIdNames::ID_PATTERN;

    /** An ISO 4217 currency code. */
    public const string CURRENCY_PATTERN = 'regex:/^[A-Z]{3}$/';

    /** A day, in ISO 8601. */
    public const string DAY_FORMAT = 'date_format:Y-m-d';

    /** The most people one plan covers. */
    public const int MOST_PEOPLE_COVERED = 50;

    /** The longest description of a plan. */
    public const int DESCRIPTION_MAX = 2000;

    /** A plan's description: plain text whose only control characters are a tab and a line's end. */
    public const string DESCRIPTION_PATTERN = 'regex:/^[^\x00-\x08\x0B\x0C\x0E-\x1F\x7F]*$/';

    /**
     * The rules of the areas a plan grants.
     *
     * @param  bool  $optional  Whether they may be left out; otherwise they must be sent.
     * @return array<string, list<mixed>>
     */
    public static function areaRules(bool $optional): array
    {
        return [
            PlanAccessLimits::AREAS_FIELD => [$optional ? 'sometimes' : 'present', 'list', 'max:'.PlanAccessLimits::MOST_AREAS],
            PlanAccessLimits::AREAS_FIELD.'.*' => ['required', 'string', PlaceFields::ID_PATTERN],
        ];
    }

    /**
     * The rules of the program a plan's first term starts after.
     *
     * @return array<string, list<mixed>>
     */
    public static function firstTermProgramRules(): array
    {
        return [self::FIRST_TERM_PROGRAM_FIELD => ['sometimes', 'nullable', 'string', self::ID_PATTERN]];
    }

    /**
     * Whether the program a plan's first term starts after was sent, to a program or to none.
     *
     * @param  ApiRequest  $request  The request, validated by {@see firstTermProgramRules()}.
     */
    public static function sendsFirstTermProgram(ApiRequest $request): bool
    {
        return array_key_exists(self::FIRST_TERM_PROGRAM_FIELD, $request->validated());
    }

    /**
     * The id of the program a plan's first term starts after, as sent; null for none, or where it was not sent.
     *
     * @param  ApiRequest  $request  The request, validated by {@see firstTermProgramRules()}.
     */
    public static function firstTermProgramId(ApiRequest $request): ?string
    {
        $id = $request->validated(self::FIRST_TERM_PROGRAM_FIELD);

        return is_string($id) ? $id : null;
    }

    /**
     * The areas' ids as sent, in their order; null where they were not sent.
     *
     * @param  ApiRequest  $request  The request, validated by {@see areaRules()}.
     * @return ?list<string>
     */
    public static function areaIds(ApiRequest $request): ?array
    {
        if (! array_key_exists(PlanAccessLimits::AREAS_FIELD, $request->validated())) {
            return null;
        }

        return array_values(array_map(static fn (mixed $id): string => (string) $id, (array) $request->validated(PlanAccessLimits::AREAS_FIELD)));
    }
}

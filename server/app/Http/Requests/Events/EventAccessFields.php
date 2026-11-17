<?php

declare(strict_types=1);

namespace App\Http\Requests\Events;

use App\Http\Requests\ApiRequest;
use App\Support\EventGround\EventAccess;
use App\Support\EventGround\EventAccessInput;
use Illuminate\Validation\Validator;

/**
 * What a registration lets its holder into, as it is sent (docs/design.md EVT-34, D122, D285): one object
 * in one shape on every operation that states it, an event's own and a course's usual arrangement. It is
 * sent whole, so what it holds from then is what was sent. Its words, said once here, are the words of
 * every operation that takes it.
 */
final class EventAccessFields
{
    /** The field a course's input holds it in. */
    public const string FIELD = 'access';

    /** The name of its schema in the contract. */
    public const string SCHEMA = 'eventAccessInput';

    /** What the object is. */
    public const string WORDS = 'What a registration lets its holder into, sent whole: the areas and tools it opens, the window around each meeting, and whether an outside door waits for an instructor. What it holds from then is what is sent.';

    /** What the areas are. */
    public const string AREAS_WORDS = 'The areas whose readers a registration opens, each once, up to 25; none opens no door. An area not on record, retired, or one the caller may not see is refused with unknownReference.';

    /** What an area's id is. */
    public const string AREA_ID_WORDS = 'An area\'s id.';

    /** What the tools are. */
    public const string TOOLS_WORDS = 'The tools a registration opens, each once, up to 25; none opens no tool. A tool sent twice is refused. A tool not on record, retired, or one the caller may not see is refused with unknownReference.';

    /** What a tool's id is. */
    public const string TOOL_ID_WORDS = 'A tool\'s id.';

    /** What a tool's instructor first is. */
    public const string INSTRUCTOR_FIRST_WORDS = 'Whether the tool opens only once an instructor has badged on to it or has checked the person in. False opens it on the registration alone.';

    /** What the time before is. */
    public const string STARTS_BEFORE_WORDS = 'How long before each meeting starts the window opens, in seconds.';

    /** What the time after is. */
    public const string ENDS_AFTER_WORDS = 'How long after each meeting ends the window closes, in seconds.';

    /** What an outside door's instructor first is. */
    public const string OUTSIDE_DOORS_WORDS = 'Whether an outside door, the way into an area inside no other, opens only once an instructor of the class has badged in at the building.';

    /** What a public id is. */
    private const string ID_PATTERN = 'regex:/^[A-Za-z0-9]{22,64}$/';

    /**
     * The rules: of the body itself, or of the object `access` of a larger body.
     *
     * @param  bool  $nested  Whether it is the object `access` of a larger body, which may be left out.
     * @return array<string, list<mixed>>
     */
    public static function rules(bool $nested): array
    {
        $prefix = $nested ? self::FIELD.'.' : '';
        $whole = $nested ? 'required_with:'.self::FIELD : 'required';
        $present = $nested ? 'present_with:'.self::FIELD : 'present';
        $window = [$whole, 'integer:strict', 'min:0', 'max:'.EventAccess::MOST_WINDOW_SECONDS];

        return [
            ...($nested ? [self::FIELD => ['sometimes', 'array', 'min:1']] : []),
            $prefix.'areaIds' => [$present, 'list', 'max:'.EventAccess::MOST_PLACES],
            $prefix.'areaIds.*' => ['string', self::ID_PATTERN, 'distinct'],
            $prefix.'tools' => [$present, 'list', 'max:'.EventAccess::MOST_PLACES],
            $prefix.'tools.*' => ['array'],
            $prefix.'tools.*.toolId' => ['required', 'string', self::ID_PATTERN],
            $prefix.'tools.*.instructorFirst' => ['required', 'boolean:strict'],
            $prefix.'startsBeforeSeconds' => $window,
            $prefix.'endsAfterSeconds' => $window,
            $prefix.'instructorFirstAtOutsideDoors' => [$whole, 'boolean:strict'],
        ];
    }

    /**
     * The check the rules cannot state: no tool is sent twice.
     *
     * @param  ApiRequest  $request  The request, its input as sent.
     * @param  bool  $nested  Whether it is the object `access` of a larger body.
     * @return \Closure(Validator): void
     */
    public static function after(ApiRequest $request, bool $nested): \Closure
    {
        $field = ($nested ? self::FIELD.'.' : '').'tools';
        $tools = $request->input($field);

        return static function (Validator $validator) use ($tools, $field): void {
            if (! is_array($tools)) {
                return;
            }
            $ids = [];
            foreach ($tools as $tool) {
                $ids[] = is_array($tool) && is_string($tool['toolId'] ?? null) ? $tool['toolId'] : '';
            }
            if (count($ids) !== count(array_unique($ids))) {
                $validator->errors()->add($field, 'Each tool is named once.');
            }
        };
    }

    /**
     * The object as validated; null where a larger body left it out.
     *
     * @param  ApiRequest  $request  The request, validated.
     * @param  bool  $nested  Whether it is the object `access` of a larger body.
     */
    public static function input(ApiRequest $request, bool $nested): ?EventAccessInput
    {
        $object = $nested ? $request->validated(self::FIELD) : $request->validated();
        if (! is_array($object)) {
            return null;
        }
        $tools = [];
        foreach ((array) ($object['tools'] ?? []) as $tool) {
            $tool = (array) $tool;
            $tools[] = ['toolId' => (string) $tool['toolId'], 'instructorFirst' => (bool) $tool['instructorFirst']];
        }

        return new EventAccessInput(
            array_values(array_map('strval', (array) ($object['areaIds'] ?? []))),
            $tools,
            (int) $object['startsBeforeSeconds'],
            (int) $object['endsAfterSeconds'],
            (bool) $object['instructorFirstAtOutsideDoors'],
        );
    }
}

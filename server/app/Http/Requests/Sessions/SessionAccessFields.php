<?php

declare(strict_types=1);

namespace App\Http\Requests\Sessions;

use App\Http\Requests\ApiRequest;
use App\Support\Api\InputIdNames;
use App\Support\Sessions\SessionAccess;
use App\Support\Sessions\SessionAccessInput;
use Illuminate\Validation\Validator;

/**
 * What a registration lets its holder into, as it is sent (docs/design.md EVT-34, D122, D285): one object
 * in one shape on every operation that states it, a session's own and a program's usual arrangement. It is
 * sent whole, so what it holds from then is what was sent. Its words, said once here, are the words of
 * every operation that takes it.
 */
final class SessionAccessFields
{
    /** The field a program's input holds it in. */
    public const string FIELD = 'access';

    /** The name of its schema in the contract. */
    public const string SCHEMA = 'sessionAccessInput';

    /** What the object is. */
    public const string WORDS = 'What a registration lets its holder into, sent whole: the areas and tools it opens, the window around the session, whether an outside door waits for an instructor, and the doors that stay unlocked by themselves. What it holds from then is what is sent.';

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
    public const string STARTS_BEFORE_WORDS = 'How long before the session starts the window opens, in seconds.';

    /** What the time after is. */
    public const string ENDS_AFTER_WORDS = 'How long after the session ends the window closes, in seconds.';

    /** What an outside door's instructor first is. */
    public const string OUTSIDE_DOORS_WORDS = 'Whether an outside door, the way into an area inside no other, opens only once an instructor of the session has badged in at the building.';

    /** What the doors kept unlocked are. */
    public const string UNLOCK_AREAS_WORDS = 'The doors that stay unlocked by themselves, each with how long, each one of areaIds and named once, up to 25; left out, none. It is sent whole: an area left out of it is locked from then. An area not among areaIds, or named twice, is refused with invalidArgument.';

    /** What a door kept unlocked's area id is. */
    public const string UNLOCK_AREA_ID_WORDS = 'An area\'s id, one of areaIds.';

    /** What a door kept unlocked's time is. */
    public const string UNLOCK_SECONDS_WORDS = 'How long the door stays unlocked by itself, in seconds, from the opening of the window before the session. At most the setting doorUnlockMaxSeconds; more is refused.';

    /** What a tool's unlock is. */
    public const string TOOL_UNLOCK_SECONDS_WORDS = 'How long the tool stays switched on for anyone, with nobody signed in, in seconds, from the opening of the window before the session; null or left out, it stays locked. At most the setting doorUnlockMaxSeconds; more is refused.';

    /** The fewest seconds a door is kept unlocked: a minute. */
    public const int FEWEST_UNLOCK_SECONDS = 60;

    /** What a public id is. */
    private const string ID_PATTERN = 'regex:'.InputIdNames::ID_PATTERN;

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
        $window = [$whole, 'integer:strict', 'min:0', 'max:'.SessionAccess::MOST_WINDOW_SECONDS];

        return [
            ...($nested ? [self::FIELD => ['sometimes', 'array', 'min:1']] : []),
            $prefix.'areaIds' => [$present, 'list', 'max:'.SessionAccess::MOST_DESTINATIONS],
            $prefix.'areaIds.*' => ['string', self::ID_PATTERN, 'distinct'],
            $prefix.'tools' => [$present, 'list', 'max:'.SessionAccess::MOST_DESTINATIONS],
            $prefix.'tools.*' => ['array'],
            $prefix.'tools.*.toolId' => ['required', 'string', self::ID_PATTERN],
            $prefix.'tools.*.instructorFirst' => ['required', 'boolean:strict'],
            $prefix.'tools.*.unlockSeconds' => ['sometimes', 'nullable', 'integer:strict', 'min:'.self::FEWEST_UNLOCK_SECONDS],
            $prefix.'startsBeforeSeconds' => $window,
            $prefix.'endsAfterSeconds' => $window,
            $prefix.'instructorFirstAtOutsideDoors' => [$whole, 'boolean:strict'],
            $prefix.'unlockAreas' => ['sometimes', 'list', 'max:'.SessionAccess::MOST_DESTINATIONS],
            $prefix.'unlockAreas.*' => ['array'],
            $prefix.'unlockAreas.*.areaId' => ['required', 'string', self::ID_PATTERN],
            $prefix.'unlockAreas.*.unlockSeconds' => ['required', 'integer:strict', 'min:'.self::FEWEST_UNLOCK_SECONDS],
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
     * The check the rules cannot state of the doors kept unlocked: each is one of the areas it opens, and
     * is named once.
     *
     * @param  ApiRequest  $request  The request, its input as sent.
     * @param  bool  $nested  Whether it is the object `access` of a larger body.
     * @return \Closure(Validator): void
     */
    public static function unlockAfter(ApiRequest $request, bool $nested): \Closure
    {
        $prefix = $nested ? self::FIELD.'.' : '';
        $unlocks = $request->input($prefix.'unlockAreas');
        $areaIds = $request->input($prefix.'areaIds');

        return static function (Validator $validator) use ($unlocks, $areaIds, $prefix): void {
            if (! is_array($unlocks)) {
                return;
            }
            $opened = is_array($areaIds) ? $areaIds : [];
            $named = [];
            foreach (array_values($unlocks) as $index => $unlock) {
                $areaId = is_array($unlock) && is_string($unlock['areaId'] ?? null) ? $unlock['areaId'] : null;
                if ($areaId === null) {
                    continue;
                }
                $field = "{$prefix}unlockAreas.{$index}.areaId";
                if (! in_array($areaId, $opened, true)) {
                    $validator->errors()->add($field, 'A door kept unlocked is one of the doors it opens.');
                } elseif (in_array($areaId, $named, true)) {
                    $validator->errors()->add($field, 'Each door is named once.');
                }
                $named[] = $areaId;
            }
        };
    }

    /**
     * The object as validated; null where a larger body left it out.
     *
     * @param  ApiRequest  $request  The request, validated.
     * @param  bool  $nested  Whether it is the object `access` of a larger body.
     */
    public static function input(ApiRequest $request, bool $nested): ?SessionAccessInput
    {
        $object = $nested ? $request->validated(self::FIELD) : $request->validated();
        if (! is_array($object)) {
            return null;
        }
        $tools = [];
        foreach ((array) ($object['tools'] ?? []) as $tool) {
            $tool = (array) $tool;
            $tools[] = ['toolId' => (string) $tool['toolId'], 'instructorFirst' => (bool) $tool['instructorFirst'], 'unlockSeconds' => isset($tool['unlockSeconds']) ? (int) $tool['unlockSeconds'] : null];
        }

        $unlocks = [];
        foreach ((array) ($object['unlockAreas'] ?? []) as $unlock) {
            $unlock = (array) $unlock;
            $unlocks[] = ['areaId' => (string) $unlock['areaId'], 'unlockSeconds' => (int) $unlock['unlockSeconds']];
        }

        return new SessionAccessInput(
            array_values(array_map('strval', (array) ($object['areaIds'] ?? []))),
            $tools,
            (int) $object['startsBeforeSeconds'],
            (int) $object['endsAfterSeconds'],
            (bool) $object['instructorFirstAtOutsideDoors'],
            $unlocks,
        );
    }
}

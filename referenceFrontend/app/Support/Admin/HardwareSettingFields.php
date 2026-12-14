<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\Hardware;
use App\ApiClient\HardwareState;
use App\ApiClient\HardwareType;
use App\ApiClient\SetHardwareSettingsRequest;
use App\Http\Controllers\Admin\Hardware\ShowUnlock;
use App\Services\Admin\OrganizationTime;
use App\Support\Api\ShownRefusal;
use Illuminate\Http\Request;

/**
 * The Settings of a piece of hardware's page (docs/design.md HW-17): one field for each setting its type
 * states, as the catalogue lists them, each with its label, its description and its limits, and the values
 * as the form sends them. Nothing here names a type: a type that states no settings draws no Settings.
 *
 * A setting's field is `settings[<name>]`; a number's is a number field, a choice's a select, a text's a
 * text field, a moment's a date-and-time field in the organization's time zone, and a hardware setting's a
 * select of the hardware that holds a lock ({@see hardwareChoices()}). A field left empty is null. A
 * secret's is a password field, drawn empty with Set or Not set beside it: left empty it is not sent, so
 * the server keeps what is set, and typed it is sent. The form carries the values it was drawn with
 * ({@see DRAWN}) and the type it was drawn for ({@see DRAWN_TYPE}), so the save sends the whole only where
 * a value differs or a secret is typed.
 */
final readonly class HardwareSettingFields
{
    /** The field of the values. */
    public const string FIELD = 'settings';

    /** The hidden field of the values the form was drawn with, as {@see drawn()} writes them. */
    public const string DRAWN = 'drawnSettings';

    /** The hidden field of the type the form was drawn for. */
    public const string DRAWN_TYPE = 'drawnType';

    /**
     * The settings a piece's type states, in the order the form draws them; none for a type this client
     * does not know.
     *
     * @param  Hardware  $hardware  The piece.
     * @return list<array{name: string, type: string, nullable: bool, label: string, description: string, ranges: list<array{0: int, 1: int}>, choices: list<string>, choiceLabels: array<string, string>, usedWhen: ?array{setting: string, choices: list<string>}, maxLength: ?int}>
     */
    public static function of(Hardware $hardware): array
    {
        return $hardware->type instanceof HardwareType ? self::ofType($hardware->type) : [];
    }

    /**
     * The settings a type states, as {@see of()} gives them.
     *
     * @param  HardwareType  $type  The type.
     * @return list<array{name: string, type: string, nullable: bool, label: string, description: string, ranges: list<array{0: int, 1: int}>, choices: list<string>, choiceLabels: array<string, string>, usedWhen: ?array{setting: string, choices: list<string>}, maxLength: ?int}>
     */
    public static function ofType(HardwareType $type): array
    {
        $settings = [];
        foreach ($type->settings() as $row) {
            if (! is_array($row)) {
                continue;
            }
            $ranges = [];
            foreach (is_array($row['ranges'] ?? null) ? $row['ranges'] : [] as $range) {
                if (is_array($range) && is_int($range[0] ?? null) && is_int($range[1] ?? null)) {
                    $ranges[] = [$range[0], $range[1]];
                }
            }
            $choices = array_values(array_filter(is_array($row['choices'] ?? null) ? $row['choices'] : [], is_string(...)));
            $labels = array_values(array_filter(is_array($row['choiceLabels'] ?? null) ? $row['choiceLabels'] : [], is_string(...)));
            $usedWhen = null;
            $when = $row['usedWhen'] ?? null;
            if (is_array($when) && is_string($when['setting'] ?? null) && is_array($when['choices'] ?? null)) {
                $usedWhen = ['setting' => $when['setting'], 'choices' => array_values(array_filter($when['choices'], is_string(...)))];
            }
            $settings[] = [
                'name' => is_string($row['name'] ?? null) ? $row['name'] : '',
                'type' => is_string($row['type'] ?? null) ? $row['type'] : 'text',
                'nullable' => ($row['nullable'] ?? false) === true,
                'label' => is_string($row['label'] ?? null) ? $row['label'] : '',
                'description' => is_string($row['description'] ?? null) ? $row['description'] : '',
                'ranges' => $ranges,
                'choices' => $choices,
                'choiceLabels' => count($labels) === count($choices) ? array_combine($choices, $labels) : [],
                'usedWhen' => $usedWhen,
                'maxLength' => is_int($row['maxLength'] ?? null) ? $row['maxLength'] : null,
            ];
        }

        return $settings;
    }

    /**
     * Whether a piece's type states a hardware setting, whose field offers the hardware that holds a lock.
     *
     * @param  Hardware  $hardware  The piece.
     */
    public static function namesHardware(Hardware $hardware): bool
    {
        return in_array('hardware', array_column(self::of($hardware), 'type'), true);
    }

    /**
     * The hardware a hardware setting may name, each by its id with its words and, where it cannot be unlocked
     * now, the few words that say why, as the Unlock form draws them (docs/design.md HW-16): every piece the
     * person may see that is not retired and of a type the catalogue marks as holding a latch, but the piece
     * whose page it is.
     *
     * @param  list<Hardware>  $pieces  The pieces the person may see.
     * @param  string  $own  The id of the piece whose page it is.
     * @return array<string, array{label: string, off: ?string}> By id, in the order of the words.
     */
    public static function hardwareChoices(array $pieces, string $own): array
    {
        $latched = array_values(array_filter($pieces, static fn (Hardware $piece): bool => $piece->id !== $own && $piece->state !== HardwareState::Retired && $piece->type instanceof HardwareType && $piece->type->hasLatch()));

        return array_map(static fn (array $choice): array => ['label' => $choice['label'], 'off' => $choice['off']], ShowUnlock::choices($latched));
    }

    /**
     * The fields of a type's secret settings, dotted as a request names them (`settings.password`), which a
     * refused save never puts back.
     *
     * @param  HardwareType  $type  The type.
     * @return list<string>
     */
    public static function secretFields(HardwareType $type): array
    {
        $fields = [];
        foreach (self::ofType($type) as $setting) {
            if ($setting['type'] === 'secret') {
                $fields[] = self::FIELD.'.'.$setting['name'];
            }
        }

        return $fields;
    }

    /**
     * Whether a secret setting of a piece is set, as the server answers it.
     *
     * @param  Hardware  $hardware  The piece.
     * @param  string  $name  The setting's name.
     */
    public static function secretSet(Hardware $hardware, string $name): bool
    {
        return ($hardware->settings[$name] ?? null) === true;
    }

    /**
     * Each setting's value as its field holds it, by name: empty for none, a moment in the organization's
     * time zone, and a secret always empty, since it is never drawn back.
     *
     * @param  Hardware  $hardware  The piece.
     * @param  OrganizationTime  $moments  The organization's time zone.
     * @return array<string, string>
     */
    public static function values(Hardware $hardware, OrganizationTime $moments): array
    {
        $values = [];
        foreach (self::of($hardware) as $setting) {
            $value = $hardware->settings[$setting['name']] ?? null;
            $values[$setting['name']] = match (true) {
                $value === null, $setting['type'] === 'secret' => '',
                $setting['type'] === 'moment' && is_string($value) => self::momentForField($value, $moments),
                default => (string) $value,
            };
        }

        return $values;
    }

    /**
     * Each setting's value as its field holds it on a new piece of a type, by name: the default the type
     * states, empty for none, and a secret always empty.
     *
     * @param  HardwareType  $type  The type.
     * @return array<string, string>
     */
    public static function defaults(HardwareType $type): array
    {
        $values = [];
        foreach ($type->settings() as $row) {
            if (! is_array($row) || ! is_string($row['name'] ?? null)) {
                continue;
            }
            $default = $row['default'] ?? null;
            $values[$row['name']] = ($row['type'] ?? null) === 'secret' || ! is_scalar($default) ? '' : (string) $default;
        }

        return $values;
    }

    /**
     * The values a form was drawn with, written the one way that what was sent is compared in.
     *
     * @param  array<string, string>  $values  Each value as its field holds it, by name.
     */
    public static function drawn(array $values): string
    {
        return json_encode($values, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    /**
     * The settings to set, sent whole; null where the form sent none, or what it was drawn with.
     *
     * @param  Request  $request  The form.
     * @param  OrganizationTime  $moments  The organization's time zone, which a moment is typed in.
     * @return SetHardwareSettingsRequest|ShownRefusal|null A refusal where a moment typed is not one.
     */
    public static function toSet(Request $request, OrganizationTime $moments): SetHardwareSettingsRequest|ShownRefusal|null
    {
        $type = HardwareType::tryFrom(FormInput::text($request, self::DRAWN_TYPE));
        $sent = $request->input(self::FIELD);
        if ($type === null || ! is_array($sent)) {
            return null;
        }
        $typed = [];
        $left = [];
        foreach (self::ofType($type) as $setting) {
            if ($setting['usedWhen'] !== null && ! array_key_exists($setting['name'], $sent)) {
                $left[$setting['name']] = true;
            }
            $field = $sent[$setting['name']] ?? '';
            $typed[$setting['name']] = is_string($field) ? ($setting['type'] === 'secret' ? $field : trim($field)) : '';
        }
        if (self::drawn($typed) === FormInput::text($request, self::DRAWN)) {
            return null;
        }
        $values = new \stdClass;
        foreach (self::ofType($type) as $setting) {
            $text = $typed[$setting['name']];
            if (isset($left[$setting['name']])) {
                continue;
            }
            if ($setting['type'] === 'secret') {
                if ($text !== '') {
                    $values->{$setting['name']} = $text;
                }

                continue;
            }
            if ($text === '') {
                $values->{$setting['name']} = null;

                continue;
            }
            if ($setting['type'] === 'moment') {
                $moment = $moments->fromField($text, self::FIELD.'.'.$setting['name']);
                if ($moment instanceof ShownRefusal) {
                    return $moment;
                }
                $values->{$setting['name']} = $moment?->format(\DateTimeInterface::ATOM);

                continue;
            }
            $values->{$setting['name']} = $setting['type'] === 'integer' && preg_match('/^-?[0-9]{1,9}$/', $text) === 1 ? (int) $text : $text;
        }

        return new SetHardwareSettingsRequest($values);
    }

    /**
     * The words that say when a setting used with some choices of another is used, as its hint ends: "Used
     * only where When allowed, the camera is Quick reply."; empty for a setting always used.
     *
     * @param  array{usedWhen: ?array{setting: string, choices: list<string>}}  $setting  The setting, as {@see ofType()} gives it.
     * @param  list<array{name: string, label: string, choiceLabels: array<string, string>}>  $settings  Every setting of its type.
     */
    public static function usedWhenWords(array $setting, array $settings): string
    {
        $when = $setting['usedWhen'];
        if ($when === null) {
            return '';
        }
        $governing = array_values(array_filter($settings, static fn (array $other): bool => $other['name'] === $when['setting']))[0] ?? null;
        if ($governing === null) {
            return '';
        }
        $choices = array_map(static fn (string $choice): string => $governing['choiceLabels'][$choice] ?? Words::of($choice), $when['choices']);

        return 'Used only when "'.$governing['label'].'" is set to '.implode(' or ', array_map(static fn (string $words): string => '"'.$words.'"', $choices)).'.';
    }

    /**
     * Whether a setting used with some choices of another is used with the value that other holds now, as
     * its field holds it; true for a setting always used.
     *
     * @param  array{usedWhen: ?array{setting: string, choices: list<string>}}  $setting  The setting, as {@see ofType()} gives it.
     * @param  array<string, string>  $values  Each setting's value as its field holds it, by name.
     */
    public static function usedNow(array $setting, array $values): bool
    {
        return $setting['usedWhen'] === null || in_array($values[$setting['usedWhen']['setting']] ?? '', $setting['usedWhen']['choices'], true);
    }

    /**
     * The limits of a number, as the form's hint says them: "4 to 9 or 14 to 19".
     *
     * @param  list<array{0: int, 1: int}>  $ranges  The ranges.
     */
    public static function rangesInWords(array $ranges): string
    {
        return implode(' or ', array_map(static fn (array $range): string => $range[0].' to '.$range[1], $ranges));
    }

    /**
     * A moment the API gave, as a date-and-time field holds it.
     *
     * @param  string  $value  The moment, in ISO 8601.
     * @param  OrganizationTime  $moments  The organization's time zone.
     */
    private static function momentForField(string $value, OrganizationTime $moments): string
    {
        try {
            return $moments->forField(new \DateTimeImmutable($value));
        } catch (\Exception) {
            return '';
        }
    }
}

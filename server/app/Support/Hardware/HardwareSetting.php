<?php

declare(strict_types=1);

namespace App\Support\Hardware;

use App\Enums\Catalogue\HardwareType;
use App\Enums\Hardware\HardwareSettingType;
use App\Support\PublicId;
use Carbon\CarbonImmutable;

/**
 * One setting a type of hardware states for its pieces (docs/design.md HW-17): its name, its type, its
 * limits, whether it may be left empty, the value it starts from, and its label and description for the
 * form. The catalogue answers it whole ({@see toCatalogue()}), so a page draws its form from it and names
 * no type. A rule across settings is its type's own ({@see HardwareType::settingFaults()}).
 */
final readonly class HardwareSetting
{
    /** The formats a moment is taken in: ISO 8601 with its offset, with or without fractions of a second. */
    public const string MOMENT_FORMATS = 'Y-m-d\TH:i:sP,Y-m-d\TH:i:sp,Y-m-d\TH:i:s.vP,Y-m-d\TH:i:s.vp,Y-m-d\TH:i:s.uP,Y-m-d\TH:i:s.up';

    /** One line with no control character: what a secret is. */
    private const string ONE_LINE = '~^[^\x00-\x1F\x7F]+$~D';

    /** How a moment is kept and answered: in UTC, to the second. */
    private const string MOMENT_ANSWER = 'Y-m-d\TH:i:s\Z';

    /**
     * @param  string  $name  Its name, lowerCamelCase, the key of its value.
     * @param  HardwareSettingType  $type  Its type.
     * @param  bool  $nullable  Whether it may be left empty, as null.
     * @param  int|string|null  $default  The value it starts from, and takes where it is left out.
     * @param  string  $label  Its name as a person reads it.
     * @param  string  $description  A few words for the form; empty for none.
     * @param  list<array{0: int, 1: int}>  $ranges  For an integer, the ranges it may be in, each from and to, both taken; empty otherwise.
     * @param  list<string>  $choices  For a choice, the values it may be; empty otherwise.
     * @param  ?int  $maxLength  For a text or a secret, the most bytes it may have, since a piece keeps it in that many; null otherwise.
     * @param  ?string  $pattern  For a text, the pattern it matches, as a regular expression without delimiters; null otherwise.
     * @param  string  $format  For a text or a secret, what it must be, in words that follow "Enter"; for a hardware setting, which hardware it may name; empty otherwise.
     * @param  list<string>  $choiceLabels  For a choice, each value as a person reads it, in the order of the values; empty where the values read well as words.
     * @param  ?array{setting: string, choices: list<string>}  $usedWhen  Where it is used only with some choices of another setting of the same type: that setting's name and those choices; null where it is always used. Its value is still checked and kept as any other's.
     */
    public function __construct(
        public string $name,
        public HardwareSettingType $type,
        public bool $nullable,
        public int|string|null $default,
        public string $label,
        public string $description = '',
        public array $ranges = [],
        public array $choices = [],
        public ?int $maxLength = null,
        public ?string $pattern = null,
        public string $format = '',
        public array $choiceLabels = [],
        public ?array $usedWhen = null,
    ) {}

    /**
     * Its row in the catalogue of hardware types, every field present.
     *
     * @return array{name: string, type: string, nullable: bool, default: int|string|null, label: string, description: string, ranges: list<array{0: int, 1: int}>, choices: list<string>, choiceLabels: list<string>, usedWhen: ?array{setting: string, choices: list<string>}, maxLength: ?int, pattern: ?string, format: string}
     */
    public function toCatalogue(): array
    {
        return [
            'name' => $this->name,
            'type' => $this->type->value,
            'nullable' => $this->nullable,
            'default' => $this->default,
            'label' => $this->label,
            'description' => $this->description,
            'ranges' => $this->ranges,
            'choices' => $this->choices,
            'choiceLabels' => $this->choiceLabels,
            'usedWhen' => $this->usedWhen,
            'maxLength' => $this->maxLength,
            'pattern' => $this->pattern,
            'format' => $this->format,
        ];
    }

    /**
     * Why a value sent is not taken, in words to the person; null where it is.
     *
     * @param  array<array-key, mixed>|string|int|float|bool|null  $value  The value, as sent: any JSON value.
     */
    public function fault(mixed $value): ?string
    {
        if ($value === null) {
            return $this->nullable ? null : 'Choose a value.';
        }

        return match ($this->type) {
            HardwareSettingType::Integer => is_int($value) && $this->inRanges($value) ? null : 'Enter a whole number '.$this->rangesInWords().'.',
            HardwareSettingType::Choice => is_string($value) && in_array($value, $this->choices, true) ? null : 'Choose one of '.implode(', ', $this->choices).'.',
            HardwareSettingType::Text => is_string($value) && strlen($value) <= ($this->maxLength ?? PHP_INT_MAX) && ($this->pattern === null || preg_match('~'.$this->pattern.'~D', $value) === 1) ? null : 'Enter '.$this->format.'.',
            HardwareSettingType::Moment => is_string($value) && self::moment($value) !== null ? null : 'Enter a date and time.',
            HardwareSettingType::Secret => is_string($value) && $value !== '' && strlen($value) <= ($this->maxLength ?? PHP_INT_MAX) && preg_match(self::ONE_LINE, $value) === 1 ? null : 'Enter '.$this->format.'.',
            HardwareSettingType::Hardware => is_string($value) && PublicId::fromText($value) instanceof PublicId ? null : 'Choose '.$this->format.'.',
        };
    }

    /**
     * A value taken, as it is kept and answered: a moment in UTC to the second, anything else as sent.
     *
     * @param  int|string|null  $value  A value that passed {@see fault()}.
     */
    public function kept(int|string|null $value): int|string|null
    {
        if ($this->type === HardwareSettingType::Moment && is_string($value)) {
            return self::moment($value)?->utc()->format(self::MOMENT_ANSWER);
        }

        return $value;
    }

    /**
     * A moment sent, read in one of the formats taken; null where it is in none of them.
     *
     * @param  string  $value  The text.
     */
    private static function moment(string $value): ?CarbonImmutable
    {
        foreach (explode(',', self::MOMENT_FORMATS) as $format) {
            $read = \DateTimeImmutable::createFromFormat('!'.$format, $value);
            $errors = \DateTimeImmutable::getLastErrors();
            if ($read !== false && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) {
                return CarbonImmutable::instance($read);
            }
        }

        return null;
    }

    /**
     * Whether a whole number is inside one of the ranges.
     *
     * @param  int  $value  The number.
     */
    private function inRanges(int $value): bool
    {
        foreach ($this->ranges as [$from, $to]) {
            if ($value >= $from && $value <= $to) {
                return true;
            }
        }

        return false;
    }

    /**
     * The ranges, as a person reads them: "from 4 to 9 or 14 to 19".
     */
    private function rangesInWords(): string
    {
        return 'from '.implode(' or ', array_map(static fn (array $range): string => $range[0].' to '.$range[1], $this->ranges));
    }
}

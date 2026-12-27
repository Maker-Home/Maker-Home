<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Integrations\PluginCellType;
use App\Enums\Integrations\PluginTone;
use App\Support\Memberships\Money;

/**
 * One cell of a row of a plugin's table (INT-6): the one value of its column's type, made by the
 * function of that type. A status is a text with a tone.
 */
final readonly class PluginCell
{
    /** The most characters a cell's text has. */
    public const int TEXT_MAX_LENGTH = 200;

    /**
     * @param  PluginCellType  $type  The type of its value, which is its column's.
     * @param  ?string  $text  For `text` and `status`: the words.
     * @param  int|float|null  $number  For `number`: the number.
     * @param  ?Money  $money  For `money`: the amount.
     * @param  ?\DateTimeImmutable  $at  For `moment`: the moment.
     * @param  ?bool  $boolean  For `boolean`: yes or no.
     * @param  ?PluginTone  $tone  For `status`: how it reads; null for plain.
     * @param  ?PluginRecordReference  $reference  For `reference`: the record.
     *
     * @throws PluginNonsense When its text is empty or too long.
     */
    private function __construct(
        public PluginCellType $type,
        public ?string $text = null,
        public int|float|null $number = null,
        public ?Money $money = null,
        public ?\DateTimeImmutable $at = null,
        public ?bool $boolean = null,
        public ?PluginTone $tone = null,
        public ?PluginRecordReference $reference = null,
    ) {
        PluginPageLimits::requireOptionalWords($text, self::TEXT_MAX_LENGTH, 'cell\'s text');
    }

    /** A cell of plain text. */
    public static function text(string $text): self
    {
        return new self(PluginCellType::Text, text: $text);
    }

    /** A cell of a number. */
    public static function number(int|float $number): self
    {
        return new self(PluginCellType::Number, number: $number);
    }

    /** A cell of an amount of money. */
    public static function money(Money $money): self
    {
        return new self(PluginCellType::Money, money: $money);
    }

    /** A cell of a moment. */
    public static function moment(\DateTimeImmutable $at): self
    {
        return new self(PluginCellType::Moment, at: $at);
    }

    /** A cell of yes or no. */
    public static function boolean(bool $boolean): self
    {
        return new self(PluginCellType::Boolean, boolean: $boolean);
    }

    /**
     * A cell of how a thing stands.
     *
     * @param  string  $text  The words.
     * @param  ?PluginTone  $tone  How it reads; null for plain.
     */
    public static function status(string $text, ?PluginTone $tone = null): self
    {
        return new self(PluginCellType::Status, text: $text, tone: $tone);
    }

    /** A cell that names a record of the system's. */
    public static function reference(PluginRecordReference $reference): self
    {
        return new self(PluginCellType::Reference, reference: $reference);
    }
}

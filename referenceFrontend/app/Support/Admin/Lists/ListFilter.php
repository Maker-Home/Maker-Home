<?php

declare(strict_types=1);

namespace App\Support\Admin\Lists;

use App\ApiClient\PermissionKey;
use App\Enums\ListFilterType;

/**
 * One filter of an admin list, as the list declares it (docs/design.md ADM-1): the operation's own query
 * field, or the two a range of days names; what the bar's pill says; its type; the choices a choice
 * offers, by the value the address holds; for a record, where its choices are read; whether the bar
 * shows it from the start, not set, or only under Add filter; and the permissions that show its field,
 * as the contract names them (`x-shownWith`), any one of which is enough. A filter whose field the
 * caller is not shown is left out of the bar; the API still refuses it.
 */
final readonly class ListFilter
{
    /** What the address holds for yes and for no, as a person reads it in the address. */
    public const array YES_OR_NO = ['yes' => 'Yes', 'no' => 'No'];

    /** The longest text a text filter keeps, as the operations take it. */
    public const int TEXT_LENGTH = 100;

    /**
     * @param  string  $field  The operation's query field; for a range of days, the field of its first day.
     * @param  string  $label  What the pill says, in the usual words.
     * @param  ListFilterType  $type  How its address is read and its pill drawn.
     * @param  array<string, string>  $choices  For a choice, each value the address may hold and what it says.
     * @param  ?string  $until  For a range of days, the field of the day it ends before.
     * @param  ?class-string<RecordChoices>  $records  For a record, the class that reads its choices.
     * @param  bool  $shown  Whether the bar shows it from the start.
     * @param  list<PermissionKey>  $shownWith  The permissions that show its field; none where the list's own does.
     */
    private function __construct(
        public string $field,
        public string $label,
        public ListFilterType $type,
        public array $choices,
        public ?string $until,
        public ?string $records,
        public bool $shown,
        public array $shownWith,
    ) {}

    /**
     * A filter of one of a few choices, an enum of the contract.
     *
     * @param  string  $field  The operation's query field.
     * @param  string  $label  What the pill says.
     * @param  array<string, string>  $choices  Each value, as the operation takes it, and what it says.
     * @param  PermissionKey  ...$shownWith  The permissions that show its field.
     */
    public static function choice(string $field, string $label, array $choices, PermissionKey ...$shownWith): self
    {
        return new self($field, $label, ListFilterType::Choice, $choices, null, null, false, array_values($shownWith));
    }

    /**
     * A filter of yes or no, which the address holds as `yes` or `no` and the operation takes as a boolean.
     *
     * @param  string  $field  The operation's query field.
     * @param  string  $label  What the pill says.
     * @param  PermissionKey  ...$shownWith  The permissions that show its field.
     */
    public static function yesOrNo(string $field, string $label, PermissionKey ...$shownWith): self
    {
        return new self($field, $label, ListFilterType::YesOrNo, self::YES_OR_NO, null, null, false, array_values($shownWith));
    }

    /**
     * A filter of one record, by its id, chosen among those `$records` reads.
     *
     * @param  string  $field  The operation's query field.
     * @param  string  $label  What the pill says.
     * @param  class-string<RecordChoices>  $records  The class that reads the records to choose among.
     * @param  PermissionKey  ...$shownWith  The permissions that show its field.
     */
    public static function record(string $field, string $label, string $records, PermissionKey ...$shownWith): self
    {
        return new self($field, $label, ListFilterType::Record, [], null, $records, false, array_values($shownWith));
    }

    /**
     * A filter of a range of days, each `Y-m-d` in the address: from the first, and before the second.
     *
     * @param  string  $from  The operation's query field of the first day.
     * @param  string  $until  The operation's query field of the day the range ends before.
     * @param  string  $label  What the pill says.
     * @param  PermissionKey  ...$shownWith  The permissions that show its field.
     */
    public static function days(string $from, string $until, string $label, PermissionKey ...$shownWith): self
    {
        return new self($from, $label, ListFilterType::Days, [], $until, null, false, array_values($shownWith));
    }

    /**
     * A filter of text, up to {@see TEXT_LENGTH} characters.
     *
     * @param  string  $field  The operation's query field.
     * @param  string  $label  What the pill, or the search box, says.
     * @param  PermissionKey  ...$shownWith  The permissions that show its field.
     */
    public static function text(string $field, string $label, PermissionKey ...$shownWith): self
    {
        return new self($field, $label, ListFilterType::Text, [], null, null, false, array_values($shownWith));
    }

    /**
     * The same filter, shown on the bar from the start, not set.
     */
    public function shownFromStart(): self
    {
        return clone ($this, ['shown' => true]);
    }

    /**
     * The address's fields it reads: its own, and for a range of days the second as well.
     *
     * @return list<string>
     */
    public function fields(): array
    {
        return $this->until === null ? [$this->field] : [$this->field, $this->until];
    }
}

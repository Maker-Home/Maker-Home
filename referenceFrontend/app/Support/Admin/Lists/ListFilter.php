<?php

declare(strict_types=1);

namespace App\Support\Admin\Lists;

use App\ApiClient\PermissionKey;
use App\Enums\ListFilterType;

/**
 * One filter of an admin list, as the list declares it (ADM-1): the operation's own query
 * field, or the two a range of days names; what the bar's pill says; its type; the choices a choice
 * offers, by the value the address holds; for a record, where its choices are read; whether the bar
 * shows it from the start, not set, or only under Add filter; and what shows its field, as the contract
 * names it (`x-shownWith`), any one of which is enough: by the id of an operation that asks the permission
 * the contract names, or, where a part still names it so, by the permission itself.
 *
 * A filter whose field the caller is not shown is drawn on the bar disabled, where it would stand, saying
 * that they do not have permission for it, and sends nothing; the API still refuses it. A filter of a
 * person holds the person's id, chosen by the kit's search of the roll, and may offer Me, the signed-in
 * person, and fixed choices the operation takes beside an id, as `none` for nobody. A range of days may be
 * one the operation takes as moments, each day's start in the organization's time zone, one whose second
 * day is the last it includes, and one the operation also takes by a preset, a range named in place of its
 * days and worked out by the server. A filter another page sets has no pill and is not under Add filter:
 * the list keeps it, and its page says it in a line of its own. A filter offered only beside another is
 * drawn disabled, saying why in its own words, while the address does not set the field it waits on, and
 * the list's reader drops its value without that field. A choice may hold one of its choices while the
 * address sets none, and may be the address's own, sending the operation and the report another field.
 */
final readonly class ListFilter
{
    /** What the address holds for yes and for no, as a person reads it in the address. */
    public const array YES_OR_NO = ['yes' => 'Yes', 'no' => 'No'];

    /** The longest text a text filter keeps, as the operations take it. */
    public const int TEXT_LENGTH = 100;

    /** The query field of the one filter of the retired, which every list of a record that retires takes. */
    public const string RETIRED = 'retired';

    /**
     * @param  string  $field  The operation's query field; for a range of days, the field of its first day.
     * @param  string  $label  What the pill says, in the usual words.
     * @param  ListFilterType  $type  How its address is read and its pill drawn.
     * @param  array<string, string>  $choices  For a choice, each value the address may hold and what it says.
     * @param  ?string  $until  For a range of days, the field of the day it ends before.
     * @param  ?class-string<RecordChoices>  $records  For a record, the class that reads its choices.
     * @param  bool  $shown  Whether the bar shows it from the start.
     * @param  list<PermissionKey|string>  $shownWith  What shows its field, each an operation's id or a permission; none where the list's own does.
     * @param  bool  $moments  For a range of days, whether the operation and the report take each day as the moment it begins.
     * @param  bool  $lastDayIncluded  For a range of days, whether its second day is the last it includes, not the day it ends before.
     * @param  bool  $elsewhere  Whether another page sets it, so the bar draws no pill for it.
     * @param  ?string  $preset  For a range of days, the operation's query field of its preset; null where it takes none.
     * @param  ?string  $onlyWith  The field it is offered only beside; null where it stands alone.
     * @param  ?string  $onlyWithWords  What its disabled pill says while that field is not set; null where it stands alone.
     * @param  bool  $me  For a person, whether it offers Me, the signed-in person.
     * @param  ?string  $default  For a choice, the choice the list holds while the address sets none; null for none, where Any is.
     * @param  ?string  $sentAs  For a choice that is the address's own, the operation's and the report's field it sends; null where it is that field.
     * @param  array<string, ?string>  $sends  For a choice that is the address's own, what each choice sends that field, null for nothing.
     * @param  ?int  $mostDays  For a range of days, the most days the operation takes it to span, both ends included; null where it takes any.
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
        public bool $moments = false,
        public bool $lastDayIncluded = false,
        public bool $elsewhere = false,
        public ?string $preset = null,
        public ?string $onlyWith = null,
        public ?string $onlyWithWords = null,
        public bool $me = false,
        public ?string $default = null,
        public ?string $sentAs = null,
        public array $sends = [],
        public ?int $mostDays = null,
    ) {}

    /**
     * A filter of one of a few choices, an enum of the contract.
     *
     * @param  string  $field  The operation's query field.
     * @param  string  $label  What the pill says.
     * @param  array<string, string>  $choices  Each value, as the operation takes it, and what it says.
     * @param  PermissionKey|string  ...$shownWith  What shows its field: an operation's id, or a permission.
     */
    public static function choice(string $field, string $label, array $choices, PermissionKey|string ...$shownWith): self
    {
        return new self($field, $label, ListFilterType::Choice, $choices, null, null, false, array_values($shownWith));
    }

    /**
     * A filter of yes or no, which the address holds as `yes` or `no` and the operation takes as a boolean.
     *
     * @param  string  $field  The operation's query field.
     * @param  string  $label  What the pill says.
     * @param  PermissionKey|string  ...$shownWith  What shows its field: an operation's id, or a permission.
     */
    public static function yesOrNo(string $field, string $label, PermissionKey|string ...$shownWith): self
    {
        return new self($field, $label, ListFilterType::YesOrNo, self::YES_OR_NO, null, null, false, array_values($shownWith));
    }

    /**
     * The one filter of the retired (ADM-1), a yes or no shown from the start, which every list
     * of a record that retires declares the same: left out, the list holds those not retired, and Yes holds
     * the retired ones alone, as the operation's `retired` gives them. Its pill says Deleted, the screens' word,
     * since Delete is the act that retires a record there.
     */
    public static function retired(): self
    {
        return self::yesOrNo(self::RETIRED, 'Deleted')->shownFromStart();
    }

    /**
     * Whether a list's query asks the retired records alone and nothing else, the order aside, so that its
     * page, empty, says there are no retired ones.
     *
     * @param  array<string, string>  $kept  The list's query without its page ({@see ListQuery::withoutPage()}).
     */
    public static function retiredAlone(array $kept): bool
    {
        return array_diff_key($kept, [ListDeclaration::SORT => true, ListDeclaration::CURSOR => true]) === [self::RETIRED => 'yes'];
    }

    /**
     * A filter of one record, by its id, chosen among those `$records` reads.
     *
     * @param  string  $field  The operation's query field.
     * @param  string  $label  What the pill says.
     * @param  ?class-string<RecordChoices>  $records  The class that reads the records to choose among; null for a filter
     *                                                 another page sets ({@see setElsewhere()}), whose choices are never drawn.
     * @param  PermissionKey|string  ...$shownWith  What shows its field: an operation's id, or a permission.
     */
    public static function record(string $field, string $label, ?string $records, PermissionKey|string ...$shownWith): self
    {
        return new self($field, $label, ListFilterType::Record, [], null, $records, false, array_values($shownWith));
    }

    /**
     * A filter of one person, by their id, as the API gives it: its pill offers Any, the person chosen, and
     * the kit's search of the roll, which sets it.
     *
     * @param  string  $field  The operation's query field.
     * @param  string  $label  What the pill says.
     * @param  PermissionKey|string  ...$shownWith  What shows its field: an operation's id, or a permission.
     */
    public static function person(string $field, string $label, PermissionKey|string ...$shownWith): self
    {
        return new self($field, $label, ListFilterType::Person, [], null, null, false, array_values($shownWith));
    }

    /**
     * A filter of a range of days, each `Y-m-d` in the address: from the first, and before the second, or
     * through it ({@see throughLastDay()}).
     *
     * @param  string  $from  The operation's query field of the first day.
     * @param  string  $until  The operation's query field of the day the range ends before, or of its last day.
     * @param  string  $label  What the pill says.
     * @param  PermissionKey|string  ...$shownWith  What shows its field: an operation's id, or a permission.
     */
    public static function days(string $from, string $until, string $label, PermissionKey|string ...$shownWith): self
    {
        return new self($from, $label, ListFilterType::Days, [], $until, null, false, array_values($shownWith));
    }

    /**
     * A filter of text, up to {@see TEXT_LENGTH} characters.
     *
     * @param  string  $field  The operation's query field.
     * @param  string  $label  What the pill, or the search box, says.
     * @param  PermissionKey|string  ...$shownWith  What shows its field: an operation's id, or a permission.
     */
    public static function text(string $field, string $label, PermissionKey|string ...$shownWith): self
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
     * The same range of days, which the operation and the list's report take as moments: each day the
     * address holds is sent as the moment it begins in the organization's time zone
     * ({@see ListQuery::moment()}), and a saved view's moment comes back as the day it falls on.
     */
    public function asMoments(): self
    {
        return clone ($this, ['moments' => true]);
    }

    /**
     * The same range of days, whose second day is the last it includes: its field reads "To", where one
     * that ends before it reads "Before"; the pill says the days included either way.
     */
    public function throughLastDay(): self
    {
        return clone ($this, ['lastDayIncluded' => true]);
    }

    /**
     * The same range of days, which the operation also takes by a preset, one value of the contract's
     * `datePreset` ({@see DatePreset}) in its own field: the bar offers the presets beside a custom
     * range, and the address holds the preset alone or the days alone, never both. Where the operation
     * takes a range of at most `$mostDays` days, the bar offers only the presets that can never cover more.
     *
     * @param  string  $field  The operation's query field of the preset.
     * @param  ?int  $mostDays  The most days the operation takes the range to span, both ends included; null where it takes any.
     */
    public function withPreset(string $field, ?int $mostDays = null): self
    {
        return clone ($this, ['preset' => $field, 'mostDays' => $mostDays]);
    }

    /**
     * The same filter, which another page sets, as the Billing tab of a person's page sets the payer: the bar draws no
     * pill for it and offers it under no Add filter. The list's reader keeps it, the bar's form carries it
     * in a hidden field, Clear all keeps it, and the report, a saved view and the read of neighbors are
     * given it. The list's page says it in a line of its own, with a link that clears it. A filter that a
     * parameter of the list's route names, the record whose list it is, is declared so too: its value is
     * taken from the path alone, and the bar draws nothing for it ({@see ListDeclaration::$routeParameters}).
     */
    public function setElsewhere(): self
    {
        return clone ($this, ['elsewhere' => true]);
    }

    /**
     * The same filter of a person, offering Me, the signed-in person, first after Any.
     */
    public function withMe(): self
    {
        return clone ($this, ['me' => true]);
    }

    /**
     * The same filter of a person, offering values the operation takes beside a person's id, each with what it
     * says, as `none` for the items assigned to nobody.
     *
     * @param  array<string, string>  $choices  Each value, as the operation takes it, and what it says.
     */
    public function withChoices(array $choices): self
    {
        return clone ($this, ['choices' => $choices]);
    }

    /**
     * The same filter, offered only beside another, as whether a program was completed is offered only
     * beside the program: while the address does not set that field, the bar draws it disabled where it
     * would stand, saying `$words` in place of the kit's sentence of a missing permission, which still
     * comes first; and the list's reader drops
     * its value, so the API is never asked for it alone.
     *
     * @param  string  $field  The operation's query field it waits on.
     * @param  string  $words  What its disabled pill says, in one short sentence to the person.
     */
    public function onlyWith(string $field, string $words): self
    {
        return clone ($this, ['onlyWith' => $field, 'onlyWithWords' => $words]);
    }

    /**
     * The same choice, which the list holds while the address sets none, as the audit trail opens on the
     * work of people and keys: the bar draws it chosen in place of Any, and Clear all, Show all and a
     * built-in view leave the list on it. The address never holds it, so its reader drops it there.
     *
     * @param  string  $choice  One of its choices.
     */
    public function byDefault(string $choice): self
    {
        return clone ($this, ['default' => $choice]);
    }

    /**
     * The same choice, whose values are the address's own: each sends the operation and the list's
     * report the field `$field` with the value `$sends` gives it, or nothing where that is null, as
     * Done by sends the origins of the work that acted. A saved view's value of that field comes back as
     * the choice that sends it, and a view that holds none as the choice that sends nothing.
     *
     * @param  string  $field  The operation's and the report's field.
     * @param  array<string, ?string>  $sends  What each choice sends, by the value the address holds.
     */
    public function sentAs(string $field, array $sends): self
    {
        return clone ($this, ['sentAs' => $field, 'sends' => $sends]);
    }

    /**
     * What a choice that is the address's own sends ({@see sentAs()}), for its value in the address or,
     * where it holds none, its default.
     *
     * @param  ?string  $value  Its value in the address; null where it holds none.
     * @return ?string Null where the choice sends nothing.
     */
    public function sent(?string $value): ?string
    {
        return $this->sends[$value ?? $this->default ?? ''] ?? null;
    }

    /**
     * The address's fields it reads: its own, and for a range of days the second as well, then its
     * preset's where it takes one.
     *
     * @return list<string>
     */
    public function fields(): array
    {
        return match (true) {
            $this->until === null => [$this->field],
            $this->preset === null => [$this->field, $this->until],
            default => [$this->field, $this->until, $this->preset],
        };
    }
}

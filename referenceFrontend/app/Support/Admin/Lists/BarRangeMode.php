<?php

declare(strict_types=1);

namespace App\Support\Admin\Lists;

/**
 * One preset of a range's panel on the list's bar ({@see BarRange}): the value its radio sends, the words
 * beside its radio and its full name for the pill, the heading of the group it is drawn in, the days it
 * covers today as the bar says them, for the person's eye alone, and whether the address holds it.
 */
final readonly class BarRangeMode
{
    /**
     * @param  string  $value  The preset's value, as the operation takes it.
     * @param  string  $label  The words beside its radio: "Today", or "Month" under Period to date.
     * @param  string  $name  Its full name, as the pill says it: "Month to date".
     * @param  string  $group  The heading of the group it is drawn in: "This period"; empty for none.
     * @param  string  $days  The days it covers today: "Oct 21 – Nov 19".
     * @param  bool  $checked  Whether the address holds it now.
     */
    public function __construct(
        public string $value,
        public string $label,
        public string $name,
        public string $group,
        public string $days,
        public bool $checked,
    ) {}
}

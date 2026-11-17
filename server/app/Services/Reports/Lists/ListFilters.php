<?php

declare(strict_types=1);

namespace App\Services\Reports\Lists;

use App\Http\Requests\ApiRequest;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\Factory as ValidationFactory;

/**
 * The filters of a list, as its report takes them (docs/design.md REP-3, ADM-1): a list's report takes
 * the list operation's filters as its parameters, by the same names, and each value is checked by the
 * list's own rules, so the report keeps to exactly what the list would. The engine checks a parameter's
 * choices alone, so a value the list would refuse, such as an id or a moment written wrong, is checked
 * here, and a report given one finds no rows.
 */
final readonly class ListFilters
{
    /**
     * @param  ValidationFactory  $validation  Checks the values by the list's rules.
     */
    public function __construct(private ValidationFactory $validation) {}

    /**
     * Whether every value given is one the list's operation takes.
     *
     * @param  ApiRequest  $list  The list operation's input, whose rules are its filters' own.
     * @param  array<string, string>  $parameters  The report's parameters, by name.
     */
    public function accepts(ApiRequest $list, array $parameters): bool
    {
        return ! $this->validation->make($parameters, $list->rules())->fails();
    }

    /**
     * A moment a list takes, in UTC, as the list reads it; null where none was given.
     *
     * @param  ?string  $value  The value, already accepted.
     */
    public static function moment(?string $value): ?\DateTimeImmutable
    {
        return $value === null ? null : CarbonImmutable::parse($value)->utc()->toDateTimeImmutable();
    }

    /**
     * The end of a run's moment as a bound that keeps out what came after it, in UTC as a list's own
     * bounds are: the first whole second after the moment. A query writes a bound in whole seconds, so a
     * bound with a fraction would be cut back and keep out what was made in the moment's own second;
     * a day's end, its last microsecond, gives the next day's start exactly.
     *
     * @param  \DateTimeImmutable  $at  The moment the run reads at.
     */
    public static function after(\DateTimeImmutable $at): \DateTimeImmutable
    {
        $utc = $at->setTimezone(new \DateTimeZone('UTC'));

        return $utc->setTime((int) $utc->format('H'), (int) $utc->format('i'), (int) $utc->format('s'))->modify('+1 second');
    }

    /**
     * The earlier of a bound given and the run's own, so a run never reads past its moment.
     *
     * @param  ?\DateTimeImmutable  $given  The bound the parameters gave; null for none.
     * @param  \DateTimeImmutable  $at  The moment the run reads at.
     */
    public static function before(?\DateTimeImmutable $given, \DateTimeImmutable $at): \DateTimeImmutable
    {
        $own = self::after($at);

        return $given !== null && $given < $own ? $given : $own;
    }
}

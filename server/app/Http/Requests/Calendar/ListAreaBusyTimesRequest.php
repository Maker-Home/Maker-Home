<?php

declare(strict_types=1);

namespace App\Http\Requests\Calendar;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use Illuminate\Validation\Validator;

/**
 * The input of reading the times areas are taken by private uses (docs/design.md EVT-26, API-5): a span
 * of days and the page, and nothing else.
 */
#[Describes('The span\'s first day, where the organization is.', field: 'from')]
#[Describes('Its last day, where the organization is: not before from, and at most '.self::MOST_DAYS.' days after it.', field: 'until', checkedBeyondRules: true)]
#[Filter('from', reads: 'startsAt')]
#[Filter('until', reads: 'startsAt')]
final class ListAreaBusyTimesRequest extends ApiRequest
{
    use PagedRequest;
    use SpanOfDays;

    /**
     * The span, then the page.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            ...$this->spanRules(),
            ...$this->pageRules(),
        ];
    }

    /**
     * The checks the rules cannot state: the span's ({@see SpanOfDays}).
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        return $this->spanChecks();
    }
}

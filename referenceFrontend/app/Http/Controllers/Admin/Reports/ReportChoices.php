<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Reports;

use App\ApiClient\Omitted;
use App\ApiClient\ReportRun;
use App\ApiClient\RunReportRequest;
use App\ApiClient\SavedView;
use App\Support\Admin\FormInput;
use Illuminate\Http\Request;

/**
 * What a report's form is filled with, and what it sends (docs/design.md REP-2, REP-3, REP-9): the day,
 * or the first and the last day of a period, whether the period before is set beside it, the column the
 * rows are grouped by, and the report's own parameters by name. The form is filled from the run the page
 * shows, or from the saved view it opens, or left empty; a saved view keeps the group and the parameters
 * alone, since the operations keep no day. The fields are named as `runReport` names them, so a refusal
 * marks its own field.
 */
final readonly class ReportChoices
{
    /** The form's name on the report's page. */
    public const string FORM = 'run';

    /** The field of the saved view a run was asked from, so its page still offers to update it. */
    public const string VIEW = 'savedViewId';

    /**
     * @param  string  $on  The day of a report of one day; empty for today.
     * @param  string  $from  The first day of a report of a period.
     * @param  string  $to  The last day of a report of a period.
     * @param  bool  $comparePrevious  Whether the period before is set beside it.
     * @param  string  $groupBy  The column the rows are grouped by; empty for none.
     * @param  array<string, string>  $parameters  The report's own parameters, by name; one left empty is not sent.
     * @param  string  $sort  The order of the report's list, as an admin list's Export sends it; empty for the list's own.
     */
    public function __construct(
        public string $on = '',
        public string $from = '',
        public string $to = '',
        public bool $comparePrevious = false,
        public string $groupBy = '',
        public array $parameters = [],
        public string $sort = '',
    ) {}

    /**
     * What a run was asked for. The API gives a run of one day as its first and last day alike.
     *
     * @param  ReportRun  $run  The run.
     * @param  bool  $forADay  Whether its report is run for one day.
     */
    public static function ofRun(ReportRun $run, bool $forADay): self
    {
        return $forADay
            ? new self(on: $run->from, comparePrevious: $run->comparePrevious, groupBy: $run->groupBy ?? '', parameters: self::texts($run->parameters))
            : new self(from: $run->from, to: $run->to, comparePrevious: $run->comparePrevious, groupBy: $run->groupBy ?? '', parameters: self::texts($run->parameters));
    }

    /**
     * What a saved view keeps: its group and its parameters.
     *
     * @param  SavedView  $view  The view.
     */
    public static function ofView(SavedView $view): self
    {
        return new self(groupBy: $view->groupBy ?? '', parameters: self::texts($view->parameters));
    }

    /**
     * The group and the parameters the address of the form that saves or updates a view carries, as
     * {@see query()} writes them.
     *
     * @param  Request  $request  The request.
     */
    public static function ofQuery(Request $request): self
    {
        $parameters = $request->query->all()['parameters'] ?? [];

        return new self(groupBy: FormInput::query($request, 'groupBy') ?? '', parameters: is_array($parameters) ? self::texts($parameters) : []);
    }

    /**
     * What the run form sent.
     *
     * @param  Request  $request  The form.
     */
    public static function ofForm(Request $request): self
    {
        return new self(
            on: FormInput::text($request, 'on'),
            from: FormInput::text($request, 'from'),
            to: FormInput::text($request, 'to'),
            comparePrevious: FormInput::ticked($request, 'comparePrevious'),
            groupBy: FormInput::text($request, 'groupBy'),
            parameters: FormInput::named($request, 'parameters'),
        );
    }

    /**
     * What a form that saves the group and the parameters sent, as the run form names them, with the order
     * an admin list's Export sends beside them.
     *
     * @param  Request  $request  The form.
     */
    public static function ofViewForm(Request $request): self
    {
        return new self(groupBy: FormInput::text($request, 'groupBy'), parameters: FormInput::named($request, 'parameters'), sort: FormInput::text($request, 'sort'));
    }

    /**
     * The run as `runReport` takes it: only what was given, so a report is never sent a field its form did
     * not draw, and the API says what is missing.
     */
    public function toRun(): RunReportRequest
    {
        $parameters = $this->given();

        return new RunReportRequest(
            on: $this->on === '' ? Omitted::Field : $this->on,
            from: $this->from === '' ? Omitted::Field : $this->from,
            to: $this->to === '' ? Omitted::Field : $this->to,
            comparePrevious: $this->comparePrevious ? true : Omitted::Field,
            groupBy: $this->groupBy === '' ? Omitted::Field : $this->groupBy,
            sort: $this->sort === '' ? Omitted::Field : $this->sort,
            parameters: $parameters === [] ? Omitted::Field : $parameters,
        );
    }

    /**
     * The parameters given a value.
     *
     * @return array<string, string>
     */
    public function given(): array
    {
        return array_filter($this->parameters, static fn (string $value): bool => $value !== '');
    }

    /**
     * The group and the parameters as the address of the form that saves or updates a view carries them.
     *
     * @return array<string, string|array<string, string>>
     */
    public function query(): array
    {
        $query = [];
        if ($this->groupBy !== '') {
            $query['groupBy'] = $this->groupBy;
        }
        if ($this->given() !== []) {
            $query['parameters'] = $this->given();
        }

        return $query;
    }

    /**
     * The text values of a map the API or a form gave, by name.
     *
     * @param  array<array-key, mixed>  $values  The map.
     * @return array<string, string>
     */
    private static function texts(array $values): array
    {
        $texts = [];
        foreach ($values as $name => $value) {
            if (is_string($value) || is_int($value)) {
                $texts[(string) $name] = (string) $value;
            }
        }

        return $texts;
    }
}

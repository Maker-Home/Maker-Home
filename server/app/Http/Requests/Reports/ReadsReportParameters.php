<?php

declare(strict_types=1);

namespace App\Http\Requests\Reports;

/**
 * The rules and the reading of a report's own parameters, as a run and a saved view both take them: an
 * object of text values by the parameters' names, the column to group by, and the order of a list's
 * report. Which names, values and orders a report takes is checked against its definition, by the engine.
 */
trait ReadsReportParameters
{
    /**
     * The rules of the parameters, of the column to group by and of the order.
     *
     * @param  bool  $groupMayBeCleared  Whether the group and the order may be sent as null to clear them.
     * @return array<string, list<string>>
     */
    protected static function parameterRules(bool $groupMayBeCleared = false): array
    {
        return [
            'groupBy' => ['sometimes', ...($groupMayBeCleared ? ['nullable'] : []), 'string', 'regex:/^[a-z][A-Za-z0-9]{0,39}$/'],
            'sort' => ['sometimes', ...($groupMayBeCleared ? ['nullable'] : []), 'string', 'regex:/^-?[a-z][A-Za-z0-9]{0,39}$/'],
            'parameters' => ['sometimes', 'array', 'max:20'],
            'parameters.*' => ['string', 'min:1', 'max:200'],
        ];
    }

    /**
     * The parameters sent; null where none were.
     *
     * @return ?array<string, string>
     */
    public function parameters(): ?array
    {
        $parameters = $this->validated('parameters');
        if (! is_array($parameters)) {
            return null;
        }
        $read = [];
        foreach ($parameters as $name => $value) {
            $read[(string) $name] = (string) $value;
        }

        return $read;
    }

    /**
     * The column to group by; null for none or where it was not sent.
     */
    public function groupBy(): ?string
    {
        $groupBy = $this->validated('groupBy');

        return is_string($groupBy) ? $groupBy : null;
    }

    /**
     * The order of a list's report; null for the list's own or where it was not sent.
     */
    public function sort(): ?string
    {
        $sort = $this->validated('sort');

        return is_string($sort) ? $sort : null;
    }
}

<?php

declare(strict_types=1);

namespace App\Http\Requests\Reports;

/**
 * The rules and the reading of a report's own parameters, as a run and a saved view both take them: an
 * object of text values by the parameters' names. Which names and values a report takes is checked
 * against its definition, by the engine.
 */
trait ReadsReportParameters
{
    /**
     * The rules of the parameters and of the column to group by.
     *
     * @param  bool  $groupMayBeCleared  Whether the group may be sent as null to clear it.
     * @return array<string, list<string>>
     */
    protected static function parameterRules(bool $groupMayBeCleared = false): array
    {
        return [
            'groupBy' => ['sometimes', ...($groupMayBeCleared ? ['nullable'] : []), 'string', 'regex:/^[a-z][A-Za-z0-9]{0,39}$/'],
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
}

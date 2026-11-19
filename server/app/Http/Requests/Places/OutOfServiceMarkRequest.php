<?php

declare(strict_types=1);

namespace App\Http\Requests\Places;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\OneLine;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of taking a tool or an area out of service (docs/design.md ACC-12, R598): the reason, which
 * a reader there shows to whoever scans.
 */
#[Describes('Why it is out of service, one line that whoever stands there reads. Sent again, it replaces the reason and keeps when the mark was made.', field: 'reason')]
#[Example(['reason' => 'Blade being replaced'])]
final class OutOfServiceMarkRequest extends ApiRequest
{
    /**
     * The field.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return ['reason' => ['required', 'string', 'min:1', 'max:'.PlaceFields::REASON_LENGTH, OneLine::PATTERN]];
    }

    /**
     * The reason given.
     */
    public function reason(): string
    {
        return (string) $this->validated('reason');
    }
}

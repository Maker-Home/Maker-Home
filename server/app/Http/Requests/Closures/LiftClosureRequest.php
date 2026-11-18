<?php

declare(strict_types=1);

namespace App\Http\Requests\Closures;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\MailingLists\MailingListFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of lifting a closure (docs/design.md EVT-27): the reopening announcement, which every member in
 * good standing or in grace is sent.
 */
#[Describes('The reopening announcement, in plain text, which every member in good standing or in grace is sent.', field: 'announcement')]
#[Example(['announcement' => 'The storm has passed and the space is open again.'])]
final class LiftClosureRequest extends ApiRequest
{
    /**
     * The field.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return ['announcement' => ['required', 'string', 'min:1', 'max:'.DeclareClosureRequest::ANNOUNCEMENT_MAX, MailingListFields::TEXT_PATTERN]];
    }

    /**
     * The reopening announcement.
     */
    public function announcement(): string
    {
        return (string) $this->validated('announcement');
    }
}

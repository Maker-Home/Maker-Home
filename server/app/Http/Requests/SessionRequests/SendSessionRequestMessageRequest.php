<?php

declare(strict_types=1);

namespace App\Http\Requests\SessionRequests;

use App\Http\Requests\ApiRequest;
use App\Models\SessionRequests\SessionRequestMessage;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of writing a message about a program suggestion (docs/design.md EVT-17, EVT-46): its words, as plain
 * text.
 */
#[Describes('What to say, as plain text, from 1 to 4,000 characters. It is sent as written: nothing in it is read as markup.', field: 'text')]
#[Example(['text' => 'Could the class use the small vacuum chamber?'])]
final class SendSessionRequestMessageRequest extends ApiRequest
{
    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'text' => ['required', 'string', 'min:1', 'max:'.SessionRequestMessage::MOST_CHARACTERS],
        ];
    }

    /**
     * What to say.
     */
    public function text(): string
    {
        return (string) $this->validated('text');
    }
}

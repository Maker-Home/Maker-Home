<?php

declare(strict_types=1);

namespace App\Http\Requests\People;

use App\Http\Requests\ApiRequest;
use App\Models\Notifications\AdminMessage;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of an admin's message to a person (docs/design.md ADM-2): its words, as plain text.
 */
#[Describes('What to say, as plain text, from 1 to 4,000 characters. It is sent as written: nothing in it is read as markup.', field: 'text')]
#[Example(['text' => 'Your locker is ready. Come by the front desk for the key.'])]
final class SendAdminMessageRequest extends ApiRequest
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
            'text' => ['required', 'string', 'min:1', 'max:'.AdminMessage::MOST_CHARACTERS],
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

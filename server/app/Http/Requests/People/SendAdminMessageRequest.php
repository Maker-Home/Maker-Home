<?php

declare(strict_types=1);

namespace App\Http\Requests\People;

use App\Enums\Notifications\AdminMessageSentAs;
use App\Http\Requests\ApiRequest;
use App\Models\Notifications\AdminMessage;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use Illuminate\Validation\Rule;

/**
 * The input of an admin's message to a person (docs/design.md ADM-2): its words, as plain text, and whom it is
 * sent as.
 */
#[Describes('What to say, as plain text, from 1 to 4,000 characters. It is sent as written: nothing in it is read as markup.', field: 'text')]
#[Describes('Whom it is sent as: `admin`, the writer by display name ("An admin" for an integration key), or `organization`, the organization\'s general sender in the words of the setting `adminMessageSenderName`. The setting `adminMessageSentAs` says which a form starts on.', field: 'sentAs')]
#[Example(['text' => 'Your locker is ready. Come by the front desk for the key.', 'sentAs' => 'organization'])]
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
            'sentAs' => ['required', Rule::enum(AdminMessageSentAs::class)],
        ];
    }

    /**
     * What to say.
     */
    public function text(): string
    {
        return (string) $this->validated('text');
    }

    /**
     * Whom it is sent as.
     */
    public function sentAs(): AdminMessageSentAs
    {
        return AdminMessageSentAs::from((string) $this->validated('sentAs'));
    }
}

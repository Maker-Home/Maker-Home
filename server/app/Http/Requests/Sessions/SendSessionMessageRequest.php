<?php

declare(strict_types=1);

namespace App\Http\Requests\Sessions;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\MailingLists\MailingListFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of Message the class (docs/design.md EVT-11): its subject and its message, which together fit a
 * registration's thread (EVT-46), where the message is written as the subject, a blank line and the message.
 */
#[Describes('The subject line, one line that is not blank.', field: 'subject')]
#[Describes('The message, plain text, sent as written.', field: 'body')]
#[Example(['subject' => 'Bring safety glasses on Saturday', 'body' => 'We start at ten sharp. Wear closed-toe shoes.'])]
final class SendSessionMessageRequest extends ApiRequest
{
    /** The longest subject line. */
    public const int SUBJECT_MAX = 200;

    /** The longest message, so the subject, a blank line and the message fit a thread's 4,000 characters. */
    public const int BODY_MAX = 3700;

    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'subject' => ['required', 'string', 'min:1', 'max:'.self::SUBJECT_MAX, MailingListFields::LINE_PATTERN],
            'body' => ['required', 'string', 'min:1', 'max:'.self::BODY_MAX, MailingListFields::TEXT_PATTERN],
        ];
    }

    /**
     * The subject.
     */
    public function subject(): string
    {
        return (string) $this->validated('subject');
    }

    /**
     * The message.
     */
    public function body(): string
    {
        return (string) $this->validated('body');
    }
}

<?php

declare(strict_types=1);

namespace App\Http\Requests\Recovery;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of writing a note on a case of a failed payment (docs/design.md PAY-26): what the admin writes,
 * and whether it records a personal contact with the payer.
 */
#[Describes('What the admin writes. The payer is not shown it.', field: 'words')]
#[Describes('Whether the note records a personal contact with the payer: a call, a message of the admin\'s own, a talk in person. The last contact is the newest note that records one.', field: 'contact')]
#[Example(['words' => 'Called the payer, who will pay on Friday.', 'contact' => true])]
final class AddRecoveryCaseNoteRequest extends ApiRequest
{
    /** The most characters a note holds. */
    public const int MOST_WORDS = 2000;

    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'words' => ['required', 'string', 'min:1', 'max:'.self::MOST_WORDS],
            'contact' => ['required', 'boolean:strict'],
        ];
    }

    /**
     * What the admin writes.
     */
    public function words(): string
    {
        return (string) $this->validated('words');
    }

    /**
     * Whether it records a contact.
     */
    public function contact(): bool
    {
        return $this->validated('contact') === true;
    }
}

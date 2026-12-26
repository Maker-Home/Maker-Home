<?php

declare(strict_types=1);

namespace App\Http\Requests\FrontendSignInLinks;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\NotARecord;
use App\Support\PublicId;

/**
 * The input of confirming an address for messages from the link a browser opened (SEC-14,
 * SEC-32): the id of the opening the page showed, as opening the link answered it, so the
 * press acts on that link and on no link opened in the browser since.
 */
#[Example(['openingId' => 'Zr2gY6nB'])]
#[Describes('The id of the opening the page that is pressed showed, as `openSignInLink` answered it. A press that names an opening the browser no longer holds, another link having been opened in it since, is refused `anotherLinkOpened` and changes nothing.', field: 'openingId')]
#[NotARecord('openingId', 'The id of a link\'s opening, a step that the link\'s own code reads, and no record.')]
final class ConfirmMessageAddressFromLinkRequest extends ApiRequest
{
    /**
     * The field.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return ['openingId' => ['required', 'string', 'regex:/^[0-9A-Za-z]{'.PublicId::LENGTH.'}$/']];
    }

    /**
     * The id of the opening pressed.
     */
    public function openingId(): string
    {
        return (string) $this->validated('openingId');
    }
}

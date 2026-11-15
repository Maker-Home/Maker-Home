<?php

declare(strict_types=1);

namespace App\Http\Requests\MailingLists;

use App\Support\Api\FormBodyRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\InQuery;
use App\Support\Contract\SecretInput;

/**
 * The input of a mail application's one-click unsubscribe (docs/design.md MSG-5; decision 47 of the plan):
 * the one form field the standard for it sends, and the secret of the link the message carried, in the
 * query of the address, which the web server's log never writes (LOG-3). The secret is a secret input, on
 * a public operation any mail application calls, one of the public operations that take a link's secret.
 */
#[InQuery('secret')]
#[SecretInput('secret')]
#[Describes('The secret of the link to manage subscriptions that the message carried, in the query of the address it named. A secret that does not work is refused, whatever the reason, and counted as a wrong guess against the caller\'s address.', field: 'secret')]
#[Describes('What a mail application sends for a one-click unsubscribe, always One-Click.', field: 'List-Unsubscribe')]
final class UnsubscribeOneClickRequest extends FormBodyRequest
{
    /**
     * The secret and the form's one field.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'secret' => ['required', 'string', 'min:1', 'max:200'],
            'List-Unsubscribe' => ['required', 'string', 'in:One-Click'],
        ];
    }

    /**
     * The secret.
     */
    public function secret(): string
    {
        return (string) $this->validated('secret');
    }
}

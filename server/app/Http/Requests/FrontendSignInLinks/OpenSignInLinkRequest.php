<?php

declare(strict_types=1);

namespace App\Http\Requests\FrontendSignInLinks;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\SecretInput;

/**
 * The input of opening a link that landed on a first-party frontend (SEC-20, SEC-32,
 * LOG-3): the link's secret, which the frontend took from the query of the address it landed at and
 * passes on in the body. Whether it is one of ours is the operation's answer, not the input's, so a
 * secret of any form is answered as a link that does not work.
 */
#[Example(['secret' => 's3cr3tL1nkV4lue0f43Ch4racters9zQ2mX7kP5wR8tB6nD1'])]
#[SecretInput('secret')]
#[Describes('The secret the link carried in the query field `secret` of the address it landed at.', field: 'secret')]
final class OpenSignInLinkRequest extends ApiRequest
{
    /**
     * The field.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return ['secret' => ['required', 'string', 'max:200']];
    }

    /**
     * The link's secret.
     */
    public function secret(): string
    {
        return (string) $this->validated('secret');
    }
}

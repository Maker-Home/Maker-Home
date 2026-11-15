<?php

declare(strict_types=1);

namespace App\Http\Requests\FrontendClaims;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\SecretInput;

/**
 * The input of opening a claim's link on a first-party frontend (docs/design.md MIG-4, SEC-32, LOG-3):
 * the link's secret, which the frontend took from the query of the address it was opened at and passes on
 * in the body. Whether it is one of ours is the operation's answer, not the input's, so a secret of any
 * form is answered as a link that does not work.
 */
#[SecretInput('secret')]
#[Describes('The secret the link carried in the query field `secret` of its address.', field: 'secret')]
final class OpenClaimLinkRequest extends ApiRequest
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

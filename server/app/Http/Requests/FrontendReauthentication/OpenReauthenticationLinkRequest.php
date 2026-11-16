<?php

declare(strict_types=1);

namespace App\Http\Requests\FrontendReauthentication;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\SecretInput;

/**
 * The input of opening a reauthentication's emailed link on a first-party frontend (docs/design.md SEC-20,
 * SEC-59): the link's secret, as the frontend's landing page took it from the link's query.
 */
#[Describes('The secret of the link, as the link carried it in its query field `secret`.', field: 'secret')]
#[SecretInput('secret')]
#[Example(['secret' => 'aSecretOfTheLinkAsItArrivedInItsQueryField0'])]
final class OpenReauthenticationLinkRequest extends ApiRequest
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

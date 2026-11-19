<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Signing;

use App\ApiClient\ApiClient;

/**
 * The credential a page about one signature request calls with (docs/design.md AGR-6, SEC-32): the
 * client, made with the link's token or with no token, and the code's secret where it came from a code.
 */
final readonly class SigningCredential
{
    /**
     * @param  ApiClient  $api  The client whose calls carry the link's token, or none.
     * @param  ?string  $secret  The code's secret; null for a link, whose token is the credential.
     */
    public function __construct(
        public ApiClient $api,
        #[\SensitiveParameter] public ?string $secret,
    ) {}
}

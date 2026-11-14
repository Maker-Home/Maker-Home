<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\IntegrationKeys;

use App\Http\Resources\IntegrationKeys\IntegrationKey;
use App\Models\IntegrationKeys\IntegrationKey as IntegrationKeyRecord;
use App\Services\IntegrationKeys\KeyAnswers;
use App\Support\Api\Caller;
use Illuminate\Http\Request;

/**
 * Read one integration key (docs/design.md API-22, INT-14, PRM-8, SEC-28), revoked or not, with its
 * health, where it stands, who made it and its recent unusual uses.
 *
 * The key's text is never given: it is shown once, when the key is made or replaced. Whether it is
 * accepted now, whether it has outlived its maker and whether it reads personal data are worked out by
 * the server as it is read. Its maker is named whole, or not at all where the caller may not see the
 * maker's name.
 */
final readonly class ReadIntegrationKey
{
    /**
     * @param  KeyAnswers  $answers  The key's answer.
     */
    public function __construct(private KeyAnswers $answers) {}

    /**
     * The key.
     *
     * @param  Request  $request  The call, which carries the caller.
     * @param  IntegrationKeyRecord  $integrationKeyId  The key the path named.
     */
    public function __invoke(Request $request, IntegrationKeyRecord $integrationKeyId): IntegrationKey
    {
        return $this->answers->one($integrationKeyId, Caller::of($request));
    }
}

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

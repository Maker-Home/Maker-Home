<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\IntegrationKeys;

use App\Http\Resources\IntegrationKeys\IntegrationKey;
use App\Models\IntegrationKeys\IntegrationKey as IntegrationKeyRecord;
use App\Services\IntegrationKeys\KeyAnswers;
use App\Services\IntegrationKeys\KeyDemonstrations;
use App\Support\Api\Caller;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Take an integration key out of a demonstration (docs/design.md R576, D240): its access checks are
 * decided again from the next one. It gives a reader back to use, so it asks no fresh proof. A key in no
 * demonstration, or in one that has ended, is left as it is. A change is recorded as any change to a key
 * is. A key that is revoked or past its end is not changed: it is answered as not found.
 */
final readonly class ClearIntegrationKeyDemonstration
{
    /**
     * @param  KeyDemonstrations  $demonstrations  Clears it.
     * @param  KeyAnswers  $answers  The key's answer.
     */
    public function __construct(
        private KeyDemonstrations $demonstrations,
        private KeyAnswers $answers,
    ) {}

    /**
     * Clear it.
     *
     * @param  Request  $request  The call, which carries the caller.
     * @param  IntegrationKeyRecord  $integrationKeyId  The key the path named.
     * @return IntegrationKey|Refusal A refusal with code `notFound` for a key that is revoked or past its end.
     */
    public function __invoke(Request $request, IntegrationKeyRecord $integrationKeyId): IntegrationKey|Refusal
    {
        $key = $this->demonstrations->clear($integrationKeyId);
        if ($key instanceof Refusal) {
            return $key;
        }

        return $this->answers->one($key, Caller::of($request));
    }
}

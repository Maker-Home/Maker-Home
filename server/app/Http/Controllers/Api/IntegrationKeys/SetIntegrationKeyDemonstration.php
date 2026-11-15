<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\IntegrationKeys;

use App\Http\Requests\IntegrationKeys\SetIntegrationKeyDemonstrationRequest;
use App\Http\Resources\IntegrationKeys\IntegrationKey;
use App\Models\IntegrationKeys\IntegrationKey as IntegrationKeyRecord;
use App\Services\IntegrationKeys\KeyAnswers;
use App\Services\IntegrationKeys\KeyDemonstrations;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Put an integration key in a demonstration (docs/design.md R576, D240, SEC-59): a name the thing behind
 * the key plays by itself, and the moment it ends by itself, which replace any demonstration it was in.
 *
 * While it lasts, every access check from the key is refused, so it takes a reader out of use: it asks a
 * fresh proof. The server keeps the name and does not know what it stands for. The key reads it with
 * readCurrentIntegrationKey. A change is recorded as any change to a key is. A key that is revoked or
 * past its end is not changed: it is answered as not found.
 */
final readonly class SetIntegrationKeyDemonstration
{
    /**
     * @param  KeyDemonstrations  $demonstrations  Sets it.
     * @param  KeyAnswers  $answers  The key's answer.
     */
    public function __construct(
        private KeyDemonstrations $demonstrations,
        private KeyAnswers $answers,
    ) {}

    /**
     * Set it.
     *
     * @param  SetIntegrationKeyDemonstrationRequest  $request  Which demonstration, and its end.
     * @param  IntegrationKeyRecord  $integrationKeyId  The key the path named.
     * @return IntegrationKey|Refusal A refusal with code `notFound` for a key that is revoked or past its end.
     */
    public function __invoke(SetIntegrationKeyDemonstrationRequest $request, IntegrationKeyRecord $integrationKeyId): IntegrationKey|Refusal
    {
        $key = $this->demonstrations->set($integrationKeyId, $request->name(), $request->endsAt());
        if ($key instanceof Refusal) {
            return $key;
        }

        return $this->answers->one($key, Caller::of($request));
    }
}

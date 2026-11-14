<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\IntegrationKeys;

use App\Http\Requests\IntegrationKeys\SetIntegrationKeyScreenRequest;
use App\Http\Resources\IntegrationKeys\IntegrationKey;
use App\Models\IntegrationKeys\IntegrationKey as IntegrationKeyRecord;
use App\Services\IntegrationKeys\KeyAnswers;
use App\Services\IntegrationKeys\KeyScreens;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Set what an integration key's thing shows while it waits (docs/design.md API-22, INT-14, D38): the name
 * of a layout and its named lines, sent whole, which replace what was set; an empty layout with no lines
 * clears it, and the thing then shows its own words.
 *
 * It is for any key that has something to show. The key reads it with readCurrentIntegrationKey. The
 * words are an admin's, about the organization, and are shown to whoever stands near: nothing about a
 * person and nothing that is a credential belongs there. The server knows no layout and reads no line to
 * decide anything. A change is recorded as any change to a key is; the same words set again change
 * nothing. A revoked key is history and is not changed: it is answered as not found.
 */
final readonly class SetIntegrationKeyScreen
{
    /**
     * @param  KeyScreens  $screens  Sets what it shows.
     * @param  KeyAnswers  $answers  The key's answer.
     */
    public function __construct(
        private KeyScreens $screens,
        private KeyAnswers $answers,
    ) {}

    /**
     * Set it.
     *
     * @param  SetIntegrationKeyScreenRequest  $request  What it is to show.
     * @param  IntegrationKeyRecord  $integrationKeyId  The key the path named.
     * @return IntegrationKey|Refusal A refusal with code `notFound` for a revoked key.
     */
    public function __invoke(SetIntegrationKeyScreenRequest $request, IntegrationKeyRecord $integrationKeyId): IntegrationKey|Refusal
    {
        $key = $this->screens->set($integrationKeyId, $request->screen());
        if ($key instanceof Refusal) {
            return $key;
        }

        return $this->answers->one($key, Caller::of($request));
    }
}

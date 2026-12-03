<?php

declare(strict_types=1);

namespace App\Services\SignInPages;

use App\Enums\IntegrationKeys\IntegrationKeyType;
use App\Models\SignIn\Client;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Support\FirstParty\FrontendOrigin;

/**
 * The first-party frontend's home page (docs/design.md section 5, OPS-31): where Done on the recovery codes
 * of a first set-up leads when nothing kept leads on. The first-party frontend is the registered client a
 * live key holding the mark names (API-17); where more than one is so named, the earliest registered. Its
 * home is the origin of the first of its return addresses that has one ({@see FrontendOrigin}), with the
 * path `/`. Read each time, never stored.
 */
final readonly class FrontendHome
{
    /**
     * @param  IntegrationKeyService  $keys  The live frontend's keys.
     */
    public function __construct(private IntegrationKeyService $keys) {}

    /**
     * The frontend's home address, or null where no first-party frontend is registered yet.
     *
     * @return ?string As `https://host[:port]/`.
     */
    public function address(): ?string
    {
        $named = [];
        foreach ($this->keys->liveFrontendKeys() as $key) {
            if ($key->client_id !== null && IntegrationKeyType::marked($key->givenPermissions())) {
                $named[] = $key->client_id;
            }
        }
        if ($named === []) {
            return null;
        }
        $clients = Client::query()->where('revoked', false)->whereIn('public_id', array_unique($named))->orderBy('created_at')->orderBy('public_id')->get();
        foreach ($clients as $client) {
            foreach ($client->redirect_uris as $address) {
                $origin = FrontendOrigin::ofAddress($address);
                if ($origin !== null) {
                    return $origin->text().'/';
                }
            }
        }

        return null;
    }
}

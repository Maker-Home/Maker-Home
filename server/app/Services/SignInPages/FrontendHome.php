<?php

declare(strict_types=1);

namespace App\Services\SignInPages;

use App\Enums\IntegrationKeys\IntegrationKeyType;
use App\Models\SignIn\Client;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Support\FirstParty\FrontendOrigin;

/**
 * The first-party frontend on file, and its home page (docs/design.md section 5, API-13, OPS-31): where
 * Done on the recovery codes of a first set-up leads when nothing kept leads on, and where a link that no
 * first-party frontend caused lands. The first-party frontend is the registered client a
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
        $origin = $this->origin();

        return $origin === null ? null : $origin.'/';
    }

    /**
     * The first-party frontend's origin, or null where none is registered yet: what a link that no
     * frontend's call caused lands on ({@see LinkLandings}).
     *
     * @return ?string As `https://host[:port]`, with no path.
     */
    public function origin(): ?string
    {
        foreach ($this->clients() as $client) {
            foreach ($client->redirect_uris as $address) {
                $origin = FrontendOrigin::ofAddress($address);
                if ($origin !== null) {
                    return $origin->text();
                }
            }
        }

        return null;
    }

    /**
     * Whether an origin is still that of a first-party frontend: of a return address of a registered client
     * that a live key holding the mark names. An origin a call stated, kept until a worker sends a link, is
     * asked again here, since the key or the client may be gone by then.
     *
     * @param  string  $origin  The origin as text.
     */
    public function isFirstParty(string $origin): bool
    {
        $stated = FrontendOrigin::ofStated($origin);
        if ($stated === null) {
            return false;
        }
        foreach ($this->clients() as $client) {
            if ($stated->isOriginOfOneOf($client->redirect_uris)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The origin of a return address a client sent a browser to the sign-in pages with, while that client
     * is a first-party frontend and the address is exactly one it registered; null otherwise. What a link
     * asked on the pages lands on ({@see LinkLandings::sentFrom()}).
     *
     * @param  string  $clientId  The client's id, as the authorization address was given it.
     * @param  string  $returnAddress  The return address it was given.
     * @return ?string As `https://host[:port]`, with no path.
     */
    public function originOf(string $clientId, string $returnAddress): ?string
    {
        foreach ($this->clients() as $client) {
            if ($client->public_id === $clientId && in_array($returnAddress, $client->redirect_uris, true)) {
                return FrontendOrigin::ofAddress($returnAddress)?->text();
            }
        }

        return null;
    }

    /**
     * The registered clients a live key holding the mark names, earliest registered first.
     *
     * @return iterable<Client>
     */
    private function clients(): iterable
    {
        $named = [];
        foreach ($this->keys->liveFrontendKeys() as $key) {
            if ($key->client_id !== null && IntegrationKeyType::marked($key->givenPermissions())) {
                $named[] = $key->client_id;
            }
        }

        return $named === [] ? [] : Client::query()->where('revoked', false)->whereIn('public_id', array_unique($named))->orderBy('created_at')->orderBy('public_id')->get();
    }
}

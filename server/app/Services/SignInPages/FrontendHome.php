<?php

declare(strict_types=1);

namespace App\Services\SignInPages;

use App\Contracts\SignIn\FrontendOrigins;
use App\Enums\IntegrationKeys\IntegrationKeyType;
use App\Models\SignIn\Client;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\SignIn\ClientService;
use App\Support\FirstParty\FrontendOrigin;
use Carbon\CarbonImmutable;
use Psr\Clock\ClockInterface;

/**
 * The first-party frontend on file, and its home page (docs/design.md section 5, API-13, OPS-31): where
 * Done on the recovery codes of a first set-up leads when nothing kept leads on, and where a link that no
 * call caused lands. The first-party frontend is the registered client a live key holding the mark names
 * (API-17); where more than one is so named, the earliest registered. Its home is the origin of the first
 * of its return addresses that has one ({@see FrontendOrigin}), with the path `/`. The frontend whose
 * key a call came through is read here too: the origin the call stated, checked against that key's
 * client ({@see statedOriginThrough()}), or its home ({@see originThrough()}). Read each time, never
 * stored.
 */
final readonly class FrontendHome implements FrontendOrigins
{
    /**
     * @param  IntegrationKeyService  $keys  The live frontend's keys.
     * @param  ClientService  $clients  The registered client a key names.
     * @param  ClockInterface  $clock  The time now, when a key is asked whether it is live.
     */
    public function __construct(
        private IntegrationKeyService $keys,
        private ClientService $clients,
        private ClockInterface $clock,
    ) {}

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
            $origin = self::homeOf($client);
            if ($origin !== null) {
                return $origin;
            }
        }

        return null;
    }

    /**
     * The origin of the first-party frontend whose key a call came through, where the call stated none
     * that passed: the home of the registered client a live key holding the mark names, the origin of the
     * first of its return addresses that has one. Null for any other key: one revoked or run out, one
     * without the mark, or one whose client was removed ({@see LinkLandings}).
     *
     * @param  string  $keyId  The key's public id.
     * @return ?string As `https://host[:port]`, with no path.
     */
    public function originThrough(string $keyId): ?string
    {
        $client = $this->clientOfMarkedKey($keyId);

        return $client === null ? null : self::homeOf($client);
    }

    /**
     * The origin a call through a frontend's key stated for itself, while it is exactly the origin of one
     * of the return addresses of the registered client that live marked key names; null otherwise, so an
     * origin that fails is dropped and never trusted.
     *
     * @param  string  $keyId  The key's public id.
     * @param  string  $stated  What the call stated in `MH-Frontend-Origin`.
     * @return ?string As `https://host[:port]`, in canonical form.
     */
    #[\Override]
    public function statedOriginThrough(string $keyId, string $stated): ?string
    {
        $origin = FrontendOrigin::ofStated($stated);
        if ($origin === null) {
            return null;
        }
        $client = $this->clientOfMarkedKey($keyId);

        return $client !== null && $origin->isOriginOfOneOf($client->redirect_uris) ? $origin->text() : null;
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
     * The origin of the first of a client's return addresses that has one.
     *
     * @param  Client  $client  The client.
     * @return ?string As `https://host[:port]`, with no path.
     */
    private static function homeOf(Client $client): ?string
    {
        foreach ($client->redirect_uris as $address) {
            $origin = FrontendOrigin::ofAddress($address);
            if ($origin !== null) {
                return $origin->text();
            }
        }

        return null;
    }

    /**
     * The registered client a live key holding the mark names; null for any other key.
     *
     * @param  string  $keyId  The key's public id.
     */
    private function clientOfMarkedKey(string $keyId): ?Client
    {
        $key = $this->keys->find($keyId);
        if ($key === null || $key->client_id === null || ! $key->isLiveAt(CarbonImmutable::instance($this->clock->now())->utc())
            || $key->type() !== IntegrationKeyType::Frontend || ! IntegrationKeyType::marked($key->givenPermissions())) {
            return null;
        }

        return $this->clients->find($key->client_id);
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

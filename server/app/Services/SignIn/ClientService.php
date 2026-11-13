<?php

declare(strict_types=1);

namespace App\Services\SignIn;

use App\Contracts\NamedLock;
use App\Contracts\RandomSource;
use App\Models\SignIn\Client;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;
use App\Support\SignIn\RegisteredClientSecret;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The registered clients (docs/design.md API-14, API-17): the one place a client is registered, found,
 * changed and removed, and where the client personal tokens are issued through is kept.
 *
 * A client is confidential: its secret is made from the system's random source, shown once, and kept
 * as Laravel's hash of it, which Passport checks at the token address. Its return addresses are kept
 * exactly as given, and Passport compares them exactly. A removed client is revoked and kept, so the
 * tokens that name it keep a client to name, and Passport refuses it everywhere from then on.
 */
final readonly class ClientService
{
    /** How many random bytes a secret is made of. */
    private const int SECRET_BYTES = 32;

    /** The name of the client personal tokens are issued through. */
    private const string PERSONAL_ACCESS_NAME = 'Personal tokens';

    /** The lock that keeps two first personal tokens from making two such clients. */
    private const string PERSONAL_ACCESS_LOCK = 'signIn.personalAccessClient';

    /**
     * @param  ConnectionInterface  $database  The transaction every change runs in.
     * @param  RandomSource  $random  Makes each secret.
     * @param  CursorPager  $pager  Pages the list.
     * @param  NamedLock  $locks  The lock on the personal tokens' client.
     */
    public function __construct(
        private ConnectionInterface $database,
        private RandomSource $random,
        private CursorPager $pager,
        private NamedLock $locks,
    ) {}

    /**
     * Register a client.
     *
     * @param  string  $name  Its name.
     * @param  list<string>  $returnAddresses  The exact addresses it may send people back to.
     */
    public function register(string $name, array $returnAddresses): RegisteredClientSecret
    {
        return $this->database->transaction(function () use ($name, $returnAddresses): RegisteredClientSecret {
            $secret = $this->newSecret();
            $client = new Client;
            $client->forceFill([
                'name' => $name,
                'secret' => $secret,
                'provider' => null,
                'redirect_uris' => $returnAddresses,
                'grant_types' => Client::REGISTERED_GRANTS,
                'revoked' => false,
            ]);
            $client->save();

            return new RegisteredClientSecret($client, $secret);
        });
    }

    /**
     * A registered client that has not been removed, by its public id.
     *
     * @param  string  $publicId  The id as it arrived.
     */
    public function find(string $publicId): ?Client
    {
        $client = $this->registered()->where('public_id', $publicId)->first();

        return $client instanceof Client ? $client : null;
    }

    /**
     * One page of the registered clients, the newest first.
     *
     * Ordered by when each was made, then by its id, which makes the order total. The pager writes the
     * moment into the cursor to the microsecond, so the next page skips no client made in the same second
     * as the last one shown.
     *
     * @param  PageRequest  $page  The page asked for.
     * @return Page<Client>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(PageRequest $page): Page|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = $this->registered()->orderByDesc('created_at')->orderByDesc('public_id');

        /** @var Page<Client>|Refusal */
        return $this->pager->page($query, $page);
    }

    /**
     * Change a client's name, its return addresses, or both.
     *
     * @param  Client  $client  The client.
     * @param  ?string  $name  The new name; null leaves it.
     * @param  ?list<string>  $returnAddresses  The new addresses; null leaves them.
     */
    public function change(Client $client, ?string $name, ?array $returnAddresses): Client
    {
        return $this->database->transaction(static function () use ($client, $name, $returnAddresses): Client {
            if ($name !== null) {
                $client->name = $name;
            }
            if ($returnAddresses !== null) {
                $client->redirect_uris = $returnAddresses;
            }
            $client->save();

            return $client;
        });
    }

    /**
     * Remove a client: from now on it can send nobody to the sign-in pages, exchange no code and renew
     * no token, and no token issued to it is accepted.
     *
     * @param  Client  $client  The client.
     */
    public function remove(Client $client): void
    {
        $this->database->transaction(static function () use ($client): void {
            $client->revoked = true;
            $client->save();
        });
    }

    /**
     * The client personal tokens are issued through, made the first time one is needed. It is never
     * listed and nobody signs in through it.
     *
     * @throws \RuntimeException When its lock cannot be taken.
     */
    public function personalAccessClient(): Client
    {
        return $this->database->transaction(function (): Client {
            if (! $this->locks->takeForTransaction(self::PERSONAL_ACCESS_LOCK, 10.0)) {
                throw new \RuntimeException('The lock on the personal tokens\' client was not given in time.');
            }
            foreach (Client::query()->where('revoked', false)->orderBy('created_at')->get() as $client) {
                if ($client->hasGrantType(Client::PERSONAL_ACCESS_GRANT)) {
                    return $client;
                }
            }
            $client = new Client;
            $client->forceFill([
                'name' => self::PERSONAL_ACCESS_NAME,
                'secret' => $this->newSecret(),
                'provider' => null,
                'redirect_uris' => [],
                'grant_types' => [Client::PERSONAL_ACCESS_GRANT],
                'revoked' => false,
            ]);
            $client->save();

            return $client;
        });
    }

    /**
     * The clients a system admin registered and has not removed.
     *
     * @return Builder<Client>
     */
    private function registered(): Builder
    {
        return Client::query()->where('revoked', false)->where('grant_types', 'like', '%"authorization_code"%');
    }

    /**
     * A new secret: random bytes in URL-safe base 64, with no padding.
     */
    private function newSecret(): string
    {
        return rtrim(strtr(base64_encode($this->random->bytes(self::SECRET_BYTES)), '+/', '-_'), '=');
    }
}

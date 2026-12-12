<?php

declare(strict_types=1);

namespace App\Services\SignIn;

use App\Contracts\NamedLock;
use App\Contracts\RandomSource;
use App\Models\SignIn\Client;
use App\Services\AppData\AppDataService;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Support\Api\CursorPager;
use App\Support\Api\Neighbors;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Database\RuntimeEnvironment;
use App\Support\PublicId;
use App\Support\Refusal;
use App\Support\SignIn\RegisteredClientSecret;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The registered clients (docs/design.md API-14, API-17): the one place a client is registered, found,
 * changed and removed, and where the client personal tokens are issued through is kept.
 *
 * A client is confidential: its secret is made from the system's random source, shown once, and kept
 * as its fingerprint, which the token address compares ({@see FingerprintClientRepository}). Its
 * return addresses are kept exactly as given, and Passport compares them exactly. A removed client is revoked and kept, so the
 * tokens that name it keep a client to name, and Passport refuses it everywhere from then on. Removing
 * it also revokes, in the same transaction, every live first-party frontend's key that names it as the
 * client it serves, each on the keys' own audit path (API-17); the first-party step reads the client at
 * every call as well, so nothing passes in between. It removes what the client kept about people with it
 * (API-27).
 *
 * A development environment or a browser stage registers its frontend with an id and a secret it already
 * names ({@see registerKnown()}); that is refused in production, where an id and a secret come only from
 * the random source. Asked again for an id already registered, it gives that client the secret named
 * where it keeps another, as a client kept from before its secret was a fingerprint does.
 */
final readonly class ClientService
{
    /** How many random bytes a secret is made of. */
    private const int SECRET_BYTES = 32;

    /** The name of the client personal tokens are issued through. */
    private const string PERSONAL_ACCESS_NAME = 'Personal access tokens';

    /** The lock that keeps two first personal tokens from making two such clients. */
    private const string PERSONAL_ACCESS_LOCK = 'signIn.personalAccessClient';

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction every change runs in. Its default connection is asked at each call.
     * @param  RandomSource  $random  Makes each secret.
     * @param  CursorPager  $pager  Pages the list.
     * @param  NamedLock  $locks  The lock on the personal tokens' client.
     * @param  RuntimeEnvironment  $environment  Where this runs, for the one registration production refuses.
     * @param  IntegrationKeyService  $keys  Revokes the keys of a client removed.
     * @param  AppDataService  $appData  Removes what a client removed kept about people.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private RandomSource $random,
        private CursorPager $pager,
        private NamedLock $locks,
        private RuntimeEnvironment $environment,
        private IntegrationKeyService $keys,
        private AppDataService $appData,
    ) {}

    /**
     * Register a client.
     *
     * @param  string  $name  Its name.
     * @param  list<string>  $returnAddresses  The exact addresses it may send people back to.
     */
    public function register(string $name, array $returnAddresses): RegisteredClientSecret
    {
        return $this->connections->connection()->transaction(function () use ($name, $returnAddresses): RegisteredClientSecret {
            $secret = $this->newSecret();

            return new RegisteredClientSecret($this->saveRegistered(null, $secret, $name, $returnAddresses), $secret);
        });
    }

    /**
     * Register a client with an id and a secret that are given, as a development environment and a
     * browser stage register the frontend they start with those already in its environment. A live client
     * of that id is kept as it is, but for its secret, which it is given where it keeps another, and its
     * name and return addresses are left.
     *
     * @param  PublicId  $id  The client's id.
     * @param  string  $secret  Its secret, kept as its fingerprint.
     * @param  string  $name  Its name.
     * @param  list<string>  $returnAddresses  The exact addresses it may send people back to.
     *
     * @throws \LogicException In production, where every id and secret comes from the random source.
     */
    public function registerKnown(PublicId $id, #[\SensitiveParameter] string $secret, string $name, array $returnAddresses): RegisteredClientSecret
    {
        if ($this->environment->isProduction()) {
            throw new \LogicException('A client with a given id and secret is registered only in development and in a test run.');
        }

        return $this->connections->connection()->transaction(function () use ($id, $secret, $name, $returnAddresses): RegisteredClientSecret {
            $known = $this->find($id->value);
            if ($known === null) {
                return new RegisteredClientSecret($this->saveRegistered($id, $secret, $name, $returnAddresses), $secret);
            }
            if (! $known->secretMatches($secret)) {
                $known->secret = $secret;
                $known->save();
            }

            return new RegisteredClientSecret($known, $secret);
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
     * Whether a client of this public id was registered and then removed: its id stays taken.
     *
     * @param  string  $publicId  The id.
     */
    public function wasRemoved(string $publicId): bool
    {
        return Client::query()->where('public_id', $publicId)->where('revoked', true)->exists();
    }

    /**
     * A registered client that has not been removed, by its public id, its row held against a removal
     * until the current transaction ends: what a key made for the client reads, so that the key and a
     * removal of its client never both commit unseen by each other (API-17). Outside a transaction the
     * hold ends with the read.
     *
     * @param  string  $publicId  The id as it arrived.
     */
    public function findHeld(string $publicId): ?Client
    {
        $client = $this->registered()->where('public_id', $publicId)->sharedLock()->first();

        return $client instanceof Client ? $client : null;
    }

    /**
     * The registered clients that have not been removed and carry a name, in the order they were made.
     *
     * @param  string  $name  The name, exactly.
     * @return list<Client>
     */
    public function namedAs(string $name): array
    {
        return array_values($this->registered()->where('name', $name)->orderBy('created_at')->get()->all());
    }

    /**
     * One page of the registered clients, the newest first.
     *
     * Ordered by when each was made, then by its id, which makes the order total. The pager writes the
     * moment into the cursor to the microsecond, so the next page skips no client made in the same second
     * as the last one shown.
     *
     * @param  PageRequest  $page  The page asked for.
     * @return Page<Client>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(PageRequest $page): Page|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = $this->listQuery();

        /** @var Page<Client>|Refusal */
        return $this->pager->page($query, $page);
    }

    /**
     * A client's neighbors in the list, read from the same query as a page of it ({@see self::page()}): the
     * clients on either side of it, its place and the total.
     *
     * @param  Client  $client  The client, registered and not removed.
     * @return Neighbors<Client>
     */
    public function neighbors(Client $client): Neighbors
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = $this->listQuery();

        /** @var Neighbors<Client> */
        return $this->pager->neighbors($query, $client);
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
        return $this->connections->connection()->transaction(static function () use ($client, $name, $returnAddresses): Client {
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
     * no token, and no token issued to it is accepted; and every live key that names it as the client it
     * serves is revoked with it, and everything it kept about people is removed, in the same transaction
     * (API-27). The client's row is locked first, so a key being
     * made for it, which holds the row ({@see findHeld()}), commits before the keys are read and is
     * revoked with the others, and a key made after waits and finds the client gone. The caller has its
     * actor set.
     *
     * @param  Client  $client  The client.
     */
    public function remove(Client $client): void
    {
        $this->connections->connection()->transaction(function () use ($client): void {
            Client::query()->whereKey($client->getKey())->lockForUpdate()->first();
            $client->revoked = true;
            $client->save();
            foreach ($this->keys->liveKeysServing($client->public_id) as $key) {
                $this->keys->revoke($key);
            }
            $this->appData->removeAllOf($client);
        });
    }

    /**
     * The client personal tokens are issued through, made the first time one is needed. It is never
     * listed and nobody signs in through it. It is looked for first, so the one that is there is answered
     * with no lock; only making it takes the lock, and looks again once the lock is held, so two first
     * uses make one. A caller's transaction so holds no lock wider than its own records.
     *
     * @throws \RuntimeException When its lock cannot be taken.
     */
    public function personalAccessClient(): Client
    {
        $found = $this->foundPersonalAccessClient();
        if ($found !== null) {
            return $found;
        }

        return $this->connections->connection()->transaction(function (): Client {
            if (! $this->locks->acquireForTransaction(self::PERSONAL_ACCESS_LOCK, 10.0)) {
                throw new \RuntimeException('The lock on the personal tokens\' client was not given in time.');
            }
            $found = $this->foundPersonalAccessClient();
            if ($found !== null) {
                return $found;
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
     * The client personal tokens are issued through, where it was made; null before the first.
     */
    private function foundPersonalAccessClient(): ?Client
    {
        foreach (Client::query()->where('revoked', false)->orderBy('created_at')->get() as $client) {
            if ($client->hasGrantType(Client::PERSONAL_ACCESS_GRANT)) {
                return $client;
            }
        }

        return null;
    }

    /**
     * Save a new registered client, inside the caller's transaction.
     *
     * @param  ?PublicId  $id  Its id; null for one from the random source.
     * @param  string  $secret  Its secret, which the client keeps as its fingerprint.
     * @param  string  $name  Its name.
     * @param  list<string>  $returnAddresses  Its exact return addresses.
     */
    private function saveRegistered(?PublicId $id, #[\SensitiveParameter] string $secret, string $name, array $returnAddresses): Client
    {
        $client = new Client;
        if ($id !== null) {
            $client->forceFill(['public_id' => $id->value]);
        }
        $client->forceFill([
            'name' => $name,
            'secret' => $secret,
            'provider' => null,
            'redirect_uris' => $returnAddresses,
            'grant_types' => Client::REGISTERED_GRANTS,
            'revoked' => false,
        ]);
        $client->save();

        return $client;
    }

    /**
     * The registered clients that have not been removed, of some public ids.
     *
     * @param  list<string>  $publicIds  The ids.
     * @return array<string, Client> By the client's id; one removed or not registered is left out.
     */
    public function findMany(array $publicIds): array
    {
        if ($publicIds === []) {
            return [];
        }
        $found = [];
        foreach ($this->registered()->whereIn('public_id', $publicIds)->get() as $client) {
            $found[$client->public_id] = $client;
        }

        return $found;
    }

    /**
     * The ids of the registered clients that have not been removed, in the byte order of the ids, a page
     * at a time.
     *
     * @param  ?string  $after  The last id of the page before; null for the first page.
     * @param  int  $limit  The most to answer.
     * @return list<string>
     */
    public function registeredIds(?string $after, int $limit): array
    {
        $query = $this->registered()->orderByRaw('public_id collate "C"')->limit($limit);
        if ($after !== null) {
            $query->whereRaw('public_id collate "C" > ?', [$after]);
        }

        return array_values(array_map(strval(...), $query->pluck('public_id')->all()));
    }

    /**
     * The list of clients, as a page of it and a client's neighbors both read it: the registered clients that
     * have not been removed, the newest first, their public ids breaking a tie, which holds no null and makes
     * the order total.
     *
     * @return Builder<Client>
     */
    private function listQuery(): Builder
    {
        return $this->registered()->orderByDesc('created_at')->orderByDesc('public_id');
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

<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\IntegrationKeys\IntegrationKeyType;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Models\SignIn\Client;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\SignIn\ClientService;
use App\Support\Dev\DevelopmentSite;
use App\Support\IntegrationKeys\KeyText;
use App\Support\PublicId;
use App\Support\Refusal;
use App\Support\SignIn\FrontendReturnAddresses;

/**
 * The reference frontend as the server knows it, for a development environment and for the browser stage
 * (docs/design.md API-14, API-17): its registered client, with the id and the secret the frontend's own
 * environment names, and its integration key, with the text that environment names. Without both, a
 * person cannot sign in through the frontend, and the frontend's calls to the API are refused. The key
 * is a first-party frontend's (API-13, API-17): it holds the mark, `system.signIn.pass`, beside stating
 * the caller's address, and names that client as the one it serves, so the frontend may sign people in
 * on its own pages with no step by hand. Whoever reaches the development server may call those
 * operations with it, since its text is in the repository.
 *
 * The client is registered with the two addresses a frontend sends a browser back to on the server's
 * pages: its sign-in's return and, on the same host, its reauthentication's return (SEC-59,
 * {@see FrontendReturnAddresses}), as `mh client add --frontend-key` registers a real frontend.
 *
 * Built through the client service and the key service, each in the one way they take an id, a secret or
 * a text that is given, which production refuses. Asked again for a client or a key that is already
 * there, it leaves that one as it is, so loading the samples twice changes nothing, but for a return
 * address the client lacks, which is added through the client service, and for a client that keeps
 * another secret than the one named, as one kept before its secret was a fingerprint does, which is
 * given the one named. A client of that id that was removed, or a key of that short id that was revoked,
 * has run out, or no longer has the text named, is never made again, since its id is taken: the fixture
 * answers a refusal that says so and what a developer runs instead, and changes nothing.
 *
 * The development frontend returns to its name on this machine, and also to each address the development
 * site is reached by when one is configured and a sign-in can return to it, the first and a second
 * ({@see DevelopmentSite::signInAddresses()}, read from the server's own configuration), so a developer
 * can use any of them. A loopback address is never registered: the server's rule for a return address
 * refuses it.
 *
 * The development key is made by the sample admin ({@see SampleAdminFixture}), a system admin whose
 * starting role holds the mark, so it has not outlived its maker and is not reported as one that has. A
 * browser stage's key is made by a sample person of its own, so a stage holds no system admin it did not
 * ask for; it is reported once, in the stage's own log, as having outlived its maker. The development key
 * made before keys could carry the mark is revoked when the samples are loaded, since its text is known
 * to everyone and it could never pass on a sign-in; the frontend's container is given the new text.
 *
 * Beside it, another client that is not first-party ({@see otherClient()}): registered with a return
 * address of the caller's choosing and no key, so a spec can play a client that sends people to the
 * server's own sign-in pages and exchanges the code it is given with its own secret (API-8, API-14).
 *
 * The development values are the ones `compose.override.yml` gives the frontend's container, and a test
 * holds the two to each other. The caller sets who is acting, as with {@see PersonFixture}.
 */
final readonly class FrontendFixture
{
    /** The development frontend's client id, as `compose.override.yml` gives it. */
    public const string DEVELOPMENT_CLIENT_ID = 'developmentFrontClient';

    /** Its client secret: a development value, and no secret. */
    public const string DEVELOPMENT_CLIENT_SECRET = 'developmentFrontendClientSecretForDevelopmentOnly';

    /** Its integration key, which passes on sign-ins: a development value, and no secret. */
    public const string DEVELOPMENT_KEY = 'mhk_devFrontMark_theMarkedKeyForTheDevelopmentOne';

    /** The development frontend's key from before keys carried the mark, revoked where it still works. */
    public const string EARLIER_DEVELOPMENT_KEY = 'mhk_developFront_keyForTheDevelopmentFrontendOnly';

    /** The address the development frontend's sign-in comes back to, through the development web server. */
    public const string DEVELOPMENT_RETURN_ADDRESS = 'https://frontend.localhost:8191/signIn/return';

    /** The path on a frontend a reauthentication comes back to, on the host its sign-in comes back to. */
    public const string REAUTHENTICATION_RETURN_PATH = FrontendReturnAddresses::REAUTHENTICATION_PATH;

    /** The name the frontend's client and key are given. */
    private const string NAME = 'Reference frontend';

    /** The name another client is given. */
    private const string OTHER_CLIENT_NAME = 'Another client';

    /**
     * @param  ClientService  $clients  Registers the client.
     * @param  IntegrationKeyService  $keys  Makes the key.
     * @param  PersonFixture  $people  Makes the person a stage's key is recorded as made by.
     * @param  DevelopmentSite  $site  The addresses the development site is reached by.
     * @param  SampleAdminFixture  $sampleAdmin  The development key's maker.
     */
    public function __construct(
        private ClientService $clients,
        private IntegrationKeyService $keys,
        private PersonFixture $people,
        private DevelopmentSite $site,
        private SampleAdminFixture $sampleAdmin,
    ) {}

    /**
     * The development frontend, with the values its container is given, returning to its name on this
     * machine and to each address the development site is reached by, where a sign-in can return to one,
     * its key made by the sample admin; and the earlier development key revoked where it still works,
     * answered as `revoked`, which is null where nothing was revoked.
     *
     * @return array{client: Client, integrationKey: IntegrationKey, revoked: ?IntegrationKey}|Refusal
     *                                                                                                 A refusal with code `unknownReference`
     *                                                                                                 where its client was removed or its key
     *                                                                                                 can no longer be used, saying what to run.
     */
    public function development(): array|Refusal
    {
        $gone = $this->goneAlready(self::DEVELOPMENT_CLIENT_ID, self::DEVELOPMENT_KEY);
        if ($gone instanceof Refusal) {
            return $gone;
        }
        $made = $this->registered(
            self::DEVELOPMENT_CLIENT_ID, self::DEVELOPMENT_CLIENT_SECRET, self::DEVELOPMENT_KEY, self::DEVELOPMENT_RETURN_ADDRESS,
            array_map(DevelopmentSite::frontendReturnAddress(...), $this->site->signInAddresses()),
            $this->sampleAdmin->sampleAdmin(),
        );
        $earlier = $this->keys->liveKeyOf(self::EARLIER_DEVELOPMENT_KEY);
        if ($earlier === null || IntegrationKeyType::marked($earlier->givenPermissions())) {
            return [...$made, 'revoked' => null];
        }
        $this->keys->revoke($earlier);

        return [...$made, 'revoked' => $earlier];
    }

    /**
     * A frontend's client and key, with the values its environment names; each one already there is
     * left as it is.
     *
     * @param  string  $clientId  Its client id, a public id.
     * @param  string  $clientSecret  Its client secret.
     * @param  string  $frontendKey  Its integration key's text.
     * @param  string  $returnAddress  The exact address its sign-in comes back to; its reauthentication comes
     *                                 back to {@see self::REAUTHENTICATION_RETURN_PATH} on the same host.
     * @param  list<string>  $otherReturnAddresses  Other addresses its sign-in comes back to, each with its
     *                                              own host's reauthentication return.
     * @param  ?Person  $maker  Who a new key is recorded as made by; null for a sample person of its own.
     * @return array{client: Client, integrationKey: IntegrationKey}
     *
     * @throws \InvalidArgumentException When the id or the key's text is not of the shape the system gives,
     *                                   or the return address is not an absolute address.
     */
    public function registered(string $clientId, string $clientSecret, string $frontendKey, string $returnAddress, array $otherReturnAddresses = [], ?Person $maker = null): array
    {
        $id = PublicId::fromText($clientId);
        $text = KeyText::parse($frontendKey);
        if ($id instanceof Refusal || $text === null) {
            throw new \InvalidArgumentException('A frontend is registered with a client id the shape of a public id and a key the shape of a key.');
        }
        $returnAddresses = FrontendReturnAddresses::withReauthentications([$returnAddress, ...$otherReturnAddresses]);
        $client = $this->clients->registerKnown($id, $clientSecret, self::NAME, $returnAddresses)->client;
        $missing = array_values(array_diff($returnAddresses, $client->redirect_uris));
        if ($missing !== []) {
            $client = $this->clients->change($client, null, [...$client->redirect_uris, ...$missing]);
        }
        $key = $this->keys->liveKeyOf($frontendKey);
        if ($key === null) {
            $maker ??= $this->people->person(40, 'Sample Frontend Keeper');
            $key = $this->keys->makeKnown($text, self::NAME, [Permission::SystemCallerAddressState, Permission::SystemSignInPass], $maker->publicId(), $client->public_id)->key;
        }

        return ['client' => $client, 'integrationKey' => $key];
    }

    /**
     * A client that is not first-party, with one return address and no key: it signs people in only by
     * sending them to the server's own pages, and its secret is answered once, as registering it does.
     *
     * @param  string  $returnAddress  The exact address its sign-in comes back to.
     * @return array{client: Client, secret: string, returnAddress: string}
     */
    public function otherClient(string $returnAddress): array
    {
        $registered = $this->clients->register(self::OTHER_CLIENT_NAME, [$returnAddress]);

        return ['client' => $registered->client, 'secret' => $registered->secret, 'returnAddress' => $returnAddress];
    }

    /**
     * The address a frontend's reauthentication comes back to: the reauthentication's path on the host of its
     * sign-in's return address.
     *
     * @param  string  $returnAddress  The address its sign-in comes back to.
     *
     * @throws \InvalidArgumentException When it is not an absolute address.
     */
    public static function reauthenticationReturnAddress(string $returnAddress): string
    {
        return FrontendReturnAddresses::reauthentication($returnAddress);
    }

    /**
     * Why a frontend's client or key of these values cannot be made again, where one of them is already
     * there and can no longer be used: a client of that id that was removed, or a key of that short id that
     * was revoked, has run out or has another secret. Each keeps its id, so it is never made twice.
     *
     * @param  string  $clientId  The client's id.
     * @param  string  $frontendKey  The key's text.
     * @return ?Refusal A refusal with code `unknownReference`, saying what a developer runs instead; null
     *                  where both can be made or are there and usable.
     */
    public function goneAlready(string $clientId, string $frontendKey): ?Refusal
    {
        $shortId = KeyText::parse($frontendKey)?->shortId;
        if ($this->clients->wasRemoved($clientId)) {
            return new Refusal(
                RefusalCode::UnknownReference,
                "The frontend's client {$clientId} was removed, so it is not registered again under its id. Register a new client and key with mh client add --frontend-key --own-sign-in-pages, and put its client id, secret and key in compose.override.yml (MH_CLIENT_ID, MH_CLIENT_SECRET and MH_FRONTEND_KEY).",
                'A removed client keeps its id.',
            );
        }
        if ($shortId !== null && $this->keys->liveKeyOf($frontendKey) === null && $this->keys->withShortId($shortId) !== null) {
            return new Refusal(
                RefusalCode::UnknownReference,
                "The frontend's key {$shortId} was revoked, has run out or has another secret, so it is not made again under its short id. Make a new key with mh client add-key --client={$clientId} --for=<a system admin's id>, and put it in compose.override.yml as MH_FRONTEND_KEY.",
                'A key keeps its short id once made.',
            );
        }

        return null;
    }
}

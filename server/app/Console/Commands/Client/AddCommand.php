<?php

declare(strict_types=1);

namespace App\Console\Commands\Client;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Contracts\People\PersonRepository;
use App\Contracts\People\SuspensionRepository;
use App\Enums\Catalogue\Permission;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Services\Audit\CommandLineActors;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\IntegrationKeys\KeyGrantRules;
use App\Services\Permissions\RoleGrantReader;
use App\Services\SignIn\ClientService;
use App\Support\FirstParty\FrontendOrigin;
use App\Support\IntegrationKeys\MadeKey;
use App\Support\PublicId;
use App\Support\Refusal;
use App\Support\SignIn\FrontendReturnAddresses;
use App\Support\SignIn\RegisteredClientSecret;
use App\Support\SignIn\ReturnAddress;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\ConnectionInterface;

/**
 * Registers a client from the server itself (docs/design.md API-14, OPS-31, D185): how the first client
 * comes to exist, since a person's token is issued only through a registered client and so no operation
 * can register the first; and how a development client is made.
 *
 * It registers through the same service as registerClient, with the same rule for each return address
 * ({@see ReturnAddress}), and prints the client's id and its secret this once: the secret is kept only
 * as a hash. The write is made as the command line acting for the person named with `--for`, who must
 * be a system admin, one whose roles give `system.client.create`, and who is not suspended; the audit
 * trail records it as the command line's, on this host and account, for that person. The name and the
 * return addresses are asked for on a terminal when they are not given, and refused off one, and so is
 * `--for`.
 *
 * With `--frontend-key` it also makes the frontend's integration key for the client (API-17), which a
 * frontend needs for its first call and which otherwise only a signed-in system admin can make, through
 * a frontend: the key holds the one permission a frontend's key holds, stating the caller's address, is
 * made for the same person and is named as the client is. Whether that person may have it made is
 * {@see KeyGrantRules}' answer for a person named on the command line, the rules every key is made by.
 * Its text is printed once beside the client's id and secret. Whoever holds that key states callers'
 * addresses that the API believes, so before it asks or refuses anything the command names every live
 * frontend's key, whatever it is called. Where a registered client or a live frontend's key already has
 * the name, it asks on a terminal whether to make another, and off one refuses; and where a live
 * frontend's key has the name, it offers to revoke those keys in the same step (R250), as the recovery of
 * a lost server does with the lost host's key. The client, the key and any revoking are one transaction,
 * so none is left without the others, each written on the audit path as the command line's, for that
 * person (OPS-31). The transaction holds a named lock from the check of the name to the commit, and
 * makes nothing where what has the name changed since it was shown, so two runs at once never both pass
 * the check. The client is a frontend
 * then, so beside each return address given it is registered with the address its reauthentication comes back
 * to on the same host ({@see FrontendReturnAddresses}), as the sample data's frontend is, since a
 * reauthentication is refused for an address the client did not register. Without the option nothing but the
 * client is made.
 *
 * With `--own-sign-in-pages` beside `--frontend-key`, the key is a first-party frontend's (API-13): it
 * also holds `system.signIn.pass`, so the frontend may sign people in on its own pages and pass on what
 * they type, and it names the client registered in the same step as the one it serves. The person named
 * must hold the mark by their roles, as the starting system admin role does. A client on file is given
 * such a key by `mh client add-key` ({@see AddKeyCommand}).
 *
 *     mh client add --for=<person id> --name="Members' app" --return-address=https://app.example.org/signedIn
 *     mh client add --for=<person id>        Asks for the name and the return addresses
 *     mh client add --for=<person id> --name="Reference frontend" --return-address=https://frontend.example.org/signIn/return --frontend-key
 *     mh client add --for=<person id> --name="Reference frontend" --return-address=https://frontend.example.org/signIn/return --frontend-key --own-sign-in-pages
 */
#[Signature('mh:client:add
    {--name= : The client\'s name, as people will see it}
    {--return-address=* : An exact redirect URI it may send people back to; give it once for each}
    {--for= : The id of the system admin the client is registered for}
    {--frontend-key : Also create the frontend\'s API key for this client and print it once, and register its reauthentication\'s redirect URI beside each one given}
    {--own-sign-in-pages : With --frontend-key, let that key pass on what people type to sign in on the frontend\'s own pages, for this client alone}')]
#[Description('Register a client and print its id and its secret once, and with --frontend-key the frontend\'s key as well')]
final class AddCommand extends Command
{
    /** The longest name a client may have, as registerClient allows. */
    private const int NAME_MAX = 100;

    /** The most return addresses a client may have, as registerClient allows. */
    private const int RETURN_ADDRESSES_MAX = 20;

    /** The longest return address, as registerClient allows. */
    private const int RETURN_ADDRESS_MAX = 2000;

    /** The lock held from the check of a frontend's name to the commit. */
    private const string LOCK = 'client.add.frontendKey';

    /** How long a run waits for another run to let go of the lock, in seconds. */
    private const float LOCK_WAIT_SECONDS = 10.0;

    /** What revoking a frontend's key does, said before it is done and again after. */
    public const string REVOKED_STOPS = 'Every call made with a revoked key is refused from that moment, so a frontend still using one serves nothing until it is given the new key.';

    /**
     * Register the client and print its id and secret, and make and print the frontend's key when asked.
     *
     * @param  ClientService  $clients  Registers the client.
     * @param  IntegrationKeyService  $keys  Makes the frontend's key.
     * @param  ConnectionInterface  $database  The one transaction of the client and its key.
     * @param  PersonRepository  $people  Finds the person named.
     * @param  RoleGrantReader  $holdings  What that person's roles give.
     * @param  SuspensionRepository  $suspensions  Whether that person is suspended.
     * @param  KeyGrantRules  $rules  Whether that person may have the frontend's key made.
     * @param  ActorContext  $actors  Who is acting, set for the write.
     * @param  CommandLineActors  $commandLine  Makes the command line's actor.
     * @param  NamedLock  $locks  Holds the name from its check to the commit.
     */
    public function handle(ClientService $clients, IntegrationKeyService $keys, ConnectionInterface $database, PersonRepository $people, RoleGrantReader $holdings, SuspensionRepository $suspensions, KeyGrantRules $rules, ActorContext $actors, CommandLineActors $commandLine, NamedLock $locks): int
    {
        $forText = $this->given('for', 'Who is this client registered for? The id of a system admin');
        $forId = $forText === null ? null : PublicId::fromText($forText);
        if ($forId === null || $forId instanceof Refusal) {
            return $this->refuse('A client is registered for a system admin: give --for=<person id>.');
        }
        $person = $people->find($forId->value);
        if ($person === null || ! $holdings->of($person->id)->gives(Permission::SystemClientCreate)) {
            return $this->refuse('--for names nobody who may register a client: it must be a system admin.');
        }
        if ($suspensions->isSuspended($person)) {
            return $this->refuse('--for names a person who is suspended.');
        }
        $withKey = $this->option('frontend-key') === true;
        $ownPages = $this->option('own-sign-in-pages') === true;
        if ($ownPages && ! $withKey) {
            return $this->refuse('--own-sign-in-pages is about the frontend\'s key: give it with --frontend-key.');
        }
        $permissions = $ownPages ? [Permission::SystemCallerAddressState, Permission::SystemSignInPass] : [Permission::SystemCallerAddressState];
        $allowed = $withKey ? $rules->typeForNamedMaker($person, $permissions) : null;
        if ($allowed instanceof Refusal) {
            return $this->refuse('--for names nobody who may create a frontend\'s key: '.$allowed->message);
        }

        $name = $this->given('name', 'The client\'s name');
        if ($name === null || $name === '' || mb_strlen($name) > self::NAME_MAX) {
            return $this->refuse('A client has a name of 1 to '.self::NAME_MAX.' characters: give --name.');
        }
        $addresses = $this->returnAddresses();
        if ($addresses === [] || count($addresses) > self::RETURN_ADDRESSES_MAX) {
            return $this->refuse('A client has 1 to '.self::RETURN_ADDRESSES_MAX.' redirect URIs: give --return-address for each.');
        }
        foreach ($addresses as $address) {
            $refused = strlen($address) > self::RETURN_ADDRESS_MAX ? 'A redirect URI is at most '.self::RETURN_ADDRESS_MAX.' characters.' : ReturnAddress::refusal($address);
            if ($refused !== null) {
                return $this->refuse("{$address}: {$refused}");
            }
        }
        if ($ownPages && ! FrontendOrigin::anyIn($addresses)) {
            return $this->refuse('None of the redirect URIs is on a host a frontend can state as its own address, so a key that passes on sign-ins could never be used: give one on a plain host name.');
        }
        if ($withKey) {
            $addresses = FrontendReturnAddresses::withReauthentications($addresses);
            if (count($addresses) > self::RETURN_ADDRESSES_MAX) {
                return $this->refuse('A client has 1 to '.self::RETURN_ADDRESSES_MAX.' redirect URIs, its reauthentications\' among them: give fewer --return-address.');
            }
        }

        $seen = [];
        $revoking = false;
        if ($withKey) {
            $seen = $this->namedAs($name, $clients, $keys);
            $revoking = $this->mayMakeUnder($name, $seen, $keys);
            if ($revoking === null) {
                return $this->refuse('A client or a frontend\'s key of that name is there already.');
            }
        }

        /** @var ?array{0: RegisteredClientSecret, 1: ?MadeKey, 2: list<IntegrationKey>} $made */
        $made = $actors->actingAs($commandLine->forPerson($forId), fn (): ?array => $database->transaction(function () use ($withKey, $ownPages, $permissions, $locks, $name, $clients, $keys, $seen, $revoking, $addresses, $forId): ?array {
            $revoked = [];
            if ($withKey) {
                if (! $locks->acquireForTransaction(self::LOCK, self::LOCK_WAIT_SECONDS) || $this->namedAs($name, $clients, $keys) !== $seen) {
                    return null;
                }
                foreach ($revoking ? $keys->liveFrontendKeysNamed($name) : [] as $key) {
                    $keys->revoke($key);
                    $revoked[] = $key;
                }
            }

            $registered = $clients->register($name, $addresses);

            return [
                $registered,
                $withKey ? $keys->make($name, $permissions, null, null, $forId, $ownPages ? $registered->client->public_id : null) : null,
                $revoked,
            ];
        }));
        if ($made === null) {
            return $this->refuse('What has the name '.$name.' changed while this ran, or another run held it: run it again.');
        }
        [$registered, $frontendKey, $revoked] = $made;
        foreach ($revoked as $key) {
            $this->info("Revoked the frontend's key {$key->short_code}.");
        }
        if ($revoked !== []) {
            $this->warn(self::REVOKED_STOPS);
        }
        $this->info("Registered the client {$name}.");
        $this->line('Client id: '.$registered->client->public_id);
        $this->line('Client secret: '.$registered->secret);
        if ($frontendKey !== null) {
            $this->line('Frontend key: '.$frontendKey->text->text());
            if ($ownPages) {
                $this->line('The key passes on sign-ins: the frontend that holds it signs people in on its own pages, for this client alone.');
            }
            $this->line('The secret and the key are shown this once and kept only as hashes: keep them where the frontend runs.');

            return self::SUCCESS;
        }
        $this->line('The secret is shown this once and kept only as a hash: keep it where the client runs.');

        return self::SUCCESS;
    }

    /**
     * What has a name: the registered clients and the live frontend's keys that carry it, each by its id
     * as the command names it, in the order they were made.
     *
     * @param  string  $name  The name of the client and its key.
     * @param  ClientService  $clients  The registered clients.
     * @param  IntegrationKeyService  $keys  The keys.
     * @return list<string>
     */
    private function namedAs(string $name, ClientService $clients, IntegrationKeyService $keys): array
    {
        $named = [];
        foreach ($clients->namedAs($name) as $client) {
            $named[] = 'the client '.$client->public_id;
        }
        foreach ($keys->liveFrontendKeysNamed($name) as $key) {
            $named[] = 'the frontend\'s key '.$key->short_code;
        }

        return $named;
    }

    /**
     * Whether a frontend's key may be made under a name, having named every live frontend's key: yes where
     * nothing has the name, and otherwise only when a person at a terminal, shown what has it, says so.
     * Where a live frontend's key has the name, that person is also asked whether to revoke those keys in
     * the same step.
     *
     * @param  string  $name  The name of the client and its key.
     * @param  list<string>  $named  What has the name ({@see namedAs()}).
     * @param  IntegrationKeyService  $keys  The keys.
     * @return ?bool Whether to revoke the live frontend's keys of the name; null when nothing may be made.
     */
    private function mayMakeUnder(string $name, array $named, IntegrationKeyService $keys): ?bool
    {
        $others = [];
        foreach ($keys->liveFrontendKeys() as $key) {
            if ($key->name !== $name) {
                $others[] = "{$key->short_code} ({$key->name})";
            }
        }
        if ($others !== []) {
            $this->line('The active frontend keys under other names: '.implode(', ', $others).'. Revoke on the admin screens any no frontend uses now.');
        }
        if ($named === []) {
            return false;
        }
        $this->warn("{$name} is the name of ".implode(', ', $named).'. Whoever holds a frontend\'s key states the addresses of callers, and the API believes them.');
        if (! $this->input->isInteractive() || ! $this->confirm('Create another client and frontend\'s key of this name?', false)) {
            return null;
        }
        $sameName = $keys->liveFrontendKeysNamed($name);
        if ($sameName === []) {
            return false;
        }

        return $this->confirm('Revoke the frontend\'s keys of this name ('.implode(', ', array_map(static fn (IntegrationKey $key): string => $key->short_code, $sameName)).') in the same step? '.self::REVOKED_STOPS, false);
    }

    /**
     * An option's value, asked for on a terminal when it was not given.
     *
     * @param  string  $option  The option's name.
     * @param  string  $question  What to ask.
     * @return ?string Null when it was not given and cannot be asked for.
     */
    private function given(string $option, string $question): ?string
    {
        $value = $this->option($option);
        if (is_string($value) && $value !== '') {
            return $value;
        }
        if (! $this->input->isInteractive()) {
            return null;
        }
        $answer = $this->ask($question);

        return is_string($answer) ? trim($answer) : null;
    }

    /**
     * The return addresses given, or asked for on a terminal, separated by spaces, when none was given.
     *
     * @return list<string>
     */
    private function returnAddresses(): array
    {
        $addresses = [];
        foreach ($this->option('return-address') as $address) {
            if (is_string($address) && $address !== '') {
                $addresses[] = $address;
            }
        }
        if ($addresses === [] && $this->input->isInteractive()) {
            $answer = $this->ask('The exact addresses it may send people back to, separated by spaces');
            $addresses = is_string($answer) ? (preg_split('/\s+/', trim($answer), -1, PREG_SPLIT_NO_EMPTY) ?: []) : [];
        }

        return $addresses;
    }

    /**
     * Say why nothing was done.
     *
     * @param  string  $reason  Why.
     */
    private function refuse(string $reason): int
    {
        $this->error($reason.' Nothing was done.');

        return self::FAILURE;
    }
}

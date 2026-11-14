<?php

declare(strict_types=1);

namespace App\Console\Commands\Client;

use App\Contracts\ActorContext;
use App\Contracts\People\PersonRecords;
use App\Enums\Catalogue\Permission;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\SignIn\Client;
use App\Services\Audit\CommandLineActors;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\IntegrationKeys\KeyGrantRules;
use App\Services\SignIn\ClientService;
use App\Support\IntegrationKeys\MadeKey;
use App\Support\PublicId;
use App\Support\Refusal;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\ConnectionInterface;

/**
 * Makes a frontend's integration key for a client on file, from the server itself (docs/design.md
 * API-17, API-13, OPS-31): how a frontend registered before its key could pass on sign-ins is given one
 * that can, since a key's permissions and its client never change, and nobody can sign in on that
 * frontend to make one on a screen while its key cannot.
 *
 * With `--own-sign-in-pages` the key holds the mark of a first-party frontend, `system.signIn.pass`,
 * beside stating the caller's address, and names the client as the one it serves; without it, it is a
 * frontend's key with no mark, the shape `mh client add --frontend-key` makes. It is named as the client
 * is and made for the system admin named with `--for`, who must be allowed to make it by the rules every
 * key is made by ({@see KeyGrantRules}), for a person named on the command line: holding the
 * permission to make keys and each permission the key is given, the mark among them, and not suspended.
 * The client is one registered and not removed. Its text is printed once.
 *
 * The client's other frontend's keys, those that name it and those of its name that name no client, are
 * listed, and on a terminal the person is asked whether to revoke them in the same step; off one they are
 * left working, and the command says so. The new key and any revoking are one transaction, each written
 * on the audit path as the command line's, for that person (OPS-31). The client and `--for` are asked for
 * on a terminal when they are not given, and refused off one.
 *
 *     mh client add-key --client=<client id> --for=<person id> --own-sign-in-pages
 */
#[Signature('mh:client:add-key
    {--client= : The id of the registered client the key is for}
    {--for= : The id of the system admin the key is made for}
    {--own-sign-in-pages : Let the key pass on what people type to sign in on the frontend\'s own pages, for this client alone}')]
#[Description('Make a frontend\'s key for a client on file and print it once, offering to revoke the client\'s other frontend\'s keys')]
final class AddKeyCommand extends Command
{
    /**
     * Make the key and print it, revoking the client's other frontend's keys where the person says so.
     *
     * @param  ClientService  $clients  Finds the client.
     * @param  IntegrationKeyService  $keys  Makes the key and revokes the others.
     * @param  ConnectionInterface  $database  The one transaction of the key and the revoking.
     * @param  PersonRecords  $people  Finds the person named.
     * @param  KeyGrantRules  $rules  Whether that person may have the key made, and for this client.
     * @param  ActorContext  $actors  Who is acting, set for the write.
     * @param  CommandLineActors  $commandLine  Makes the command line's actor.
     */
    public function handle(ClientService $clients, IntegrationKeyService $keys, ConnectionInterface $database, PersonRecords $people, KeyGrantRules $rules, ActorContext $actors, CommandLineActors $commandLine): int
    {
        $forText = $this->given('for', 'Who is the key made for? The id of a system admin');
        $forId = $forText === null ? null : PublicId::fromText($forText);
        if ($forId === null || $forId instanceof Refusal) {
            return $this->refuse('A key is made for a system admin: give --for=<person id>.');
        }
        $person = $people->find($forId->value);
        if ($person === null) {
            return $this->refuse('--for names nobody on file.');
        }
        $clientText = $this->given('client', 'Which client is the key for? Its id');
        $client = $clientText === null ? null : $clients->find($clientText);
        if ($client === null) {
            return $this->refuse('--client names no client that is registered and not removed: give --client=<client id>.');
        }
        $ownPages = $this->option('own-sign-in-pages') === true;
        $permissions = $ownPages ? [Permission::SystemCallerAddressState, Permission::SystemSignInPass] : [Permission::SystemCallerAddressState];
        $allowed = $rules->kindForNamedMaker($person, $permissions, null);
        if ($allowed instanceof Refusal) {
            return $this->refuse('--for names nobody who may make this key: '.$allowed->message);
        }
        $clientId = $ownPages ? $client->public_id : null;
        $fits = $rules->clientFor($permissions, $clientId);
        if ($fits instanceof Refusal) {
            return $this->refuse($fits->message);
        }

        $others = $this->otherKeys($client, $keys);
        $revoking = $this->mayRevoke($others);

        /** @var array{0: MadeKey, 1: list<IntegrationKey>} $made */
        $made = $actors->actingAs($commandLine->forPerson($forId), static fn (): array => $database->transaction(static function () use ($keys, $client, $permissions, $forId, $clientId, $revoking, $others): array {
            $revoked = [];
            foreach ($revoking ? $others : [] as $key) {
                $keys->revoke($key);
                $revoked[] = $key;
            }

            return [$keys->make($client->name, $permissions, null, null, $forId, $clientId), $revoked];
        }));
        [$key, $revoked] = $made;
        foreach ($revoked as $gone) {
            $this->info("Revoked the frontend's key {$gone->short_code}.");
        }
        if ($revoked !== []) {
            $this->warn(AddCommand::REVOKED_STOPS);
        }
        if (! $revoking && $others !== []) {
            $this->line('Left working: '.self::named($others).'. Revoke on the admin screens any no frontend uses now.');
        }
        $this->info("Made a frontend's key for the client {$client->name}.");
        $this->line('Frontend key: '.$key->text->text());
        $this->line('The key is shown this once and kept only as a hash: keep it where the frontend runs, as its key.');
        if ($ownPages) {
            $this->line('The key passes on sign-ins: the frontend that holds it signs people in on its own pages, for this client alone.');
        }

        return self::SUCCESS;
    }

    /**
     * The client's other live frontend's keys, in the order they were made: those that name it as the
     * client they serve, and those of its name that name no client.
     *
     * @param  Client  $client  The client.
     * @param  IntegrationKeyService  $keys  The keys.
     * @return list<IntegrationKey>
     */
    private function otherKeys(Client $client, IntegrationKeyService $keys): array
    {
        $others = [];
        foreach ([...$keys->liveKeysServing($client->public_id), ...$keys->liveFrontendKeysNamed($client->name)] as $key) {
            if ($key->client_id === null || $key->client_id === $client->public_id) {
                $others[$key->id] = $key;
            }
        }
        ksort($others);

        return array_values($others);
    }

    /**
     * Whether to revoke the client's other frontend's keys in the same step: only when there are some and
     * a person at a terminal, shown which, says so.
     *
     * @param  list<IntegrationKey>  $others  The client's other live frontend's keys.
     */
    private function mayRevoke(array $others): bool
    {
        if ($others === []) {
            return false;
        }
        $this->line('The client\'s working frontend\'s keys: '.self::named($others).'. Whoever holds a frontend\'s key states the addresses of callers, and the API believes them.');
        if (! $this->input->isInteractive()) {
            return false;
        }

        return $this->confirm('Revoke them in the same step? '.AddCommand::REVOKED_STOPS, false);
    }

    /**
     * Keys as the command names them: by their short ids, each with its name.
     *
     * @param  list<IntegrationKey>  $keys  The keys.
     */
    private static function named(array $keys): string
    {
        return implode(', ', array_map(static fn (IntegrationKey $key): string => "{$key->short_code} ({$key->name})", $keys));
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

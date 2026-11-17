<?php

declare(strict_types=1);

namespace App\Console\Commands\Client;

use App\Contracts\ActorContext;
use App\Contracts\People\PersonRecords;
use App\Enums\Catalogue\Permission;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\Permissions\Role;
use App\Models\SignIn\Client;
use App\Services\Audit\CommandLineActors;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\IntegrationKeys\KeyGrantRules;
use App\Services\Permissions\RoleHoldings;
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
 * frontend to make one on a screen while its key cannot; and how a frontend whose key leaked is given a
 * new one.
 *
 * The key holds the mark of a first-party frontend, `system.signIn.pass`, beside stating the caller's
 * address, and names the client as the one it serves, since that is what a frontend's key is for. With
 * `--no-sign-in` it is a frontend's key with no mark that names no client, the shape
 * `mh client add --frontend-key` makes. `--own-sign-in-pages` asks for the mark in so many words and
 * changes nothing. The key is named as the client is and made for the person named with `--for`, who must
 * be allowed to make it by the rules every key is made by ({@see KeyGrantRules}), for a person named on
 * the command line: holding the permission to make keys and each permission the key is given, the mark
 * among them, and not suspended; or holding global admin with no limit, since the operator at this
 * terminal is the root of trust. Each role in use that carries global admin and not the mark is named, so
 * an operator learns that its holders make a key that signs people in only here. The client is one
 * registered and not removed, read again in the transaction that makes the key, which holds it against a
 * removal. Its text is printed once.
 *
 * Every other live frontend's key is named before anything is asked. On a terminal the person is asked,
 * one question each, whether to revoke the keys that name this client and whether to revoke the keys of
 * its name that name no client, which may belong to another frontend registered under the same name. A
 * key that signs people in is never offered for revoking while a key with no mark is made, so a frontend
 * is never left without a key that signs anyone in by a slip. Keys under other names, or serving another
 * client, are only named. Off a terminal every key is left working, and the command says so. The new key
 * and any revoking are one transaction, each written on the audit path as the command line's, for that
 * person (OPS-31). The client and `--for` are asked for on a terminal when they are not given, and
 * refused off one.
 *
 *     mh client add-key --client=<client id> --for=<person id>
 *     mh client add-key --client=<client id> --for=<person id> --no-sign-in
 */
#[Signature('mh:client:add-key
    {--client= : The id of the registered client the key is for}
    {--for= : The id of the system admin the key is created for}
    {--no-sign-in : Create a key that only states callers\' addresses and passes on no sign-in}
    {--own-sign-in-pages : Let the key pass on what people type to sign in on the frontend\'s own pages, for this client alone, as it does unless --no-sign-in is given}')]
#[Description('Create a frontend\'s key that signs people in for a client on file and print it once, offering to revoke the client\'s other frontend\'s keys')]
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
     * @param  RoleHoldings  $holdings  The roles in use, for those that carry global admin and not the mark.
     */
    public function handle(ClientService $clients, IntegrationKeyService $keys, ConnectionInterface $database, PersonRecords $people, KeyGrantRules $rules, ActorContext $actors, CommandLineActors $commandLine, RoleHoldings $holdings): int
    {
        $marked = $this->option('no-sign-in') !== true;
        if (! $marked && $this->option('own-sign-in-pages') === true) {
            return $this->refuse('--no-sign-in and --own-sign-in-pages ask for opposite keys: give one.');
        }
        $forText = $this->given('for', 'Who is the key created for? The id of a system admin');
        $forId = $forText === null ? null : PublicId::fromText($forText);
        if ($forId === null || $forId instanceof Refusal) {
            return $this->refuse('A key is created for a system admin: give --for=<person id>.');
        }
        $person = $people->find($forId->value);
        if ($person === null) {
            return $this->refuse('No person was found with the id --for names.');
        }
        $clientText = $this->given('client', 'Which client is the key for? Its id');
        $client = $clientText === null ? null : $clients->find($clientText);
        if ($client === null) {
            return $this->refuse('--client names no client that is registered and not removed: give --client=<client id>.');
        }
        $permissions = $marked ? [Permission::SystemCallerAddressState, Permission::SystemSignInPass] : [Permission::SystemCallerAddressState];
        $this->nameRolesWithoutTheMark($holdings);
        $allowed = $rules->typeForNamedMaker($person, $permissions, null);
        if ($allowed instanceof Refusal) {
            return $this->refuse('--for names nobody who may make this key: '.$allowed->message);
        }
        $clientId = $marked ? $client->public_id : null;
        $fits = $rules->clientFor($permissions, $clientId);
        if ($fits instanceof Refusal) {
            return $this->refuse($fits->message);
        }

        [$serving, $byName] = $this->otherKeys($client, $keys);
        $revoking = [
            ...($marked && $this->mayRevoke($serving, 'that name this client') ? $serving : []),
            ...($this->mayRevoke($byName, 'of its name that name no client, which may belong to another frontend registered under the same name') ? $byName : []),
        ];
        $revokingIds = array_map(static fn (IntegrationKey $key): int => $key->id, $revoking);
        $leftWorking = array_values(array_filter([...$serving, ...$byName], static fn (IntegrationKey $key): bool => ! in_array($key->id, $revokingIds, true)));

        /** @var array{0: MadeKey, 1: list<IntegrationKey>}|Refusal $made */
        $made = $actors->actingAs($commandLine->forPerson($forId), static fn (): array|Refusal => $database->transaction(static function () use ($keys, $rules, $client, $permissions, $forId, $clientId, $revoking): array|Refusal {
            $stillFits = $rules->clientFor($permissions, $clientId);
            if ($stillFits instanceof Refusal) {
                return $stillFits;
            }
            $revoked = [];
            foreach ($revoking as $key) {
                $keys->revoke($key);
                $revoked[] = $key;
            }

            return [$keys->make($client->name, $permissions, null, null, $forId, $clientId), $revoked];
        }));
        if ($made instanceof Refusal) {
            return $this->refuse($made->message);
        }
        [$key, $revoked] = $made;
        foreach ($revoked as $gone) {
            $this->info("Revoked the frontend's key {$gone->short_code}.");
        }
        if ($revoked !== []) {
            $this->warn(AddCommand::REVOKED_STOPS);
        }
        if ($leftWorking !== []) {
            $this->line('Left working: '.self::named($leftWorking).'. Revoke on the admin screens any no frontend uses now.');
        }
        $this->info("Made a frontend's key for the client {$client->name}.");
        $this->line('Frontend key: '.$key->text->text());
        $this->line('The key is shown this once and kept only as a hash: keep it where the frontend runs, as its key.');
        $this->line($marked
            ? 'The key passes on sign-ins: the frontend that holds it signs people in on its own pages, for this client alone.'
            : 'The key passes on no sign-in: nobody can sign in on the frontend that holds it.');

        return self::SUCCESS;
    }

    /**
     * The client's other live frontend's keys, each list in the order they were made: those that name it
     * as the client they serve, and those of its name that name no client. Every other live frontend's
     * key is named, and offered for nothing.
     *
     * @param  Client  $client  The client.
     * @param  IntegrationKeyService  $keys  The keys.
     * @return array{0: list<IntegrationKey>, 1: list<IntegrationKey>}
     */
    private function otherKeys(Client $client, IntegrationKeyService $keys): array
    {
        $serving = [];
        $byName = [];
        $elsewhere = [];
        foreach ($keys->liveFrontendKeys() as $key) {
            if ($key->client_id === $client->public_id) {
                $serving[] = $key;
            } elseif ($key->client_id === null && $key->name === $client->name) {
                $byName[] = $key;
            } else {
                $elsewhere[] = $key;
            }
        }
        if ($elsewhere !== []) {
            $this->line('The working frontend\'s keys of other clients or under other names, none of which is offered for revoking: '.self::named($elsewhere).'.');
        }

        return [$serving, $byName];
    }

    /**
     * Whether to revoke some of the client's other frontend's keys in the same step: only when there are
     * some and a person at a terminal, shown which, says so.
     *
     * @param  list<IntegrationKey>  $keys  The keys.
     * @param  string  $which  What they are, after "the working frontend's keys".
     */
    private function mayRevoke(array $keys, string $which): bool
    {
        if ($keys === []) {
            return false;
        }
        $this->line("The working frontend's keys {$which}: ".self::named($keys).'. Whoever holds a frontend\'s key states the addresses of callers, and the API believes them.');
        if (! $this->input->isInteractive()) {
            return false;
        }

        return $this->confirm('Revoke '.self::shortIds($keys).' in the same step? '.AddCommand::REVOKED_STOPS, false);
    }

    /**
     * Name each role in use that carries global admin and does not give the mark: its holders cannot make
     * a key that signs people in on a screen, and can here.
     *
     * @param  RoleHoldings  $holdings  The roles in use and what each gives.
     */
    private function nameRolesWithoutTheMark(RoleHoldings $holdings): void
    {
        foreach ($holdings->inUse()->orderBy('id')->get() as $role) {
            $gives = $holdings->gives($role);
            if (in_array(Permission::SystemGlobalAdmin, $gives, true) && ! in_array(Permission::SystemSignInPass, $gives, true)) {
                $this->warn("The role {$role->name} ({$role->public_id}) carries global admin and not system.signIn.pass: its holders can make a key that signs people in only here, at the server's command line.");
            }
        }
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
     * Keys by their short ids alone.
     *
     * @param  list<IntegrationKey>  $keys  The keys.
     */
    private static function shortIds(array $keys): string
    {
        return implode(', ', array_map(static fn (IntegrationKey $key): string => $key->short_code, $keys));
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

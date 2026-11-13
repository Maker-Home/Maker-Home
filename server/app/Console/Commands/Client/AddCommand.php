<?php

declare(strict_types=1);

namespace App\Console\Commands\Client;

use App\Contracts\ActorContext;
use App\Contracts\People\PersonRecords;
use App\Enums\Catalogue\Permission;
use App\Services\Audit\CommandLineActors;
use App\Services\Permissions\RoleHoldings;
use App\Services\SignIn\ClientService;
use App\Support\PublicId;
use App\Support\Refusal;
use App\Support\SignIn\RegisteredClientSecret;
use App\Support\SignIn\ReturnAddress;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Registers a client from the server itself (docs/design.md API-14, OPS-31, D185): how the first client
 * comes to exist, since a person's token is issued only through a registered client and so no operation
 * can register the first; and how a development client is made.
 *
 * It registers through the same service as registerClient, with the same rule for each return address
 * ({@see ReturnAddress}), and prints the client's id and its secret this once: the secret is kept only
 * as a hash. The write is made as the command line acting for the person named with `--for`, who must
 * be a system admin, one whose roles give `system.client.manage`; the audit trail records it as the
 * command line's, on this host and account, for that person. The name and the return addresses are
 * asked for on a terminal when they are not given, and refused off one, and so is `--for`.
 *
 *     mh client add --for=<person id> --name="Members' app" --return-address=https://app.example.org/signedIn
 *     mh client add --for=<person id>        Asks for the name and the return addresses
 */
#[Signature('mh:client:add
    {--name= : The client\'s name, as people will see it}
    {--return-address=* : An exact address it may send people back to; give it once for each}
    {--for= : The id of the system admin the client is registered for}')]
#[Description('Register a client and print its id and its secret once')]
final class AddCommand extends Command
{
    /** The longest name a client may have, as registerClient allows. */
    private const int NAME_MAX = 100;

    /** The most return addresses a client may have, as registerClient allows. */
    private const int RETURN_ADDRESSES_MAX = 20;

    /** The longest return address, as registerClient allows. */
    private const int RETURN_ADDRESS_MAX = 2000;

    /**
     * Register the client and print its id and secret.
     *
     * @param  ClientService  $clients  Registers the client.
     * @param  PersonRecords  $people  Finds the person named.
     * @param  RoleHoldings  $holdings  What that person's roles give.
     * @param  ActorContext  $actors  Who is acting, set for the write.
     * @param  CommandLineActors  $commandLine  Makes the command line's actor.
     */
    public function handle(ClientService $clients, PersonRecords $people, RoleHoldings $holdings, ActorContext $actors, CommandLineActors $commandLine): int
    {
        $forText = $this->given('for', 'Who is this client registered for? The id of a system admin');
        $forId = $forText === null ? null : PublicId::fromText($forText);
        if ($forId === null || $forId instanceof Refusal) {
            return $this->refuse('A client is registered for a system admin: give --for=<person id>.');
        }
        $person = $people->find($forId->value);
        if ($person === null || ! $holdings->of($person->id)->gives(Permission::SystemClientManage)) {
            return $this->refuse('--for names nobody who may register a client: it must be a system admin.');
        }

        $name = $this->given('name', 'The client\'s name');
        if ($name === null || $name === '' || mb_strlen($name) > self::NAME_MAX) {
            return $this->refuse('A client has a name of 1 to '.self::NAME_MAX.' characters: give --name.');
        }
        $addresses = $this->returnAddresses();
        if ($addresses === [] || count($addresses) > self::RETURN_ADDRESSES_MAX) {
            return $this->refuse('A client has 1 to '.self::RETURN_ADDRESSES_MAX.' return addresses: give --return-address for each.');
        }
        foreach ($addresses as $address) {
            $refused = strlen($address) > self::RETURN_ADDRESS_MAX ? 'A return address is at most '.self::RETURN_ADDRESS_MAX.' characters.' : ReturnAddress::refusal($address);
            if ($refused !== null) {
                return $this->refuse("{$address}: {$refused}");
            }
        }

        $registered = $actors->actingAs($commandLine->forPerson($forId), static fn (): RegisteredClientSecret => $clients->register($name, $addresses));
        $this->info("Registered the client {$name}.");
        $this->line('Client id: '.$registered->client->public_id);
        $this->line('Client secret: '.$registered->secret);
        $this->line('The secret is shown this once and kept only as a hash: keep it where the client runs.');

        return self::SUCCESS;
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

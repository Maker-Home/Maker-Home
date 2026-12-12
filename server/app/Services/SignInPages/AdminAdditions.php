<?php

declare(strict_types=1);

namespace App\Services\SignInPages;

use App\Contracts\ActorContext;
use App\Contracts\People\PersonRepository;
use App\Contracts\People\SignInAddressRepository;
use App\Contracts\Permissions\SystemAdmins;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\People\SignInAddressResult;
use App\Enums\SignInPages\LinkType;
use App\Models\People\Person;
use App\Services\Audit\CommandLineActors;
use App\Services\SecondFactor\SecondFactorService;
use App\Support\People\NewPerson;
use App\Support\PublicId;
use App\Support\PublicIdGenerator;
use App\Support\Refusal;
use App\Support\SignInPages\IssuedLink;
use App\Support\SignInPages\SignInPagesAddresses;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Adding a system admin from the server's command line (docs/design.md OPS-31, D144, SEC-61, API-13):
 * the first one, a new one, or one to restore access.
 *
 * It makes the person, with the address as their sign-in address, or names one on file; gives them a
 * role that carries the global admin permission through the permissions part; and makes a one-time
 * set-up link, with which they choose their password. The link lands on the first-party frontend on
 * file, and on the server's own page only while none is registered, as on a fresh install
 * ({@see LinkLandings}). All of it is one
 * transaction, written as the command line for a named person, so the audit trail records each entry
 * as the command line's, on its host and as its account, for that person.
 *
 * A person on file who has a second factor has it reset in the same transaction, through the second
 * factor part, recorded and told as any reset is: with every system admin locked out, the one who lost
 * theirs is restored by the set-up link, which lets them choose a password, sign in and set up a new
 * one (SEC-61). The command asks to confirm before, saying so.
 *
 * The person named is the one `--for` names, who must be on file. Only while nobody is a system admin
 * may it be left out: there is then nobody else to act for, and the writes are made for the admin being
 * added. A person made then is given, as their public id, the id the writes were made for, drawn before
 * anything is written, so the trail's first entry about them already names them.
 */
final readonly class AdminAdditions
{
    /**
     * @param  ConnectionResolverInterface  $connections  The one transaction. Its default connection is asked at each call.
     * @param  ActorContext  $actors  Sets the command line as acting.
     * @param  CommandLineActors  $commandLine  Makes that actor.
     * @param  PersonRepository  $people  Makes or finds the person.
     * @param  SignInAddressRepository  $signInAddresses  Gives a person made here their sign-in address.
     * @param  SystemAdmins  $systemAdmins  Gives the role.
     * @param  SystemAdminsOnFile  $systemAdminsOnFile  Whether anybody is a system admin.
     * @param  SignInLinks  $links  Makes the set-up link.
     * @param  PublicIdGenerator  $ids  Draws the id a first admin made here is given.
     * @param  Dispatcher  $events  Gives that id to the person as they are first saved.
     * @param  SecondFactorService  $secondFactors  Resets the second factor of a person on file.
     * @param  LinkLandings  $landings  Where the set-up link lands.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private ActorContext $actors,
        private CommandLineActors $commandLine,
        private PersonRepository $people,
        private SignInAddressRepository $signInAddresses,
        private SystemAdmins $systemAdmins,
        private SystemAdminsOnFile $systemAdminsOnFile,
        private SignInLinks $links,
        private PublicIdGenerator $ids,
        private Dispatcher $events,
        private SecondFactorService $secondFactors,
        private LinkLandings $landings,
    ) {}

    /**
     * Whether making a person on file a system admin resets their second factor: whether they have one.
     *
     * @param  Person  $person  The person.
     */
    public function resetsSecondFactorOf(Person $person): bool
    {
        return $this->secondFactors->isSetUp($person);
    }

    /**
     * Whether anybody is a system admin now, through a holding with no end.
     */
    public function anyExists(): bool
    {
        return $this->systemAdminsOnFile->anyExists();
    }

    /**
     * Make a new person a system admin.
     *
     * @param  string  $name  Their name.
     * @param  string  $address  Their sign-in address, which nobody signs in with.
     * @param  ?PublicId  $for  The person the change is made for; null for the first admin.
     * @return array{person: Person, link: IssuedLink, reset: false}|Refusal A refusal with code `invalidArgument` for an address
     *                                                                       that is not one, `signInOnRecord` for one somebody
     *                                                                       signs in with, and as {@see forWhom()} says.
     */
    public function addNew(string $name, string $address, ?PublicId $for): array|Refusal
    {
        if (filter_var($address, FILTER_VALIDATE_EMAIL) === false || trim($name) === '') {
            return new Refusal(RefusalCode::InvalidArgument, 'Give a name and an email address to sign in with.', 'The name is empty or the address is not an email address.');
        }
        if ($this->signInAddresses->isSignInAddressTaken($address)) {
            return new Refusal(RefusalCode::SignInOnRecord, 'Somebody signs in with that address already: name them with --person.', 'The address is a sign-in address already.');
        }
        $actingFor = $for ?? $this->ids->next();
        $refusal = $this->forWhom($for);
        if ($refusal !== null) {
            return $refusal;
        }
        $reserved = $for === null ? $actingFor : null;

        return $this->actors->actingAs($this->commandLine->forPerson($actingFor), fn (): array => $this->connections->connection()->transaction(function () use ($name, $address, $reserved): array {
            if ($reserved !== null) {
                $this->giveNextPersonTheId($reserved);
            }
            $person = $this->people->create(new NewPerson(legalName: $name, email: $address));
            if ($this->signInAddresses->changeOwnAddress($person, $address) !== SignInAddressResult::Changed) {
                throw new \LogicException('A new person is given a sign-in address nobody has.');
            }
            $this->systemAdmins->grant($person);

            return ['person' => $person, 'link' => $this->setUpLink($person), 'reset' => false];
        }));
    }

    /**
     * Make a person on file a system admin.
     *
     * @param  Person  $person  The person, who stands and has a sign-in address.
     * @param  ?PublicId  $for  The person the change is made for; null for the first admin, who is then
     *                          the person named.
     * @return array{person: Person, link: IssuedLink, reset: bool}|Refusal Whether their second factor
     *                                                                      was reset; a refusal with code
     *                                                                      `unknownReference` for a person
     *                                                                      with no sign-in address, and as
     *                                                                      {@see forWhom()} says.
     */
    public function addExisting(Person $person, ?PublicId $for): array|Refusal
    {
        if ($this->signInAddresses->findForPerson($person) === null) {
            return new Refusal(RefusalCode::UnknownReference, 'That person has no sign-in address: give them one first.', 'The person named has no sign-in address.');
        }
        $refusal = $this->forWhom($for);
        if ($refusal !== null) {
            return $refusal;
        }

        return $this->actors->actingAs($this->commandLine->forPerson($for ?? $person->publicId()), fn (): array => $this->connections->connection()->transaction(function () use ($person): array {
            $this->systemAdmins->grant($person);
            $reset = $this->secondFactors->resetFromCommandLine($person);

            return ['person' => $person, 'link' => $this->setUpLink($person), 'reset' => $reset];
        }));
    }

    /**
     * The person's one-time set-up link, its address on the landing {@see LinkLandings} gives: the
     * secret alone, in the same query field, on the frontend on file, or the server's own address while
     * none is registered.
     *
     * @param  Person  $person  The person.
     */
    private function setUpLink(Person $person): IssuedLink
    {
        $issued = $this->links->issue($person, LinkType::SetUp);

        return new IssuedLink($issued->link, SignInPagesAddresses::landedAt($issued->address, $this->landings->landing(null)));
    }

    /**
     * Whether the change may be made for the person named, or for nobody named.
     *
     * @param  ?PublicId  $for  The person named.
     * @return ?Refusal A refusal with code `unknownReference` when the person named is not on file, or
     *                  `invalidArgument` when nobody is named while somebody is a system admin.
     */
    private function forWhom(?PublicId $for): ?Refusal
    {
        if ($for === null) {
            return $this->anyExists()
                ? new Refusal(RefusalCode::InvalidArgument, 'There is a system admin already: name the person this is done for with --for.', 'Only the first system admin is added for nobody named.')
                : null;
        }

        return $this->people->find($for->value) === null
            ? new Refusal(RefusalCode::UnknownReference, 'No person was found with the id --for names.', 'The person named with --for is not on file.')
            : null;
    }

    /**
     * Give the next person first saved in this process the id drawn for them, which only a person with
     * no id yet takes, once: as it is saved, before the insert draws an id of its own.
     *
     * @param  PublicId  $id  The id.
     */
    private function giveNextPersonTheId(PublicId $id): void
    {
        $given = false;
        $this->events->listen('eloquent.saving: '.Person::class, static function (Person $person) use ($id, &$given): void {
            if (! $given && ! $person->exists && ($person->public_id ?? '') === '') {
                $person->public_id = $id->value;
                $given = true;
            }
        });
    }
}

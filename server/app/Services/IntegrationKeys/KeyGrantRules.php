<?php

declare(strict_types=1);

namespace App\Services\IntegrationKeys;

use App\Contracts\People\PersonRecords;
use App\Contracts\People\Suspensions;
use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\IntegrationKeys\IntegrationKeyType;
use App\Models\People\Person;
use App\Services\Permissions\RoleHoldings;
use App\Services\SignIn\ClientService;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\FirstParty\FrontendOrigin;
use App\Support\IntegrationKeys\KeyStanding;
use App\Support\Permissions\PersonHoldings;
use App\Support\Refusal;
use Closure;

/**
 * What a maker may give a new key (docs/design.md PRM-12, PRM-14, API-17, D127): the rules of making a
 * key, answered in one place before anything is written.
 *
 * In this order: the permissions fit a type (the frontend's permission, stating the caller's address,
 * is held alone or with the mark of a first-party frontend, `system.signIn.pass`, and the mark beside
 * nothing else); the maker holds each one for every record, by a live role, as the permission function
 * answers, so a key is never given more than its maker holds, the mark included; and a key that reads
 * personal data, which a key alone does of everyone, one given the global admin permission among them
 * ({@see KeyStanding::personalDataPermissions()}), is made only by a holder of the permission to export
 * personal data, and carries an end. No permission is for a person only (PRM-14): a maker may give a key
 * any permission a role gives that they hold. A permission no role gives, held only through a
 * relationship such as `own` or by being in good standing, is held by no maker for every record by a
 * role, so no key is given it (PRM-12).
 *
 * A key that holds the mark names the one registered client it serves, and no other key names one
 * (API-17, API-13): {@see clientFor()} is that rule, asked by whoever makes a key for a client on file,
 * after the rules of what the maker may give. A client is named by the public id it is registered under,
 * and one that is not registered, or was removed, is no client a key can serve.
 *
 * A key is made from the command line for a person named there ({@see typeForNamedMaker()}), who has no
 * caller and so no live powers to ask about: the same rules are answered from the roles the person holds
 * now, with the permission to make keys among them, and a suspended person may make none. There a person
 * who holds global admin with no limit may be named as the maker of a frontend's key, the mark among its
 * permissions, whatever their role's other permissions: the operator at the server's own terminal is the
 * root of trust, and a role edited to lose the mark must not leave an install that nobody can sign in to
 * ({@see KeyStanding::makerGives()}).
 *
 * Only a holding with no limit gives a permission to a key, on either path (PRM-5): a holding limited to
 * one type of record never gives the mark, nor stating callers' addresses, nor anything else.
 */
final readonly class KeyGrantRules
{
    /**
     * @param  PermissionAnswer  $permissions  What the maker holds for every record.
     * @param  RoleHoldings  $holdings  What a person named on the command line holds by their roles.
     * @param  Suspensions  $suspensions  Whether that person is suspended.
     * @param  ClientService  $clients  Whether a client a marked key names is registered.
     * @param  PersonRecords  $people  Finds the maker's person, whose roles give what a key may be given.
     */
    public function __construct(
        private PermissionAnswer $permissions,
        private RoleHoldings $holdings,
        private Suspensions $suspensions,
        private ClientService $clients,
        private PersonRecords $people,
    ) {}

    /**
     * The type of key the maker may make with these permissions, or the rule it breaks.
     *
     * @param  Caller  $maker  The person making it.
     * @param  list<Permission>  $given  What the key would be given, each once.
     * @param  ?\DateTimeImmutable  $expiresAt  When it would stop working.
     * @return IntegrationKeyType|Refusal A refusal with code `malformed` (permissions that fit no type),
     *                                    `permissionNotHeld`, `exportPermissionNeeded` or `endDateNeeded`.
     */
    public function typeOf(Caller $maker, array $given, ?\DateTimeImmutable $expiresAt): IntegrationKeyType|Refusal
    {
        // By the maker's roles and certifications, as the key's standing reads them for whether it has outlived its maker
        // ({@see KeyStanding::makerGives()}), and live: never by good standing or a relationship, which give a key nothing.
        $person = $maker->personId === null ? null : $this->people->find($maker->personId->value);
        $byRoles = $person === null ? PersonHoldings::none() : $this->holdings->of($person->id);

        return $this->rules(fn (Permission $permission): bool => $byRoles->gives($permission) && $this->permissions->holdsForEveryRecord($maker, $permission) === true, $given, $expiresAt);
    }

    /**
     * The type of key a person named on the command line may make with these permissions, or the rule it
     * breaks: the rules of {@see typeOf()}, answered from the roles the person holds now by holdings with
     * no limit, with the permission to make keys held as well; a suspended person holds nothing to give.
     * A person who holds global admin with no limit may make a frontend's key, marked or not, whatever
     * their role's other permissions.
     *
     * @param  Person  $maker  The person the key is made for.
     * @param  list<Permission>  $given  What the key would be given, each once.
     * @param  ?\DateTimeImmutable  $expiresAt  When it would stop working.
     * @return IntegrationKeyType|Refusal A refusal with code `permissionNotHeld` for a suspended person,
     *                                    `permissionMissing` for one whose roles do not give making keys,
     *                                    or any refusal of {@see typeOf()}.
     */
    public function typeForNamedMaker(Person $maker, array $given, ?\DateTimeImmutable $expiresAt): IntegrationKeyType|Refusal
    {
        if ($this->suspensions->isSuspended($maker)) {
            return new Refusal(
                RefusalCode::PermissionNotHeld,
                'A suspended person has no permissions to give an API key.',
                'The person named is suspended, and a suspended person gives a key nothing.',
            );
        }
        $holdings = $this->holdings->of($maker->id);
        $type = IntegrationKeyType::of($given);
        $frontendByGlobalAdmin = $type === IntegrationKeyType::Frontend && $holdings->gives(Permission::SystemGlobalAdmin);
        if (! $frontendByGlobalAdmin && ! $holdings->gives(Permission::SystemIntegrationKeyCreate)) {
            return new Refusal(
                RefusalCode::PermissionMissing,
                'Only a person who may create API keys can have one created for them.',
                'The person named does not hold system.integrationKey.create by their roles.',
                permission: Permission::SystemIntegrationKeyCreate,
            );
        }

        return $this->rules(static fn (Permission $permission): bool => $type !== null && KeyStanding::makerGives($holdings, $type, $permission), $given, $expiresAt);
    }

    /**
     * Whether a key given these permissions may name this client: a key that holds the mark of a
     * first-party frontend names a registered client that has not been removed, one of whose return
     * addresses has an origin the first-party step compares ({@see FrontendOrigin}), and any other key
     * names none (API-17, API-13). The client's row is held against a removal until the current
     * transaction ends ({@see ClientService::findHeld()}), so a caller asks this in the transaction that
     * makes the key.
     *
     * @param  list<Permission>  $given  What the key would be given, each once, fitting a type.
     * @param  ?string  $clientId  The public id of the client named; null for none.
     * @return true|Refusal A refusal with code `malformed` naming `clientId` for the mark with no client or
     *                      a client with no mark or a client none of whose return addresses a frontend
     *                      can state as its own address, or `unknownReference` for a client that is
     *                      not registered or was removed.
     */
    public function clientFor(array $given, ?string $clientId): true|Refusal
    {
        $marked = IntegrationKeyType::marked($given);
        if ($marked && $clientId === null) {
            return StandardRefusals::malformed(
                ['clientId' => 'A key that passes on sign-ins names the client it serves.'],
                'A key given system.signIn.pass names the one registered client it serves, in clientId (API-17).',
            );
        }
        if (! $marked && $clientId !== null) {
            return StandardRefusals::malformed(
                ['clientId' => 'Only a key that passes on sign-ins names a client.'],
                'clientId is sent only beside system.signIn.pass, the mark of a first-party frontend (API-17).',
            );
        }
        $client = $clientId === null ? null : $this->clients->findHeld($clientId);
        if ($clientId !== null && $client === null) {
            return new Refusal(
                RefusalCode::UnknownReference,
                'There is no registered client with that id.',
                'clientId names no client that is registered and not removed.',
                ['clientId' => 'No such client.'],
            );
        }
        if ($client !== null && ! FrontendOrigin::anyIn($client->redirect_uris)) {
            return StandardRefusals::malformed(
                ['clientId' => 'None of this client\'s redirect URIs is on a host a frontend can state as its own address: a host in brackets, with an underscore or in letters other than a to z is not. Register a redirect URI on a plain host name first.'],
                'A marked key names a client one of whose return addresses has an origin the first-party step compares (API-17, FrontendOrigin).',
            );
        }

        return true;
    }

    /**
     * The rules, in their order, with what the maker holds for every record asked of a function.
     *
     * @param  Closure(Permission): bool  $holds  Whether the maker holds a permission for every record.
     * @param  list<Permission>  $given  What the key would be given, each once.
     * @param  ?\DateTimeImmutable  $expiresAt  When it would stop working.
     */
    private function rules(Closure $holds, array $given, ?\DateTimeImmutable $expiresAt): IntegrationKeyType|Refusal
    {
        $type = IntegrationKeyType::of($given);
        if ($type === null) {
            return StandardRefusals::malformed(
                ['permissions' => 'A frontend\'s API key has the permission to state the caller\'s address, alone or with the permission to pass on sign-ins, and nothing else.'],
                'system.callerAddress.state is held alone or with system.signIn.pass, and system.signIn.pass only beside it (API-17, API-13).',
            );
        }
        foreach ($given as $permission) {
            if (! $holds($permission)) {
                return new Refusal(
                    RefusalCode::PermissionNotHeld,
                    'An API key cannot be given a permission you do not have.',
                    "The caller does not hold {$permission->value} for every record (PRM-12).",
                    ['permissions' => "You do not have {$permission->value}."],
                );
            }
        }
        if (! KeyStanding::readsPersonalData($given)) {
            return $type;
        }
        if (! $holds(Permission::ReportsReportRunExportPersonalData)) {
            return new Refusal(
                RefusalCode::ExportPermissionNeeded,
                'An API key that reads personal data needs the permission to export personal data.',
                'A key given a permission that reads personal data is made only by a holder of reports.reportRun.exportPersonalData (PRM-12).',
                ['permissions' => 'This needs the permission to export personal data.'],
            );
        }
        if ($expiresAt === null) {
            return new Refusal(
                RefusalCode::EndDateNeeded,
                'An API key that reads personal data needs an expiration date.',
                'A key given a permission that reads personal data carries expiresAt (PRM-12).',
                ['expiresAt' => 'An API key that reads personal data needs an expiration date.'],
            );
        }

        return $type;
    }
}

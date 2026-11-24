<?php

declare(strict_types=1);

namespace Tests\Support\Permissions\Holders;

use App\Contracts\ActorContext;
use App\Enums\Catalogue\HardwareType;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Models\Courses\Course;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\Api\Caller;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\HoldingLimit;
use App\Support\Permissions\RoleDefinition;
use App\Support\PublicId;
use App\Support\PublicIdGenerator;
use App\Support\Refusal;
use Database\Fixtures\CallerFixture;
use Database\Fixtures\PersonFixture;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\ConnectionInterface;
use Tests\Support\Api\ScriptedCallerIdentifier;
use Tests\Support\FakeActorContext;

/**
 * The one place that makes a caller of the table of holders, and gives a role, a certification, a key or
 * a token what it holds. Each caller is defined by who it is (a starting role by its starting key, a key of
 * a hardware preset, a token narrowed to an area), never by a permission of the code before the overhaul
 * but where a permission is read from the contract.
 *
 * Today a role and a certification hold levels and permissions apart, as the code stores them: this class
 * alone changes when levels are removed.
 *
 * Every caller is named to the run's caller identifier by a token of its own, which stands for a person's
 * session, a personal token or a key, so a call is identified as a real one is.
 */
final class HolderCallers
{
    /** The starting roles, by starting key, in the order of their columns; All permissions last. */
    public const array STARTING = ['boardMember', 'membership', 'treasurer', 'events', 'communications', 'frontDesk', 'systemAdmin'];

    /** The relationships, in the order of their columns. */
    public const array RELATIONSHIPS = ['own', 'payer', 'householdAdult', 'householdUnder18', 'guardian', 'child', 'queueRole', 'audience', 'scopeSubject', 'agreementManager', 'certificationSteward', 'instructor', 'courseInstructor', 'student'];

    /** The area scopes a personal token is narrowed to, in the order of their columns. */
    public const array SCOPES = ['membersRead', 'membersChange', 'moneyRead', 'moneyChange', 'eventsRead', 'eventsChange', 'certificationsRead', 'certificationsChange', 'accessRead', 'accessChange', 'messagesRead', 'messagesChange', 'reportsRead', 'reportsChange', 'systemRead', 'systemChange'];

    /** The limited holdings, by the type of record each is limited to. */
    public const array LIMITS = ['area', 'course', 'mailingList'];

    /** @var array<string, string> The token of each column made once, by column. */
    private array $tokens = [];

    /** @var array<int, string> The token of each person signed in as a relationship's caller, by person key. */
    private array $people = [];

    /** @var array<string, int> The holding that limits each limited column, by limit type: a role grant's key or a certification's. */
    private array $holdings = [];

    /** @var array<string, \Closure(): string> What makes a real token of each caller, by the token it is named by. */
    private array $real = [];

    /** The person who holds All permissions. */
    private ?Person $systemAdmin = null;

    /**
     * @param  Application  $app  The run's application.
     * @param  ScriptedCallerIdentifier  $identifier  The run's caller identifier.
     * @param  ConnectionInterface  $db  The run's database.
     */
    public function __construct(
        private readonly Application $app,
        private readonly ScriptedCallerIdentifier $identifier,
        private readonly ConnectionInterface $db,
    ) {}

    /**
     * The columns of the table, in order.
     *
     * @return list<string>
     */
    public static function columns(): array
    {
        return [
            ...self::STARTING,
            ...array_map(static fn (string $relationship): string => 'rel:'.$relationship, self::RELATIONSHIPS),
            'goodStanding', 'nobody', 'notLive',
            'reader', 'checkInTablet', 'wallDisplay',
            'key:listTools', 'certification:accessView',
            ...array_merge(...array_map(static fn (string $limit): array => ['limit:'.$limit.':in', 'limit:'.$limit.':out'], self::LIMITS)),
            ...array_merge(...array_map(static fn (string $scope): array => ['token:'.$scope.'+rolePowers', 'token:'.$scope], self::SCOPES)),
        ];
    }

    /**
     * Make every caller that is the same for every asker, before any call.
     *
     * @param  int  $goodStanding  A member in good standing who stands in no relationship to the subject, by key.
     * @param  \Closure(string, array<string, string>, ?array<string, mixed>): array<string, mixed>  $admin  Calls an operation by its id as All permissions and gives its answer.
     * @param  array<string, mixed>  $contract  The contract of the code run against, for the permission an operation asks.
     * @param  HolderWorld  $world  The world, told who stands in the relationships made here.
     */
    public function make(int $goodStanding, \Closure $admin, array $contract, HolderWorld $world): void
    {
        foreach (self::STARTING as $key) {
            $person = $this->freshPerson();
            $this->giveRole($person, $this->startingRole($key));
            $this->tokens[$key] = $this->signIn($person);
            if ($key === 'systemAdmin') {
                $this->systemAdmin = $person;
            }
        }
        $this->tokens['goodStanding'] = $this->personToken($goodStanding);
        $this->tokens['nobody'] = $this->signIn($this->freshPerson());
        $notLive = $this->freshPerson();
        $this->giveRole($notLive, $this->startingRole('boardMember'));
        $this->tokens['notLive'] = $this->signIn($notLive, TokenScope::Everything, false);

        foreach (['reader' => HardwareType::Reader, 'checkInTablet' => HardwareType::CheckInTablet, 'wallDisplay' => HardwareType::WallDisplay] as $column => $type) {
            $hardware = $admin('addHardware', [], ['name' => 'Holders '.$column, 'type' => $type->value]);
            $preset = array_map(static fn (Permission $permission): string => $permission->value, $type->permissions());
            $key = $admin('makeIntegrationKey', [], ['name' => 'Holders '.$column, 'permissions' => $preset === [] ? ['access.presence.view'] : $preset, 'hardwareId' => (string) $hardware['id'], 'expiresAt' => $this->keyEnds()]);
            $this->tokens[$column] = $this->acceptKey((string) $key['integrationKey']['id'], (string) $key['key']);
            $this->holdings['hardware:'.$column] = (int) $this->db->table('hardware')->where('public_id', (string) $hardware['id'])->value('id');
        }
        $key = $admin('makeIntegrationKey', [], ['name' => 'Holders one permission', 'permissions' => [$this->permissionOf($contract, 'listTools')], 'expiresAt' => $this->keyEnds()]);
        $this->tokens['key:listTools'] = $this->acceptKey((string) $key['integrationKey']['id'], (string) $key['key']);

        $certification = $admin('createCertification', [], ['name' => 'Holders access view']);
        $admin('setCertificationPermissions', ['certificationId' => (string) $certification['id']], ['levels' => $this->levels(['access' => 'view']), 'permissionsApart' => [], 'within' => 'everywhere']);
        $holder = $this->freshPerson();
        $admin('grantCertification', ['personId' => (string) $holder->public_id], ['certificationId' => (string) $certification['id'], 'note' => 'Holders']);
        $this->tokens['certification:accessView'] = $this->signIn($holder);

        $this->limited('area', $this->role(['access' => 'edit'], []), HoldingLimitType::Area, (string) $this->db->table('areas')->orderBy('name')->value('public_id'));
        $this->limited('mailingList', $this->holding($contract, [$this->permissionOf($contract, 'postAnnouncement')]), HoldingLimitType::MailingList, (string) $this->db->table('mailing_lists')->orderBy('name')->value('public_id'));
        $carrying = $admin('createCertification', [], ['name' => 'Holders within a course']);
        $this->holdings['course'] = (int) $this->db->table('certifications')->where('public_id', (string) $carrying['id'])->value('id');
        $course = (new Course)->newQuery()->orderBy('name')->firstOrFail();
        $named = $course->instructor_certification_id === null ? null : (int) $course->instructor_certification_id;
        // Only a course's instructor certification carries permissions within its course: the first course
        // names this one while its permissions are set, and each call names it on the course it is under.
        $this->name($course, $this->holdings['course']);
        $admin('setCertificationPermissions', ['certificationId' => (string) $carrying['id']], [...$this->held($contract, [$this->permissionOf($contract, 'listIdentityChecks'), $this->permissionOf($contract, 'recordIdentityCheck')]), 'within' => 'course']);
        $within = $this->freshPerson();
        $admin('grantCertification', ['personId' => (string) $within->public_id], ['certificationId' => (string) $carrying['id'], 'note' => 'Holders']);
        $this->name($course, $named);
        $this->tokens['limit:course:in'] = $this->tokens['limit:course:out'] = $this->signIn($within);

        foreach (self::SCOPES as $scope) {
            $this->tokens['token:'.$scope.'+rolePowers'] = $this->narrowedToken([TokenScope::from($scope), TokenScope::RolePowers]);
            $this->tokens['token:'.$scope] = $this->narrowedToken([TokenScope::from($scope)]);
        }

        $queueRole = $this->role([], []);
        $queue = (string) $this->db->table('queues')->orderBy('queue_key')->value('queue_key');
        $admin('changeQueue', ['queueKey' => $queue], ['roleIds' => [...array_map(static fn (object $row): string => (string) $row->public_id, $this->db->table('roles')->join('queue_roles', 'queue_roles.role_id', '=', 'roles.id')->join('queues', 'queues.id', '=', 'queue_roles.queue_id')->where('queues.queue_key', $queue)->get(['roles.public_id'])->all()), (string) $queueRole->public_id]]);
        $world->standIn('queueRole', [$this->holderOf($queueRole)]);
        $world->standIn('agreementManager', [$this->holderOf($this->holding($contract, [$this->permissionOf($contract, 'createAgreementDocument', 'members.agreement.manage')]))]);
        $world->standIn('certificationSteward', [$this->holderOf($this->holding($contract, ['certifications.certification.manage']))]);
        $world->standIn('audience', [$goodStanding]);
    }

    /**
     * The token of a column made once.
     *
     * @param  string  $column  The column.
     */
    public function tokenOf(string $column): string
    {
        return $this->tokens[$column];
    }

    /**
     * The token of a person signed in now as a caller, made the first time and kept: run outside any
     * transaction, since a sign-in is.
     *
     * @param  int  $key  The person's key.
     */
    public function personToken(int $key): string
    {
        if (! isset($this->people[$key])) {
            $person = (new Person)->newQuery()->whereKey($key)->sole();
            $this->people[$key] = $this->signIn($person);
        }

        return $this->people[$key];
    }

    /**
     * A real token of a caller named by a token of the run's own, made now, inside the call's transaction: a
     * person's browser signed in through a client of its own, a personal token of the same scopes, or a key
     * by its text.
     *
     * @param  string  $token  The token the caller is named by.
     *
     * @throws \LogicException When the caller has no real token.
     */
    public function realToken(string $token): string
    {
        return ($this->real[$token] ?? throw new \LogicException('The caller has no real token.'))();
    }

    /**
     * Point a limited column's holding at a record, inside the call's transaction, which is rolled back.
     *
     * @param  string  $limit  The type of limit: `area`, `course` or `mailingList`.
     * @param  string  $recordId  The record's public id.
     */
    public function limitTo(string $limit, string $recordId): void
    {
        if ($limit === 'course') {
            $this->name((new Course)->newQuery()->where('public_id', $recordId)->firstOrFail(), $this->holdings['course']);

            return;
        }
        $grant = (new RoleGrant)->newQuery()->whereKey($this->holdings[$limit])->firstOrFail();
        $grant->limit_record = $recordId;
        $this->acting(fn (): bool => $this->db->transaction(static fn (): bool => $grant->save()));
    }

    /**
     * The public id of the check-in tablet, which a call points at a class inside its transaction.
     */
    public function tabletId(): string
    {
        return (string) $this->db->table('hardware')->where('id', $this->holdings['hardware:checkInTablet'])->value('public_id');
    }

    /**
     * The permission an operation asks, read from the contract, or the one given where it asks none of
     * its own or is not in it.
     *
     * @param  array<string, mixed>  $contract  The contract.
     * @param  string  $operationId  The operation.
     * @param  ?string  $otherwise  The permission where it is not found.
     *
     * @throws \LogicException When the operation is not in the contract and nothing is given.
     */
    private function permissionOf(array $contract, string $operationId, ?string $otherwise = null): string
    {
        foreach ((array) $contract['paths'] as $item) {
            foreach ((array) $item as $operation) {
                if (is_array($operation) && ($operation['operationId'] ?? null) === $operationId && is_string($operation['x-permission'] ?? null) && $operation['x-permission'] !== 'public') {
                    return $operation['x-permission'];
                }
            }
        }

        return $otherwise ?? throw new \LogicException('No permission found for '.$operationId.'.');
    }

    /**
     * Name a certification as a course's instructors' certification, through its audited model.
     *
     * @param  Course  $course  The course.
     * @param  ?int  $certification  The certification's key, or null for none.
     */
    private function name(Course $course, ?int $certification): void
    {
        $course->instructor_certification_id = $certification;
        $this->acting(fn (): bool => $this->db->transaction(static fn (): bool => $course->save()));
    }

    /**
     * Give a fresh person a role held with a limit, and keep the holding to point it later.
     *
     * @param  string  $limit  The column's type of limit.
     * @param  Role  $role  The role.
     * @param  HoldingLimitType  $type  The type of record.
     * @param  string  $recordId  The record it is first limited to.
     *
     * @throws \LogicException When the holding is refused.
     */
    private function limited(string $limit, Role $role, HoldingLimitType $type, string $recordId): void
    {
        $person = $this->freshPerson();
        $grant = $this->acting(fn (): RoleGrant|Refusal => $this->app->make(RoleGrantService::class)->give($person, $role, null, ActedBy::system(), new HoldingLimit($type, $recordId)));
        if (! $grant instanceof RoleGrant) {
            throw new \LogicException('A limited holding was refused: '.$grant->devMessage);
        }
        $this->holdings[$limit] = (int) $grant->id;
        $this->tokens['limit:'.$limit.':in'] = $this->tokens['limit:'.$limit.':out'] = $this->signIn($person);
    }

    /**
     * A fresh person given a role, by key.
     *
     * @param  Role  $role  The role.
     */
    private function holderOf(Role $role): int
    {
        $person = $this->freshPerson();
        $this->giveRole($person, $role);
        $this->people[(int) $person->id] = $this->signIn($person);

        return (int) $person->id;
    }

    /**
     * A role of the run's own.
     *
     * @param  array<string, string>  $levels  Area to level; every other area at none.
     * @param  list<string>  $apart  Its permissions apart, by key.
     */
    private function role(array $levels, array $apart): Role
    {
        $all = [];
        foreach (AreaLevels::everywhere(Level::None)->all() as $area => $none) {
            $all[$area] = Level::from($levels[$area] ?? $none->value);
        }
        $name = 'Holders '.$this->app->make(PublicIdGenerator::class)->next()->value;

        return $this->acting(fn (): Role => $this->app->make(RoleService::class)->create(new RoleDefinition($name, new AreaLevels($all), array_map(static fn (string $key): Permission => Permission::from($key), $apart))));
    }

    /**
     * A role that holds permissions, as the code stores them today: a permission that sits at a level by
     * its area at that level, any other apart.
     *
     * @param  array<string, mixed>  $contract  The contract, whose catalogue says where each sits.
     * @param  list<string>  $keys  The permissions.
     */
    private function holding(array $contract, array $keys): Role
    {
        $held = $this->held($contract, $keys);

        return $this->role(array_filter($held['levels'], static fn (string $level): bool => $level !== 'none'), $held['permissionsApart']);
    }

    /**
     * The levels and the permissions apart that hold permissions, for a request's body.
     *
     * @param  array<string, mixed>  $contract  The contract, whose catalogue says where each sits.
     * @param  list<string>  $keys  The permissions.
     * @return array{levels: array<string, string>, permissionsApart: list<string>}
     */
    private function held(array $contract, array $keys): array
    {
        $order = ['none', 'view', 'edit', 'manage'];
        $levels = $this->levels([]);
        $apart = [];
        foreach ($keys as $key) {
            $row = (array) ($contract['x-catalogues']['permissions'][$key] ?? []);
            $level = (string) ($row['level'] ?? 'apart');
            if (in_array($level, $order, true) && isset($levels[(string) ($row['area'] ?? '')])) {
                $area = (string) $row['area'];
                $levels[$area] = $order[max(array_search($levels[$area], $order, true), array_search($level, $order, true))];
            } else {
                $apart[] = $key;
            }
        }

        return ['levels' => $levels, 'permissionsApart' => $apart];
    }

    /**
     * Every area's level for a request's body, at none where not given.
     *
     * @param  array<string, string>  $levels  Area to level.
     * @return array<string, string>
     */
    private function levels(array $levels): array
    {
        $all = [];
        foreach (array_keys(AreaLevels::everywhere(Level::None)->all()) as $area) {
            $all[$area] = $levels[$area] ?? 'none';
        }

        return $all;
    }

    /**
     * The starting role of a starting key.
     *
     * @param  string  $key  The starting key.
     */
    private function startingRole(string $key): Role
    {
        return (new Role)->newQuery()->where('starting_key', $key)->sole();
    }

    /**
     * Give a person a role, given by nobody.
     *
     * @param  Person  $person  The person.
     * @param  Role  $role  The role.
     *
     * @throws \LogicException When the holding is refused.
     */
    private function giveRole(Person $person, Role $role): void
    {
        $grant = $this->acting(fn (): RoleGrant|Refusal => $this->app->make(RoleGrantService::class)->give($person, $role, null, ActedBy::system()));
        if (! $grant instanceof RoleGrant) {
            throw new \LogicException('A role was refused: '.$grant->devMessage);
        }
    }

    /**
     * A personal token of the person who holds All permissions, narrowed to scopes.
     *
     * @param  list<TokenScope>  $scopes  The scopes.
     */
    private function narrowedToken(array $scopes): string
    {
        $person = $this->systemAdmin ?? throw new \LogicException('All permissions is made first.');
        $made = $this->acting(fn (): array => $this->fixture()->withPersonalToken($person, $scopes));

        $token = $this->accept(new Caller(CredentialType::PersonalToken, $person->publicId(), $made['session']->publicId(), $scopes));
        $this->real[$token] = fn (): string => $this->acting(fn (): array => $this->fixture()->withPersonalToken($person, $scopes))['token'];

        return $token;
    }

    /**
     * Sign a person in now, as a browser's session, and name them to the run's identifier by a new token.
     *
     * @param  Person  $person  The person.
     * @param  TokenScope  $scope  The session's scope.
     * @param  bool  $secondFactor  Whether a second factor is proven in it, so a role's powers are live.
     */
    private function signIn(Person $person, TokenScope $scope = TokenScope::Everything, bool $secondFactor = true): string
    {
        $token = $this->accept($this->acting(fn (): Caller => $this->fixture()->caller($person, $scope, $secondFactor)));
        $this->real[$token] = fn (): string => $this->acting(fn (): array => $this->fixture()->signedIn($person, $this->fixture()->client(), $secondFactor))['token'];

        return $token;
    }

    /**
     * Name a caller to the run's identifier by a new token.
     *
     * @param  Caller  $caller  The caller.
     */
    private function accept(Caller $caller): string
    {
        $token = 'holders-'.$this->app->make(PublicIdGenerator::class)->next()->value;
        $this->identifier->accept($token, $caller);

        return $token;
    }

    /**
     * When a key made here ends: in some months, since a key that reads personal data needs an end.
     */
    private function keyEnds(): string
    {
        return now()->addMonths(6)->toIso8601ZuluString();
    }

    /**
     * Name a key to the run's identifier by a new token.
     *
     * @param  string  $keyId  The key's public id.
     * @param  string  $text  The key's text, its real token.
     */
    private function acceptKey(string $keyId, #[\SensitiveParameter] string $text): string
    {
        $id = PublicId::fromText($keyId);
        if ($id instanceof Refusal) {
            throw new \LogicException('A key\'s id was refused: '.$id->devMessage);
        }

        $token = $this->accept(new Caller(CredentialType::IntegrationKey, integrationKeyId: $id));
        $this->real[$token] = static fn (): string => $text;

        return $token;
    }

    /**
     * A fresh person, of age, with no membership.
     */
    private function freshPerson(): Person
    {
        return $this->acting(fn (): Person => $this->app->make(PersonFixture::class)->person());
    }

    /**
     * The fixture that signs a person in.
     */
    private function fixture(): CallerFixture
    {
        return $this->app->make(CallerFixture::class);
    }

    /**
     * Run setup as a person acting, outside any request.
     *
     * @template TResult
     *
     * @param  \Closure(): TResult  $work  The setup.
     * @return TResult
     */
    private function acting(\Closure $work): mixed
    {
        return $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), $work);
    }
}

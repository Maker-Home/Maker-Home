<?php

declare(strict_types=1);

namespace App\Services\Contract;

use App\Enums\Access\AccessCredentialType;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\CountedBy;
use App\Enums\Catalogue\CredentialChange;
use App\Enums\Catalogue\HardwareLayout;
use App\Enums\Catalogue\HardwareType;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TaskListKey;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Hardware\HardwareLocationType;
use App\Enums\Integrations\ListedCapability;
use App\Enums\Permissions\BuiltInHolder;
use App\Support\Api\RefusalResponse;
use App\Support\Contract\ContractError;
use App\Support\Hardware\HardwareSetting;

/**
 * The catalogues as the contract carries them (API-10): the root block `x-catalogues`,
 * written from the catalogue enums, and how a field typed by one of those enums is written.
 *
 * A value's meaning is its case's doc comment, and a case with none stops the generator: no meaning is
 * written empty. The block says what each value means for the catalogues {@see self::EXPLAINED} lists, and
 * this class is the one that answers which those are; the schema of any other catalogue enum (the areas,
 * the verbs, what a limit is counted by, the hook names) says it value by value, as every other enum's
 * does. A field typed by an enum is a reference to a schema named for the enum; the catalogues of
 * permissions, rate limit classes and refusal codes are long and grow, so a field of one is text that
 * names the catalogue, and the catalogue lists the values.
 */
final readonly class CatalogueBlock
{
    /** The schema name of each catalogue enum whose name is not its class's. */
    private const array SCHEMA_NAMES = [
        Permission::class => 'permissionKey',
        TokenScope::class => 'scope',
        ListedCapability::class => 'capability',
    ];

    /** The catalogue each text-valued enum names. */
    private const array NAMED_CATALOGUES = [
        Permission::class => 'permissions',
        RateLimitClass::class => 'rateLimitClasses',
        RefusalCode::class => 'refusalCodes',
    ];

    /** The catalogues whose entries in the block say what each value means (a task list's as its `item`), each by its enum. */
    private const array EXPLAINED = [
        Relationship::class => 'relationships',
        BuiltInHolder::class => 'builtInHolders',
        RateLimitClass::class => 'rateLimitClasses',
        Reauthentication::class => 'reauthentication',
        CredentialChange::class => 'credentialChanges',
        TokenScope::class => 'scopes',
        VisibilityClass::class => 'visibilityClasses',
        TaskListKey::class => 'taskLists',
        RefusalCode::class => 'refusalCodes',
        HardwareType::class => 'hardwareTypes',
        HardwareLayout::class => 'hardwareLayouts',
    ];

    /** The pattern every permission key keeps. */
    private const string PERMISSION_PATTERN = '^[a-z][A-Za-z]*(\.[a-z][A-Za-z]*)+$';

    /** What a rate limit class's numbers are. */
    private const string LIMITS = 'settings';

    /**
     * @param  DeclaredTypes  $types  Reads each value's meaning.
     */
    public function __construct(private DeclaredTypes $types) {}

    /**
     * The name of the schema a field typed by an enum refers to.
     *
     * @param  class-string<\BackedEnum>  $enum  The enum.
     */
    public function schemaName(string $enum): string
    {
        return self::SCHEMA_NAMES[$enum] ?? lcfirst((new \ReflectionClass($enum))->getShortName());
    }

    /**
     * The schema of an enum's values.
     *
     * @param  class-string<\BackedEnum>  $enum  The enum.
     * @return array<string, mixed>
     */
    public function schemaOf(string $enum): array
    {
        $catalogue = self::NAMED_CATALOGUES[$enum] ?? null;
        if ($catalogue !== null) {
            $schema = ['type' => 'string'];
            if ($enum === Permission::class) {
                $schema['pattern'] = self::PERMISSION_PATTERN;
            }
            $schema['description'] = "A key from x-catalogues.{$catalogue}.";

            return $schema;
        }
        $values = array_map(static fn (\BackedEnum $case): int|string => $case->value, $enum::cases());

        return ['type' => is_int($values[0] ?? '') ? 'integer' : 'string', 'enum' => $values];
    }

    /**
     * Whether the block says what each value of an enum means, so the enum's schema need not.
     *
     * @param  class-string<\BackedEnum>  $enum  The enum.
     */
    public function explainsValues(string $enum): bool
    {
        return isset(self::EXPLAINED[$enum]);
    }

    /**
     * The catalogue whose keys an enum's values are, where the block holds one: named for its keys, or saying
     * what each means; null for an enum the block holds none of.
     *
     * @param  class-string<\BackedEnum>  $enum  The enum.
     */
    public function catalogueOf(string $enum): ?string
    {
        return self::NAMED_CATALOGUES[$enum] ?? self::EXPLAINED[$enum] ?? null;
    }

    /**
     * The root block `x-catalogues`, with the catalogues of the permissions as the operations declare them
     * ({@see PermissionCatalogue}) in their place.
     *
     * @param  array<string, mixed>  $permissions  The catalogues `permissions`, `permissionRows` and `verbs`.
     * @return array<string, mixed>
     *
     * @throws ContractError Naming every value of a catalogue it explains whose case has no doc comment.
     */
    public function block(array $permissions): array
    {
        $problems = [];
        $block = [];
        foreach ($this->catalogues($permissions) as $name => $build) {
            try {
                $block[$name] = $build();
            } catch (ContractError $error) {
                $problems = [...$problems, ...$error->problems];
            }
        }
        if ($problems !== []) {
            throw new ContractError($problems);
        }

        return $block;
    }

    /**
     * How each catalogue of the block is written, in the block's order.
     *
     * @param  array<string, mixed>  $permissions  The catalogues of the permissions, by name.
     * @return array<string, \Closure(): array<mixed>>
     */
    private function catalogues(array $permissions): array
    {
        $given = static fn (string $name): \Closure => static fn (): array => is_array($permissions[$name] ?? null) ? $permissions[$name] : [];

        return [
            'areas' => static function (): array {
                $areas = [];
                foreach (Area::cases() as $area) {
                    $areas[$area->value] = ['title' => $area->title()];
                }

                return $areas;
            },
            'relationships' => fn (): array => $this->each(Relationship::class, static fn (Relationship $relationship): array => [
                'title' => $relationship->title(),
                ...($relationship->onlyUnder18() ? ['onlyUnder18' => true] : []),
            ]),
            'builtInHolders' => fn (): array => $this->each(BuiltInHolder::class, static fn (BuiltInHolder $holder): array => ['title' => $holder->title()]),
            'permissions' => $given('permissions'),
            'permissionRows' => $given('permissionRows'),
            'verbs' => $given('verbs'),
            'rateLimitClasses' => fn (): array => $this->each(RateLimitClass::class, static fn (RateLimitClass $class): array => [
                'countedBy' => array_map(static fn (CountedBy $counted): string => $counted->value, $class->countedBy()),
                'limits' => self::LIMITS,
            ]),
            'reauthentication' => fn (): array => $this->meanings(Reauthentication::class),
            'credentialChanges' => fn (): array => $this->meanings(CredentialChange::class),
            'scopes' => fn (): array => $this->each(TokenScope::class, static fn (TokenScope $scope): array => [
                'carriesRoles' => $scope->carriesRoles(),
                'canReauthenticate' => $scope->canReauthenticate(),
                'reachesOthers' => $scope->isAuthorizedForOthers(),
                'issuedForOneRecord' => $scope->issuedForOneRecord(),
                // An entry of a personal token's choice: the area it is for, and whether it changes (API-18).
                ...($scope->area() !== null ? ['area' => $scope->area()->value] : []),
                ...($scope->changes() ? ['changes' => true] : []),
            ]),
            'visibilityClasses' => fn (): array => $this->each(VisibilityClass::class, static fn (VisibilityClass $class): array => [
                'seenBy' => [
                    'relationships' => array_map(static fn (Relationship $relationship): string => $relationship->value, $class->listVisibleThrough()),
                    'permission' => $class->getVisibilityPermission()->value,
                ],
            ]),
            'hooks' => fn (): array => $this->each(HookName::class, static fn (HookName $hook): array => ['area' => $hook->area()->value]),
            'taskLists' => $this->taskLists(...),
            'refusalCodes' => fn (): array => $this->each(RefusalCode::class, static fn (RefusalCode $code): array => [
                'status' => RefusalResponse::statusOf($code->type()),
            ]),
            'hardwareTypes' => fn (): array => $this->each(HardwareType::class, static fn (HardwareType $hardwareType): array => [
                'permissions' => array_map(static fn (Permission $permission): string => $permission->value, $hardwareType->permissions()),
                'locationTypes' => array_map(static fn (HardwareLocationType $type): string => $type->value, $hardwareType->locationTypes()),
                'layouts' => $hardwareType->layouts() === null ? null : array_map(static fn (HardwareLayout $layout): string => $layout->value, $hardwareType->layouts()),
                'preset' => $hardwareType->preset()->toCatalogue(),
                'takesReleases' => $hardwareType->releases() !== null,
                'hasLatch' => $hardwareType->hasLatch(),
                'credentialTypes' => array_map(static fn (AccessCredentialType $type): string => $type->value, $hardwareType->credentialTypes()),
                'plainHttp' => $hardwareType->plainHttp(),
                'keyDelivery' => $hardwareType->keyDelivery()->value,
                'settings' => array_map(static fn (HardwareSetting $setting): array => $setting->toCatalogue(), $hardwareType->settings()),
            ]),
            'hardwareLayouts' => fn (): array => $this->each(HardwareLayout::class, static fn (HardwareLayout $layout): array => [
                'permissions' => array_map(static fn (Permission $permission): string => $permission->value, $layout->permissions()),
            ]),
        ];
    }

    /**
     * The scopes a client may ask for at the authorization address, each with its meaning: the scopes of
     * the token's flow in the security schemes. The address reads the same method of the catalogue
     * ({@see TokenScope::grantedAtAuthorizationUrl()}), so the flow names what it grants and no more.
     *
     * @return array<string, string> The meaning, by scope.
     */
    public function scopeMeanings(): array
    {
        $meanings = [];
        foreach (TokenScope::cases() as $scope) {
            if ($scope->grantedAtAuthorizationUrl()) {
                $meanings[$scope->value] = $this->meaning(TokenScope::class, $scope);
            }
        }

        return $meanings;
    }

    /**
     * The task lists, each with the role it starts with, the visibility classes its items tell of the person
     * each is about (a caller who may not see all of them for that person is not given the task), and what
     * its tasks are.
     *
     * @return array<string, array<string, mixed>>
     */
    private function taskLists(): array
    {
        $taskLists = [];
        foreach (TaskListKey::cases() as $taskList) {
            $taskLists[$taskList->value] = [
                'startingRole' => $taskList->startingRole(),
                'tells' => array_map(static fn (VisibilityClass $class): string => $class->value, $taskList->tells()),
                'task' => $this->meaning(TaskListKey::class, $taskList),
            ];
        }

        return $taskLists;
    }

    /**
     * A catalogue whose entries are their meanings alone.
     *
     * @param  class-string<\BackedEnum>  $enum  The enum.
     * @return array<string, array<string, mixed>>
     */
    private function meanings(string $enum): array
    {
        return $this->each($enum, static fn (\BackedEnum $case): array => []);
    }

    /**
     * A catalogue: each case's facts, then its meaning where the block explains the catalogue's values.
     *
     * @template TCase of \BackedEnum
     *
     * @param  class-string<TCase>  $enum  The enum.
     * @param  \Closure(TCase): array<string, mixed>  $details  The facts of one case.
     * @return array<string, array<string, mixed>>
     *
     * @throws ContractError Naming every case with no doc comment.
     */
    private function each(string $enum, \Closure $details): array
    {
        $entries = [];
        $problems = [];
        foreach ($enum::cases() as $case) {
            $entry = $details($case);
            if ($this->explainsValues($enum)) {
                try {
                    $entry['meaning'] = $this->meaning($enum, $case);
                } catch (ContractError $error) {
                    $problems = [...$problems, ...$error->problems];
                }
            }
            $entries[(string) $case->value] = $entry;
        }
        if ($problems !== []) {
            throw new ContractError($problems);
        }

        return $entries;
    }

    /**
     * The meaning of one case: its doc comment.
     *
     * @param  class-string<\BackedEnum>  $enum  The enum.
     *
     * @throws ContractError When the case has no doc comment, so the meaning would be written empty.
     */
    public function meaning(string $enum, \BackedEnum $case): string
    {
        $meaning = $this->types->meaning(new \ReflectionEnumBackedCase($enum, $case->name));
        if ($meaning === null) {
            throw new ContractError(["{$enum}::{$case->name} has no doc comment, which says what its value means"]);
        }

        return $meaning;
    }
}

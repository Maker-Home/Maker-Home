<?php

declare(strict_types=1);

namespace App\Services\Contract;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\CountedBy;
use App\Enums\Catalogue\FreshProof;
use App\Enums\Catalogue\HoldingLimitKind;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\QueueKey;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Integrations\ListedCapability;
use App\Support\Api\RefusalResponse;

/**
 * The catalogues as the contract carries them (docs/design.md API-10): the root block `x-catalogues`,
 * written from the catalogue enums, and how a field typed by one of those enums is written.
 *
 * A value's meaning is its case's doc comment. A field typed by an enum is a reference to a schema named
 * for the enum; the catalogues of permissions, rate limit classes and refusal codes are long and grow, so
 * a field of one is text that names the catalogue, and the catalogue lists the values.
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

    /**
     * The permissions only a person may hold, never a key alone (PRM-12, PRM-14): signing in, a person's
     * own second factor and suspension, the powers over the system itself, and the acts that move money
     * or read many people at once (R189).
     */
    private const array PERSON_ONLY = [
        Permission::MembersPersonMergeWithSignIn,
        Permission::MembersPersonSuspend,
        Permission::MembersSignInOwn,
        Permission::MembersSignInAddressChangeForAnother,
        Permission::MembersSecondFactorReset,
        Permission::SystemGlobalAdmin,
        Permission::SystemClientManage,
        Permission::SystemIntegrationKeyManage,
        Permission::SystemProviderManage,
        Permission::SystemProviderChangeKeys,
        Permission::SystemWebhookSubscriptionManage,
        Permission::SystemJobSchedule,
        Permission::SystemAddressBlock,
        Permission::SystemSettingManage,
        Permission::SystemQueueWork,
        Permission::MembersDirectorySearch,
        Permission::MoneyCreditPayOut,
        Permission::MoneyPaymentRefund,
        Permission::MoneyTaxTableManage,
        Permission::MoneySwitchManage,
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
     * The root block `x-catalogues`.
     *
     * @return array<string, mixed>
     */
    public function block(): array
    {
        return [
            'areas' => array_map(static fn (Area $area): string => $area->value, Area::cases()),
            'relationships' => $this->each(Relationship::class, static fn (Relationship $relationship): array => $relationship->onlyUnder18() ? ['onlyUnder18' => true] : []),
            'permissions' => $this->permissions(),
            'rateLimitClasses' => $this->each(RateLimitClass::class, static fn (RateLimitClass $class): array => [
                'countedBy' => array_map(static fn (CountedBy $counted): string => $counted->value, $class->countedBy()),
                'limits' => self::LIMITS,
            ]),
            'freshProof' => $this->meanings(FreshProof::class),
            'scopes' => $this->each(TokenScope::class, static fn (TokenScope $scope): array => [
                'carriesRoles' => $scope->carriesRoles(),
                'canGiveFreshProof' => $scope->canGiveFreshProof(),
            ]),
            'visibilityClasses' => $this->each(VisibilityClass::class, static fn (VisibilityClass $class): array => [
                'seenBy' => [
                    'relationships' => array_map(static fn (Relationship $relationship): string => $relationship->value, $class->seenThrough()),
                    'permission' => $class->seenWith()->value,
                ],
            ]),
            'hooks' => $this->each(HookName::class, static fn (HookName $hook): array => ['area' => $hook->area()->value], false),
            'queues' => $this->queues(),
            'refusalCodes' => $this->each(RefusalCode::class, static fn (RefusalCode $code): array => [
                'status' => RefusalResponse::statusOf($code->kind()),
            ]),
        ];
    }

    /**
     * Whether only a person, and never a key alone, may hold a permission (PRM-12): the catalogue's
     * `personOnly`, and what keeps a key alone out of an operation's security. The permission enum does
     * not carry the fact, so it is declared here, once, in {@see self::PERSON_ONLY}.
     *
     * @param  Permission  $permission  The permission.
     */
    public function personOnly(Permission $permission): bool
    {
        return in_array($permission, self::PERSON_ONLY, true);
    }

    /**
     * The scopes a person's token may carry, each with its meaning: the scopes of the token's flow in the
     * security schemes, so they are always the catalogue's.
     *
     * @return array<string, string> The meaning, by scope.
     */
    public function scopeMeanings(): array
    {
        $meanings = [];
        foreach (TokenScope::cases() as $scope) {
            $meanings[$scope->value] = $this->meaningOf(TokenScope::class, $scope);
        }

        return $meanings;
    }

    /**
     * The permissions, each with its area, level and what else holds it, and its marks (R190).
     *
     * @return array<string, array<string, mixed>>
     */
    private function permissions(): array
    {
        return $this->each(Permission::class, function (Permission $permission): array {
            $entry = ['area' => $permission->area()->value, 'level' => $permission->level()->value ?? 'apart'];
            $relationships = array_map(static fn (Relationship $relationship): string => $relationship->value, $permission->relationships());
            if ($relationships !== []) {
                $entry['relationships'] = $relationships;
            }
            if ($this->personOnly($permission)) {
                $entry['personOnly'] = true;
            }
            if ($permission->readsPersonalData()) {
                $entry['readsPersonalData'] = true;
            }
            if ($permission->heldInGoodStanding()) {
                $entry['heldInGoodStanding'] = true;
            }
            $limits = array_map(static fn (HoldingLimitKind $kind): string => $kind->value, $permission->mayBeLimitedTo());
            if ($limits !== []) {
                $entry['mayBeLimitedTo'] = $limits;
            }

            return $entry;
        });
    }

    /**
     * The queues, each with the role it starts with and what its items are.
     *
     * @return array<string, array<string, mixed>>
     */
    private function queues(): array
    {
        $queues = [];
        foreach (QueueKey::cases() as $queue) {
            $queues[$queue->value] = ['startingRole' => $queue->startingRole(), 'item' => $this->meaningOf(QueueKey::class, $queue)];
        }

        return $queues;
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
     * A catalogue: each case's facts, then its meaning.
     *
     * @template TCase of \BackedEnum
     *
     * @param  class-string<TCase>  $enum  The enum.
     * @param  \Closure(TCase): array<string, mixed>  $facts  The facts of one case.
     * @param  bool  $withMeaning  Whether each entry carries its meaning.
     * @return array<string, array<string, mixed>>
     */
    private function each(string $enum, \Closure $facts, bool $withMeaning = true): array
    {
        $entries = [];
        foreach ($enum::cases() as $case) {
            $entry = $facts($case);
            if ($withMeaning) {
                $entry['meaning'] = $this->meaningOf($enum, $case);
            }
            $entries[(string) $case->value] = $entry;
        }

        return $entries;
    }

    /**
     * The meaning of one case: its doc comment.
     *
     * @param  class-string<\BackedEnum>  $enum  The enum.
     * @param  \BackedEnum  $case  The case.
     */
    private function meaningOf(string $enum, \BackedEnum $case): string
    {
        return $this->types->meaning(new \ReflectionEnumBackedCase($enum, $case->name)) ?? '';
    }
}

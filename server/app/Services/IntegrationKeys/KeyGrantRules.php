<?php

declare(strict_types=1);

namespace App\Services\IntegrationKeys;

use App\Contracts\People\Suspensions;
use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\IntegrationKeys\IntegrationKeyKind;
use App\Models\People\Person;
use App\Services\Contract\CatalogueBlock;
use App\Services\Permissions\RoleHoldings;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Closure;

/**
 * What a maker may give a new key (docs/design.md PRM-12, PRM-14, API-17, D127): the rules of making a
 * key, answered in one place before anything is written.
 *
 * In this order: the permissions fit a kind (the frontend's one permission is held alone); none is for
 * a person only, which no key may hold whoever makes it; the maker holds each one for every record, by a
 * live role, as the permission function answers, so a key is never given more than its maker holds; and
 * a key that reads personal data, which a key alone does of everyone, is made only by a holder of the
 * permission to export personal data, and carries an end.
 *
 * A key is made from the command line for a person named there ({@see kindForNamedMaker()}), who has no
 * caller and so no live powers to ask about: the same rules are answered from the roles the person holds
 * now, with the permission to make keys among them, and a suspended person may make none.
 */
final readonly class KeyGrantRules
{
    /**
     * @param  PermissionAnswer  $permissions  What the maker holds for every record.
     * @param  CatalogueBlock  $catalogue  Which permissions are for a person only.
     * @param  RoleHoldings  $holdings  What a person named on the command line holds by their roles.
     * @param  Suspensions  $suspensions  Whether that person is suspended.
     */
    public function __construct(
        private PermissionAnswer $permissions,
        private CatalogueBlock $catalogue,
        private RoleHoldings $holdings,
        private Suspensions $suspensions,
    ) {}

    /**
     * The kind of key the maker may make with these permissions, or the rule it breaks.
     *
     * @param  Caller  $maker  The person making it.
     * @param  list<Permission>  $given  What the key would be given, each once.
     * @param  ?\DateTimeImmutable  $endsAt  When it would stop working.
     * @return IntegrationKeyKind|Refusal A refusal with code `malformed` (the frontend's permission beside
     *                                    another), `personOnlyPermission`, `permissionNotHeld`,
     *                                    `exportPermissionNeeded` or `endDateNeeded`.
     */
    public function kindOf(Caller $maker, array $given, ?\DateTimeImmutable $endsAt): IntegrationKeyKind|Refusal
    {
        return $this->rules(fn (Permission $permission): bool => $this->permissions->holdsForEveryRecord($maker, $permission) === true, $given, $endsAt);
    }

    /**
     * The kind of key a person named on the command line may make with these permissions, or the rule it
     * breaks: the rules of {@see kindOf()}, answered from the roles the person holds now, with the
     * permission to make keys held as well; a suspended person holds nothing to give.
     *
     * @param  Person  $maker  The person the key is made for.
     * @param  list<Permission>  $given  What the key would be given, each once.
     * @param  ?\DateTimeImmutable  $endsAt  When it would stop working.
     * @return IntegrationKeyKind|Refusal A refusal with code `permissionNotHeld` for a suspended person,
     *                                    `permissionMissing` for one whose roles do not give making keys,
     *                                    or any refusal of {@see kindOf()}.
     */
    public function kindForNamedMaker(Person $maker, array $given, ?\DateTimeImmutable $endsAt): IntegrationKeyKind|Refusal
    {
        if ($this->suspensions->isSuspended($maker)) {
            return new Refusal(
                RefusalCode::PermissionNotHeld,
                'A suspended person holds nothing to give a key.',
                'The person named is suspended, and a key holds nothing while its maker is (R71).',
            );
        }
        $holdings = $this->holdings->of($maker->id);
        if (! $holdings->gives(Permission::SystemIntegrationKeyManage)) {
            return new Refusal(
                RefusalCode::PermissionMissing,
                'Only a person who may make keys can have one made for them.',
                'The person named does not hold system.integrationKey.manage by their roles.',
                permission: Permission::SystemIntegrationKeyManage,
            );
        }

        return $this->rules(static fn (Permission $permission): bool => $holdings->gives($permission), $given, $endsAt);
    }

    /**
     * The rules, in their order, with what the maker holds for every record asked of a function.
     *
     * @param  Closure(Permission): bool  $holds  Whether the maker holds a permission for every record.
     * @param  list<Permission>  $given  What the key would be given, each once.
     * @param  ?\DateTimeImmutable  $endsAt  When it would stop working.
     */
    private function rules(Closure $holds, array $given, ?\DateTimeImmutable $endsAt): IntegrationKeyKind|Refusal
    {
        $kind = IntegrationKeyKind::of($given);
        if ($kind === null) {
            return StandardRefusals::malformed(
                ['permissions' => 'A frontend\'s key holds stating the caller\'s address and nothing else.'],
                'system.callerAddress.state is the one permission of a frontend\'s key, and is never given beside another (API-17).',
            );
        }
        foreach ($given as $permission) {
            if ($this->catalogue->personOnly($permission)) {
                return new Refusal(
                    RefusalCode::PersonOnlyPermission,
                    'That permission is for a person only, and no key may hold it.',
                    "{$permission->value} is marked personOnly in the catalogue (PRM-14).",
                    ['permissions' => "{$permission->value} is for a person only."],
                );
            }
        }
        foreach ($given as $permission) {
            if (! $holds($permission)) {
                return new Refusal(
                    RefusalCode::PermissionNotHeld,
                    'A key cannot be given a permission you do not hold.',
                    "The caller does not hold {$permission->value} for every record (PRM-12).",
                    ['permissions' => "You do not hold {$permission->value}."],
                );
            }
        }
        if (array_filter($given, static fn (Permission $permission): bool => $permission->readsPersonalData()) === []) {
            return $kind;
        }
        if (! $holds(Permission::ReportsPersonalDataExport)) {
            return new Refusal(
                RefusalCode::ExportPermissionNeeded,
                'A key that reads personal data needs the permission to export personal data.',
                'A key given a permission that reads personal data is made only by a holder of reports.personalData.export (PRM-12).',
                ['permissions' => 'This needs the permission to export personal data.'],
            );
        }
        if ($endsAt === null) {
            return new Refusal(
                RefusalCode::EndDateNeeded,
                'A key that reads personal data needs an end date.',
                'A key given a permission that reads personal data carries endsAt (PRM-12).',
                ['endsAt' => 'A key that reads personal data needs an end date.'],
            );
        }

        return $kind;
    }
}

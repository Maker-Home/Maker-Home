<?php

declare(strict_types=1);

namespace Tests\Unit\Certifications;

use App\Contracts\Permissions\RoleGrants;
use App\Enums\Catalogue\Permission;
use App\Models\Certifications\Certification;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Services\Certifications\RequirementOverrides;
use App\Support\ActedBy;
use App\Support\Permissions\PermissionGrant;
use App\Support\Refusal;
use PHPUnit\Framework\TestCase;
use Tests\Support\Permissions\FixedKeyPermissions;

/**
 * Who may grant past the requirements a person does not meet (docs/design.md CERT-4, CERT-15, PRM-12): a key by
 * the permissions it holds itself, given to it or through the global admin permission, and a key without them is
 * refused `permissionNotHeld`; a person by what their roles give alone; the system never.
 */
final class RequirementOverridesTest extends TestCase
{
    private const string GRANTING_KEY = 'KeyKeyKeyKeyKeyKeyKe01';

    private const string ADMIN_KEY = 'KeyKeyKeyKeyKeyKeyKe02';

    private const string BARE_KEY = 'KeyKeyKeyKeyKeyKeyKe03';

    public function test_a_key_is_judged_by_the_permissions_it_holds_itself(): void
    {
        $overrides = self::overrides([]);
        $certification = new Certification;

        $refused = $overrides->refusal(self::key(self::BARE_KEY), $certification);

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame('permissionNotHeld', $refused->code->value);
        $this->assertSame("You can't grant past missing requirements. An admin who grants certifications through their role can.", $refused->message);
        $this->assertNull($overrides->refusal(self::key(self::GRANTING_KEY), $certification));
        $this->assertNull($overrides->refusal(self::key(self::ADMIN_KEY), $certification), 'The global admin permission gives a key the permission to grant.');
    }

    public function test_a_person_is_judged_by_their_roles_alone_and_the_system_never_may(): void
    {
        $certification = new Certification;
        $person = new Person;
        $person->id = 41;

        $this->assertNull(self::overrides([new PermissionGrant(Permission::CertificationsCertificationHoldingCreate, null)])->refusal(ActedBy::person($person), $certification));
        $this->assertInstanceOf(Refusal::class, self::overrides([new PermissionGrant(Permission::CertificationsCertificationHoldingView, null)])->refusal(ActedBy::person($person), $certification));
        $this->assertInstanceOf(Refusal::class, self::overrides([new PermissionGrant(Permission::CertificationsCertificationHoldingCreate, null)])->refusal(ActedBy::system(), $certification));
    }

    /**
     * The overrides, with the keys of this test and a person's roles giving what is given.
     *
     * @param  list<PermissionGrant>  $byRoles  What the person's roles give.
     */
    private static function overrides(array $byRoles): RequirementOverrides
    {
        $roles = new readonly class($byRoles) implements RoleGrants
        {
            /**
             * @param  list<PermissionGrant>  $givings  What every person's roles give.
             */
            public function __construct(private array $givings) {}

            /**
             * What the roles give.
             *
             * @param  int  $personKey  The person's row key.
             * @return list<PermissionGrant>
             */
            #[\Override]
            public function listGrantedByRoles(int $personKey): array
            {
                return $this->givings;
            }
        };

        return new RequirementOverrides($roles, new FixedKeyPermissions([
            self::GRANTING_KEY => [Permission::CertificationsCertificationHoldingCreate],
            self::ADMIN_KEY => [Permission::SystemGlobalAdmin],
            self::BARE_KEY => [Permission::CertificationsCertificationHoldingView, Permission::MembersPersonView, Permission::MembersPersonPhotoView],
        ]));
    }

    /**
     * A key acting, by its public id.
     *
     * @param  string  $publicId  The key's public id.
     */
    private static function key(string $publicId): ActedBy
    {
        $key = new IntegrationKey;
        $key->id = 7;
        $key->public_id = $publicId;

        return ActedBy::key($key);
    }
}

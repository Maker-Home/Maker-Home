<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Enums\Catalogue\Area as PermissionArea;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Level;
use App\Enums\Certifications\RenewalMethod;
use App\Models\Areas\Area;
use App\Models\Certifications\Certification;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Services\Areas\Areas;
use App\Services\Certifications\Certifications;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\Certifications\CertificationFacts;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\HoldingLimit;
use App\Support\Permissions\RoleDefinition;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * What the browser spec of a steward writing their certification's documents builds with
 * (docs/codingStandards.md, Browser tests; docs/design.md CNT-7, PRM-5), through the production services as
 * an operation would: an area's steward, who signs in with a password and an authenticator app and holds a
 * role of their own that manages certifications, given limited to an area of their own; and a certification
 * managed from an area, under the caller's own name.
 *
 * The caller sets who is acting, as with {@see PersonFixture}.
 */
final readonly class AdminCertificationDocumentsScreensFixture
{
    /** How many days the certification lasts. */
    private const int VALIDITY_DAYS = 365;

    /** How many days before it ends renewal opens. */
    private const int RENEWAL_OPENS_DAYS = 30;

    /** How many days after it ends it can still be renewed. */
    private const int RENEWABLE_DAYS = 60;

    /**
     * @param  SignInPagesFixture  $signIns  Makes a person who signs in with a password.
     * @param  SecondFactorPagesFixture  $secondFactors  Sets their authenticator app up.
     * @param  RoleService  $roles  Makes the steward's role.
     * @param  RoleGrantService  $grants  Gives it, limited to their area.
     * @param  Areas  $areas  Makes the steward's area and finds the certification's.
     * @param  Certifications  $certifications  Makes the certification.
     * @param  ConnectionResolverInterface  $connections  The transaction the certification is made in. Its default connection is asked at each call.
     */
    public function __construct(
        private SignInPagesFixture $signIns,
        private SecondFactorPagesFixture $secondFactors,
        private RoleService $roles,
        private RoleGrantService $grants,
        private Areas $areas,
        private Certifications $certifications,
        private ConnectionResolverInterface $connections,
    ) {}

    /**
     * An area's steward, for the spec stewardDocuments: an area of their own, named with the person's public
     * id, and a role of their own that manages certifications and gives nothing elsewhere, given limited to
     * that area. The app's secret and the recovery codes are answered so a spec can give the second factor.
     *
     * @param  string  $password  Their password, long enough for any account.
     * @return array{person: Person, address: string, role: Role, area: Area, authenticatorSecret: string, recoveryCodes: list<string>}
     *
     * @throws \LogicException When the area or the role cannot be given, which only a broken install can cause.
     */
    public function steward(string $password): array
    {
        $signIn = $this->signIns->withPassword($password);
        $name = 'Steward screens '.$signIn['person']->public_id;
        $area = $this->areas->create($name, null, null);
        if ($area instanceof Refusal) {
            throw new \LogicException("The steward's area was refused: {$area->devMessage}");
        }
        $levels = [];
        foreach (PermissionArea::cases() as $permissionArea) {
            $levels[$permissionArea->value] = $permissionArea === PermissionArea::Certifications ? Level::Manage : Level::None;
        }
        $role = $this->roles->create(new RoleDefinition($name, new AreaLevels($levels), []));
        if ($this->grants->give($signIn['person'], $role, null, ActedBy::system(), new HoldingLimit(HoldingLimitType::Area, $area->public_id)) instanceof Refusal) {
            throw new \LogicException('A new role is given to a new person, limited to a new area.');
        }
        $app = $this->secondFactors->authenticatorFor($signIn['person']);

        return ['person' => $signIn['person'], 'address' => $signIn['address'], 'role' => $role, 'area' => $area, 'authenticatorSecret' => $app['secret'], 'recoveryCodes' => $app['recoveryCodes']];
    }

    /**
     * A certification managed from an area, for the spec stewardDocuments: renewed by a grant, granted by
     * hand, by no course.
     *
     * @param  string  $areaId  The public id of the area it is managed from.
     * @param  string  $name  Its name, the caller's own.
     * @return array{certification: Certification}
     *
     * @throws \LogicException When the area is not on record or is retired.
     */
    public function certification(string $areaId, string $name): array
    {
        return ['certification' => $this->connections->connection()->transaction(fn (): Certification => $this->certifications->create(new CertificationFacts(
            $name,
            '',
            $this->areas->inUseForUpdate($areaId) ?? throw new \LogicException('The area is not on record, or is retired.'),
            self::VALIDITY_DAYS,
            self::RENEWAL_OPENS_DAYS,
            self::RENEWABLE_DAYS,
            [RenewalMethod::Grant],
            null,
            null,
            true,
        )))];
    }
}

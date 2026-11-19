<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Level;
use App\Models\Courses\Course;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\RoleDefinition;
use App\Support\Refusal;

/**
 * What the browser specs of the admin screens for courses build with (docs/codingStandards.md, Browser
 * tests), through the production services as an operation would: an admin who signs in with a password
 * and an authenticator app and holds a role of their own that manages events, and so courses; one whose
 * role only views events, and so sees courses and changes none; and today's two shapes of course, under
 * placeholder names with a random tail ({@see CourseFixture}): a class for members with a member's price
 * alone and a few seats, and a class with two prices and a materials fee.
 *
 * The caller sets who is acting, as with {@see PersonFixture}.
 */
final readonly class AdminCoursesScreensFixture
{
    /**
     * @param  SignInPagesFixture  $signIns  Makes a person who signs in with a password.
     * @param  SecondFactorPagesFixture  $secondFactors  Sets their authenticator app up.
     * @param  RoleService  $roles  Makes each admin's role.
     * @param  RoleGrantService  $grants  Gives it.
     * @param  CourseFixture  $courses  Makes the courses.
     */
    public function __construct(
        private SignInPagesFixture $signIns,
        private SecondFactorPagesFixture $secondFactors,
        private RoleService $roles,
        private RoleGrantService $grants,
        private CourseFixture $courses,
    ) {}

    /**
     * An admin who manages events, courses among them, and nothing else. The app's secret and the recovery
     * codes are answered so a spec can give the second factor.
     *
     * @param  string  $password  Their password, long enough for any account.
     * @return array{person: Person, address: string, role: Role, authenticatorSecret: string, recoveryCodes: list<string>}
     */
    public function admin(string $password): array
    {
        return $this->withEvents($password, Level::Manage);
    }

    /**
     * An admin who views events, courses among them, and may change none.
     *
     * @param  string  $password  Their password, long enough for any account.
     * @return array{person: Person, address: string, role: Role, authenticatorSecret: string, recoveryCodes: list<string>}
     */
    public function viewer(string $password): array
    {
        return $this->withEvents($password, Level::View);
    }

    /**
     * A class for members: a member's price alone, free, and a few seats.
     */
    public function forMembers(): Course
    {
        return $this->courses->forMembers(4);
    }

    /**
     * A class with a member's price, a nonmember's price and a materials fee.
     */
    public function withTwoPrices(): Course
    {
        return $this->courses->withTwoPrices();
    }

    /**
     * A person who signs in with a password and an authenticator app, holding a role of their own at the
     * level given in events and at none elsewhere.
     *
     * @param  string  $password  Their password.
     * @param  Level  $level  Their level in events.
     * @return array{person: Person, address: string, role: Role, authenticatorSecret: string, recoveryCodes: list<string>}
     *
     * @throws \LogicException When the role cannot be given, which only a broken install can cause.
     */
    private function withEvents(string $password, Level $level): array
    {
        $signIn = $this->signIns->withPassword($password);
        $levels = [];
        foreach (Area::cases() as $area) {
            $levels[$area->value] = $area === Area::Events ? $level : Level::None;
        }
        $role = $this->roles->create(new RoleDefinition('Course screens '.$signIn['person']->public_id, new AreaLevels($levels), []));
        if ($this->grants->give($signIn['person'], $role, null, ActedBy::system()) instanceof Refusal) {
            throw new \LogicException('A new role is given to a new person.');
        }
        $app = $this->secondFactors->authenticatorFor($signIn['person']);

        return ['person' => $signIn['person'], 'address' => $signIn['address'], 'role' => $role, 'authenticatorSecret' => $app['secret'], 'recoveryCodes' => $app['recoveryCodes']];
    }
}

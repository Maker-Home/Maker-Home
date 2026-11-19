<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\QueueKey;
use App\Enums\Events\EventAudience;
use App\Enums\InstructorPay\FlatPayPer;
use App\Enums\InstructorPay\PayArrangementType;
use App\Models\Events\Event;
use App\Models\Memberships\Plan;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Services\InstructorPay\PayArrangements;
use App\Services\Memberships\MembershipDays;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Services\Queues\QueueSettings;
use App\Services\Registrations\AttendanceSubmissions;
use App\Support\ActedBy;
use App\Support\InstructorPay\PayTerms;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\LevelPermissions;
use App\Support\Permissions\RoleDefinition;
use App\Support\Queues\QueueDeclarations;
use App\Support\Refusal;
use Database\Fixtures\Samples\SampleClock;
use Illuminate\Database\ConnectionInterface;

/**
 * What the browser specs of the admin screens' home, queues, people and memberships build with
 * (docs/codingStandards.md, Browser tests), through the production services as an operation would: an
 * admin who signs in with a password and an authenticator app and holds a role of their own at the top level of every
 * area with every permission that stands apart, given the guardian missing queue; people to find, merge, suspend
 * and tie a guardian to; plans; and a class taught by two instructors whose attendance is submitted with
 * an arrangement set, so two lines of instructor pay wait. Names carry a random tail through the fixtures it stands on, so
 * what one spec makes never meets what another made.
 *
 * The caller sets who is acting, as with {@see PersonFixture}.
 */
final readonly class AdminScreensFixture
{
    /**
     * @param  SignInPagesFixture  $signIns  Makes a person who signs in with a password.
     * @param  SecondFactorPagesFixture  $secondFactors  Sets their authenticator app up.
     * @param  PersonFixture  $people  Makes the people.
     * @param  MembershipFixture  $memberships  Makes the plans and memberships.
     * @param  RoleService  $roles  Makes the admin's role.
     * @param  RoleGrantService  $grants  Gives it.
     * @param  QueueDeclarations  $queues  The queues there are.
     * @param  QueueSettings  $queueSettings  Gives a queue to the role.
     * @param  ConnectionInterface  $database  The transaction a queue is changed in.
     * @param  AreaFixture  $areas  The class's area.
     * @param  EventCategoryFixture  $categories  The class's category.
     * @param  CourseFixture  $courses  The class's course.
     * @param  EventFixture  $events  Makes the class.
     * @param  PayArrangements  $arrangements  Sets how its instructors are paid.
     * @param  AttendanceSubmissions  $submissions  Submits its attendance.
     * @param  SampleClock  $sampleClock  Moves the clock back while the class is made and taught.
     * @param  MembershipDays  $days  Now.
     */
    public function __construct(
        private SignInPagesFixture $signIns,
        private SecondFactorPagesFixture $secondFactors,
        private PersonFixture $people,
        private MembershipFixture $memberships,
        private RoleService $roles,
        private RoleGrantService $grants,
        private QueueDeclarations $queues,
        private QueueSettings $queueSettings,
        private ConnectionInterface $database,
        private AreaFixture $areas,
        private EventCategoryFixture $categories,
        private CourseFixture $courses,
        private EventFixture $events,
        private PayArrangements $arrangements,
        private AttendanceSubmissions $submissions,
        private SampleClock $sampleClock,
        private MembershipDays $days,
    ) {}

    /**
     * An admin who signs in with a password and an authenticator app, holding a role of their own that
     * gives every permission, with the guardian missing queue given to that role beside the roles it had.
     * The app's secret and the recovery codes are answered so a spec can give the second factor.
     *
     * @param  string  $password  Their password, long enough for any account.
     * @return array{person: Person, address: string, role: Role, authenticatorSecret: string, recoveryCodes: list<string>}
     *
     * @throws \LogicException When the role cannot be given or the queue changed, which only a broken install can cause.
     */
    public function admin(string $password): array
    {
        $signIn = $this->signIns->withPassword($password);
        $levels = [];
        foreach (Area::cases() as $area) {
            $levels[$area->value] = Level::Manage;
        }
        $apart = array_values(array_filter(Permission::cases(), LevelPermissions::standsApart(...)));
        $role = $this->roles->create(new RoleDefinition('Admin screens '.$signIn['person']->public_id, new AreaLevels($levels), $apart));
        if ($this->grants->give($signIn['person'], $role, null, ActedBy::system()) instanceof Refusal) {
            throw new \LogicException('A new role is given to a new person.');
        }
        $this->giveQueue(QueueKey::GuardianMissing, $role);
        $app = $this->secondFactors->authenticatorFor($signIn['person']);

        return ['person' => $signIn['person'], 'address' => $signIn['address'], 'role' => $role, 'authenticatorSecret' => $app['secret'], 'recoveryCodes' => $app['recoveryCodes']];
    }

    /**
     * An adult with an email address and no sign-in, named as the spec asks so it can be searched for.
     *
     * @param  string  $name  Their name, which the spec makes its own.
     */
    public function personNamed(string $name): Person
    {
        return $this->people->person(34, $name);
    }

    /**
     * Two adults on record with the same name and no sign-in, so each is a possible duplicate of the
     * other.
     *
     * @param  string  $name  The name both carry, which the spec makes its own.
     * @return array{kept: Person, merged: Person}
     */
    public function lookalikes(string $name): array
    {
        return ['kept' => $this->people->person(40, $name), 'merged' => $this->people->person(40, $name)];
    }

    /**
     * A person under 18 with no guardian, who holds a membership, and so is an item of the guardian
     * missing queue.
     *
     * @param  string  $name  Their name, which the spec makes its own.
     */
    public function minorWithoutGuardian(string $name): Person
    {
        $minor = $this->people->person(12, $name);
        $this->memberships->inGoodStanding(null, $minor);

        return $minor;
    }

    /**
     * A plan that admins assign, and that the public may buy.
     */
    public function plan(): Plan
    {
        return $this->memberships->plan();
    }

    /**
     * A class for members taught by two new instructors, paid 5000 for the class in equal parts, made and
     * taught two days back, its attendance submitted half an hour into its one meeting by the first of them:
     * so a line of each instructor's pay, of 2500, waits for approval.
     *
     * @return array{event: Event, first: Person, second: Person}
     *
     * @throws \LogicException When the arrangement or the submission is refused, which only a broken install can cause.
     */
    public function instructorPayClass(): array
    {
        $first = $this->people->person(41, 'Instructor Sample');
        $second = $this->people->person(38, 'Instructor Sample');
        $back = $this->days->now()->modify('-2 days');
        $start = $back->modify('+1 hour');
        $this->sampleClock->moveTo($back);
        try {
            $course = $this->courses->forMembers();
            $event = $this->events->event('Pay sample class', [$this->categories->category()], EventFixture::area($this->areas->area()), $start, ['courseId' => $course->public_id, 'audience' => EventAudience::Members], 60, 1, true, [$first, $second]);
            $set = $this->arrangements->setForEvent($event, new PayTerms(PayArrangementType::Flat, $this->events->money(5000), per: FlatPayPer::WholeClass), null);
            if ($set instanceof Refusal) {
                throw new \LogicException("The class's arrangement was refused: {$set->devMessage}");
            }
            $this->sampleClock->moveTo($start->modify('+30 minutes'));
            $submitted = $this->submissions->submit($event, ActedBy::person($first));
            if ($submitted instanceof Refusal) {
                throw new \LogicException("The class's attendance was refused: {$submitted->devMessage}");
            }
        } finally {
            $this->sampleClock->release();
        }

        return ['event' => $submitted, 'first' => $first, 'second' => $second];
    }

    /**
     * Give a queue one more role, keeping those it had.
     *
     * @param  QueueKey  $key  The queue.
     * @param  Role  $role  The role.
     *
     * @throws \LogicException When the queue is not declared or refuses the role.
     */
    private function giveQueue(QueueKey $key, Role $role): void
    {
        $declaration = $this->queues->find($key) ?? throw new \LogicException("The {$key->value} queue is declared by the queues part.");
        $this->database->transaction(function () use ($declaration, $role): void {
            $queue = $this->queueSettings->of($declaration);
            $changed = $this->queueSettings->change($queue, [...$queue->roleIds, $role->publicId()], null);
            if ($changed instanceof Refusal) {
                throw new \LogicException('A role in use can be given a queue.');
            }
        });
    }
}

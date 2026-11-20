<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Contracts\Permissions\RolePowers;
use App\Enums\Catalogue\Area as PermissionArea;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Enums\Certifications\GrantMethod;
use App\Enums\Certifications\PermissionsWithin;
use App\Enums\Certifications\RenewalMethod;
use App\Models\Areas\Area;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationHolding;
use App\Models\Certifications\CertificationPermissionApart;
use App\Models\Courses\Course;
use App\Models\People\Person;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Certifications\Certifications;
use App\Services\Permissions\HoldingsMemo;
use App\Services\Permissions\PermissionFunction;
use App\Support\ActedBy;
use App\Support\Api\Caller;
use App\Support\Certifications\CertificationFacts;
use App\Support\Refusal;
use Database\Fixtures\CourseFixture;
use Illuminate\Support\Facades\DB;
use Tests\Support\IntegrationKeys\KeyActsTestCase;
use Tests\Support\Permissions\SwitchedRolePowers;

/**
 * The ground of the tests of permissions held through a certification (docs/design.md PRM-1, PRM-3,
 * PRM-5, CERT-2, CERT-6): certifications made through their service and given their levels, their
 * permissions apart and their limit directly, since nothing sets what a certification carries yet; holdings
 * granted by hand; the role's powers switched by the test, live unless it says otherwise; and the clock
 * stopped at the start of each test, moved by the test.
 */
abstract class CertificationSourcesTestCase extends KeyActsTestCase
{
    /** The days a period lasts, for a certification that expires. */
    protected const int VALIDITY_DAYS = 30;

    /** The days before a period ends that renewal opens. */
    protected const int RENEWAL_OPENS_DAYS = 10;

    /** The days after a period ends that it can still be renewed. */
    protected const int RENEWABLE_DAYS = 20;

    protected SwitchedRolePowers $powers;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->powers = new SwitchedRolePowers;
        $this->app->instance(RolePowers::class, $this->powers);
        $this->app->forgetInstance(PermissionFunction::class);
    }

    /**
     * A certification made now that carries some permissions, given by hand and renewed by a new grant.
     *
     * @param  list<Permission>  $permissions  What it carries: each at its level, or apart where it stands apart.
     * @param  ?PermissionsWithin  $within  Where they reach; null for everywhere.
     * @param  ?Area  $area  The area it is managed from; null for none.
     * @param  ?int  $validityDays  How many days a period lasts; null where it never expires.
     * @param  ?Course  $course  The course that grants it; null for none.
     * @param  ?Course  $refresher  The course that refreshes it; null for none.
     */
    protected function carrying(array $permissions, ?PermissionsWithin $within = null, ?Area $area = null, ?int $validityDays = null, ?Course $course = null, ?Course $refresher = null): Certification
    {
        $certification = $this->app->make(Certifications::class)->create(new CertificationFacts(
            'Certification '.bin2hex(random_bytes(6)),
            '',
            $area,
            $validityDays,
            self::RENEWAL_OPENS_DAYS,
            self::RENEWABLE_DAYS,
            [RenewalMethod::Grant],
            $course,
            $refresher,
            true,
        ));
        $levels = [];
        $apart = [];
        foreach ($permissions as $permission) {
            $level = $permission->level();
            if ($level === null) {
                $apart[] = $permission;

                continue;
            }
            $part = $permission->area()->value;
            if (! ($levels[$part] ?? Level::None)->includes($level)) {
                $levels[$part] = $level;
            }
        }
        DB::transaction(static function () use ($certification, $levels, $apart, $within): void {
            foreach (PermissionArea::cases() as $each) {
                $certification->setAttribute($each->value.'_level', ($levels[$each->value] ?? Level::None)->value);
            }
            $certification->permissions_within = $within?->value;
            $certification->save();
            foreach ($apart as $permission) {
                (new CertificationPermissionApart(['certification_id' => $certification->id, 'permission' => $permission->value]))->save();
            }
        });

        return $certification->refresh();
    }

    /**
     * Grant a person a certification by hand now, by the system: a first grant, or a renewal of a holding
     * that is due for renewal or expired.
     *
     * @param  Person  $person  Who.
     * @param  Certification  $certification  What.
     */
    protected function grantTo(Person $person, Certification $certification): CertificationHolding
    {
        $holding = DB::transaction(fn (): CertificationHolding|Refusal => $this->app->make(CertificationHoldings::class)->grant(
            $person,
            (new Certification)->newQuery()->whereKey($certification->id)->lockForUpdate()->firstOrFail(),
            GrantMethod::Hand,
            ActedBy::system(),
            null,
        ));
        $this->assertInstanceOf(CertificationHolding::class, $holding);

        return $holding;
    }

    /**
     * Revoke a holding now, by the system.
     *
     * @param  CertificationHolding  $holding  The holding.
     */
    protected function revoke(CertificationHolding $holding): void
    {
        $this->app->make(CertificationHoldings::class)->revoke($holding, ActedBy::system(), 'No longer safe at the machine.');
    }

    /**
     * A course made now whose instructor certification is the one given.
     *
     * @param  ?Certification  $instructors  Its instructor certification; null for none.
     */
    protected function courseTaughtBy(?Certification $instructors): Course
    {
        $course = $this->app->make(CourseFixture::class)->forMembers();
        if ($instructors !== null) {
            DB::transaction(static function () use ($course, $instructors): void {
                $course->instructor_certification_id = $instructors->id;
                $course->save();
            });
        }

        return $course;
    }

    /**
     * The permission function, with nothing kept of any caller.
     */
    protected function answers(): PermissionFunction
    {
        $this->app->make(HoldingsMemo::class)->forget();

        return $this->app->make(PermissionFunction::class);
    }

    /**
     * A person's caller now: a browser's session with a second factor just proven.
     *
     * @param  Person  $person  The person.
     */
    protected function callerNow(Person $person): Caller
    {
        return $this->callers->caller($person);
    }

    /**
     * That an answer is a refusal with a code.
     *
     * @param  string  $code  The refusal code's value.
     * @param  true|Refusal  $answer  The answer.
     * @param  string  $message  What it shows.
     */
    protected function assertRefusedWith(string $code, true|Refusal $answer, string $message = ''): void
    {
        $this->assertInstanceOf(Refusal::class, $answer, $message);
        $this->assertSame($code, $answer->code->value, $message);
    }
}

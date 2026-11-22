<?php

declare(strict_types=1);

namespace Tests\Feature\Certifications;

use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Enums\Courses\RosterScope;
use App\Enums\Requirements\RequirementType;
use App\Models\Certifications\Certification;
use App\Models\People\Person;
use App\Services\Certifications\Certifications;
use App\Support\Certifications\CertificationChange;
use App\Support\Requirements\RequirementToSet;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Courses\StudentsTestCase;

/**
 * An instructor reads what a certification requires of a person through the course's instructor certification
 * (docs/design.md CERT-15, PRM-5, CERT-11), as the onboarding tool's guide does: on the course's list of
 * instructors, the certification carrying the permission to grant within the course. They read it for the
 * certification their course grants, for a member who has not completed the course and for a registrant of
 * their class; another course's certification is not found, and a person who completed it is outside their
 * reach and does not exist. The clock stands still.
 */
final class InstructorPersonRequirementsTest extends StudentsTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
    }

    public function test_an_instructor_reads_their_courses_certification_for_their_students_and_nothing_else(): void
    {
        [$event, $course, $orientation] = $this->scopedClass(RosterScope::NotCompleted);
        $this->assertInstanceOf(Certification::class, $this->app->make(Certifications::class)->change($orientation, new CertificationChange(requirements: [new RequirementToSet(RequirementType::IdentityCheck)])));
        $guide = $this->member(null);
        $this->teach($event, [$guide]);
        $this->carries($course, ['certifications' => Level::Edit], [Permission::MembersIdentityCheckRecord, Permission::MembersIdentityCheckView]);
        $waiting = $this->member(null);
        $registrant = $this->member(null);
        $this->registered($event, $registrant);
        $completed = $this->member(null);
        $this->holds($completed, $orientation);
        $elsewhere = $this->certificationOf($this->courseOf($this->aClass()));
        $as = $this->live($guide);

        foreach (['a member waiting' => $waiting, 'a registrant of their class' => $registrant] as $who => $person) {
            $read = $this->read($as, $person, $orientation);
            $this->assertSame(200, $read->getStatusCode(), $who.': '.$read->getContent());
            $this->assertSame([$person->public_id, $orientation->public_id], [$read->json('person.id'), $read->json('items.0.from.id')], $who);
        }
        $this->read($as, $waiting, $elsewhere)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->read($as, $completed, $orientation)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
    }

    /**
     * Read what a certification requires of a person.
     *
     * @param  array<string, string>  $as  Who reads.
     * @param  Person  $person  The person.
     * @param  Certification  $certification  The certification.
     * @return TestResponse<Response>
     */
    private function read(array $as, Person $person, Certification $certification): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/requirements?certificationId='.$certification->public_id, headers: $as);
    }
}

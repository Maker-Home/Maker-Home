<?php

declare(strict_types=1);

namespace Tests\Feature\Certifications;

use App\Enums\Catalogue\Permission;
use App\Enums\Programs\RosterScope;
use App\Enums\Requirements\RequirementType;
use App\Models\Areas\Area;
use App\Models\Certifications\CertificationGrant;
use App\Models\Certifications\CertificationHolding;
use App\Services\Access\PlaceRequirements;
use App\Support\Refusal;
use Database\Fixtures\AreaFixture;
use Tests\Feature\Programs\StudentsTestCase;

/**
 * An instructor who grants through the program's instructor certification is held to the joined list as an admin
 * is (docs/design.md CERT-15, ACC-30, PRM-5): with the ID check listed on an area alone, which marks the program's
 * certification as required, the grant is refused `requirementsNotMet` naming the ID check, and nothing is
 * written. The clock stands still.
 */
final class InstructorGrantRequirementsTest extends StudentsTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
    }

    public function test_with_the_id_check_on_an_area_alone_an_instructors_grant_is_refused_naming_it_and_nothing_is_written(): void
    {
        [$session, $program, $orientation] = $this->scopedClass(RosterScope::NotCompleted);
        $details = $this->app->make(AreaFixture::class)->area('Requirements area '.$this->ids->next()->value);
        $area = $this->stored(Area::class)->where('public_id', $details->id)->sole();
        $set = $this->app->make(PlaceRequirements::class)->setForArea($area, [['certificationId' => $orientation->public_id, 'required' => true]], [['type' => RequirementType::IdentityCheck, 'documentId' => null, 'accepts' => null]]);
        $this->assertNotInstanceOf(Refusal::class, $set);
        $guide = $this->member(null);
        $this->teach($session, [$guide]);
        $this->carries($program, [Permission::CertificationsCertificationView, Permission::CertificationsCertificationHoldingCreate, Permission::CertificationsCertificationHoldingView]);
        $waiting = $this->member(null);

        $refused = $this->callOperation('POST', '/api/v1/people/'.$waiting->public_id.'/certificationHoldings', ['certificationId' => $orientation->public_id, 'note' => 'Shown round.'], [...$this->live($guide), 'Idempotency-Key' => 'grant-'.$this->unknownId()->value]);

        $refused->assertStatus(422)->assertJsonPath('error.code', 'requirementsNotMet');
        $this->assertSame([['type' => 'identityCheck', 'document' => null, 'accepts' => null]], self::withoutTags($refused->json('error.certifications.0.unmetRequirements')));
        $this->assertSame(0, $this->stored(CertificationHolding::class)->where('person_id', $waiting->id)->count());
        $this->assertSame(0, $this->stored(CertificationGrant::class)->whereIn('certification_holding_id', $this->stored(CertificationHolding::class)->where('certification_id', $orientation->id)->select('id'))->count(), 'Nothing is written.');
    }
}

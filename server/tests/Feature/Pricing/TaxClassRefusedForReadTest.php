<?php

declare(strict_types=1);

namespace Tests\Feature\Pricing;

use App\Contracts\Pricing\PriceQuotes;
use App\Enums\Catalogue\Permission;
use App\Enums\Events\EventAudience;
use App\Models\Courses\Course;
use App\Services\Courses\Courses;
use App\Services\Pricing\PricingQuotes;
use Database\Fixtures\PricingFixture;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Registrations\EventWalkInsTestCase;

/**
 * A keeper of the tax table setting a line of an event or a course apart (docs/design.md SEC-10, PAY-67):
 * the caller is judged first, so a draft event, or a course for members, that the record's read does not give
 * them is refused for the permission that read asks, before the record is locked, and nothing is written; an
 * id that names no event or course is answered not found to that same keeper, who holds the operation's
 * permission for every record; and one who holds the read's permission is answered the record.
 */
final class TaxClassRefusedForReadTest extends EventWalkInsTestCase
{
    private PricingFixture $pricing;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PriceQuotes::class, $this->app->make(PricingQuotes::class));
        $this->pricing = $this->app->make(PricingFixture::class);
    }

    public function test_a_keeper_is_refused_a_record_the_read_does_not_give_them_for_its_permission_and_answered_not_found_for_none(): void
    {
        $draft = $this->openClass();
        $this->byHand($draft, ['published_at' => null]);
        $membersCourse = $this->app->make(Courses::class)->record($this->ground->twoPriceCourse($this->money(3000), $this->money(4500), $this->money(800))->id);
        $this->assertInstanceOf(Course::class, $membersCourse);
        $this->byHand($membersCourse, ['audience' => EventAudience::Members]);
        $class = $this->pricing->taxClass(taxed: false);
        [, $treasurer] = $this->signedIn([Permission::MoneyTaxClassEdit]);
        $entries = $this->auditEntries();

        $records = [
            'a draft event' => ['/api/v1/events/'.$draft->public_id, '/api/v1/events/', Permission::EventsEventView],
            'a course for members' => ['/api/v1/courses/'.$membersCourse->public_id, '/api/v1/courses/', Permission::EventsCourseView],
        ];
        foreach ($records as $what => [$record, $collection, $key]) {
            $this->callOperationFromRead('PUT', $record.'/lineTypes/classSeat/taxClass', ['taxClassKey' => $class->key], $treasurer)
                ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', $key->value);
            $this->callOperationFromRead('PUT', $collection.$this->unknownId()->value.'/lineTypes/classSeat/taxClass', ['taxClassKey' => $class->key], $treasurer)
                ->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        }

        $this->assertSame($entries, $this->auditEntries());
        $this->assertNull(DB::table('pricing_levels')->where('event_id', $draft->id)->value('seat_tax_class_key'));
        $this->assertNull(DB::table('pricing_levels')->where('course_id', $membersCourse->id)->value('seat_tax_class_key'));
    }

    public function test_a_keeper_who_reads_every_event_sets_a_drafts_line(): void
    {
        $draft = $this->openClass();
        $this->byHand($draft, ['published_at' => null]);
        $class = $this->pricing->taxClass(taxed: false);
        [, $reader] = $this->signedIn([Permission::MoneyTaxClassEdit, Permission::EventsEventView]);

        $this->callOperationFromRead('PUT', '/api/v1/events/'.$draft->public_id.'/lineTypes/classSeat/taxClass', ['taxClassKey' => $class->key], $reader)->assertStatus(200);

        $this->assertSame($class->key, DB::table('pricing_levels')->where('event_id', $draft->id)->value('seat_tax_class_key'));
    }
}

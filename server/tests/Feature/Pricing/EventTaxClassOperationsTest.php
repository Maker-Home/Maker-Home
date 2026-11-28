<?php

declare(strict_types=1);

namespace Tests\Feature\Pricing;

use App\Contracts\Pricing\PriceQuotes;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Events\EventAudience;
use App\Enums\Events\RecurrenceFrequency;
use App\Models\Courses\Course;
use App\Models\Events\Event;
use App\Models\Events\PricingLevel;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\InvoiceLineTax;
use App\Models\Pricing\TaxClass;
use App\Models\Registrations\Registration;
use App\Services\Courses\Courses;
use App\Services\Events\EventBook;
use App\Services\Events\EventRepeats;
use App\Services\Pricing\PricingQuotes;
use App\Support\Purchases\PurchasesSettings;
use App\Support\RateLimits\RateLimitSettings;
use Database\Fixtures\PricingFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Registrations\EventWalkInsTestCase;

/**
 * Setting an event's own lines, and a course's for every class of it, apart in a tax class
 * (docs/design.md PAY-66, PAY-67, PAY-72, EVT-1): setEventTaxClass and setCourseTaxClass, the tax table's
 * own operations for them, under the treasurer's permission with a standing reauthentication and on advice
 * where the class is taxed, which the row and its audit entry keep, each taking the tag of the record it
 * changes from a caller who reads it. A class's lines are its course's. Every place an event's seat or
 * materials fee is priced taxes it by its class: the price quote, the read of a walk-in code, a purchase
 * held at the checkout, a charge of the saved method and an admin's registration left as an invoice; a line
 * priced before a change keeps its class and its taxes, and gives back at them. The clock stands still, at
 * noon of the test's day. Every tax is worked by hand in whole minor units in a comment beside its
 * assertion.
 */
final class EventTaxClassOperationsTest extends EventWalkInsTestCase
{
    /** The seat's rate: 7.5 percent, in millionths. */
    private const int SEAT_RATE = 75000;

    /** The materials fee's rate: 6 percent, in millionths. */
    private const int FEE_RATE = 60000;

    /** The advice a taxed class is set on. */
    private const string ADVICE = 'The accountant, by letter.';

    private PricingFixture $pricing;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        // The price quote of the server, with its tax table, in place of the base's stand-in.
        $this->app->instance(PriceQuotes::class, $this->app->make(PricingQuotes::class));
        $this->settings->set(RateLimitSettings::perSource(RateLimitClass::PublicWriting), 1000);
        $this->settings->set(PurchasesSettings::OPEN_PER_ADDRESS, 1000);
        $this->pricing = $this->app->make(PricingFixture::class);
    }

    public function test_each_line_of_a_general_event_is_set_apart_in_a_taxed_class_only_on_advice_which_its_row_and_audit_entry_keep(): void
    {
        $event = $this->openClass(materials: 800);
        $class = $this->pricing->taxClass(['Sales tax' => self::SEAT_RATE]);
        [$treasurer, $as] = $this->signedIn([Permission::MoneyTaxClassEdit]);

        foreach (['classSeat' => ['seat_tax_class_key', 'seat_tax_class_advised_by', 'seatTaxClassKey', 'seatTaxClassAdvisedBy'], 'materialsFee' => ['materials_fee_tax_class_key', 'materials_fee_tax_class_advised_by', 'materialsFeeTaxClassKey', 'materialsFeeTaxClassAdvisedBy']] as $type => [$keyColumn, $adviceColumn, $keyField, $adviceField]) {
            $path = $this->eventPath($event, $type);
            $this->callOperationFromRead('PUT', $path, ['taxClassKey' => $class->key], $this->withEventTag($event, $as))
                ->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => ['advisedBy']]]);
            $this->assertNull($this->stored(PricingLevel::class)->where('event_id', $event->id)->value($keyColumn), "{$type}: nothing is set apart without advice");

            $response = $this->callOperationFromRead('PUT', $path, ['taxClassKey' => $class->key, 'advisedBy' => self::ADVICE], $this->withEventTag($event, $as));

            $response->assertStatus(200)->assertJsonPath('id', $event->public_id);
            $this->assertSame('no-store', $response->headers->get('Cache-Control'));
            $stored = $this->stored(PricingLevel::class)->where('event_id', $event->id)->sole();
            $this->assertSame([$class->key, self::ADVICE], [$stored->{$keyColumn}, $stored->{$adviceColumn}], $type);
            $entry = DB::table('audit_entries')->where('record_type', 'pricingLevel')->where('record_public_id', $stored->public_id)->orderByDesc('id')->first();
            $this->assertNotNull($entry);
            $this->assertSame([$treasurer->public_id, 'setEventTaxClass'], [$entry->actor_person_id, $entry->operation_id], $type);
            $fields = array_column((array) json_decode((string) $entry->changes, true, 512, JSON_THROW_ON_ERROR), 'after', 'field');
            $this->assertSame([$class->key, self::ADVICE], [$fields[$keyField] ?? null, $fields[$adviceField] ?? null], $type);
        }
        // 7.5% of the member's 25.00 is 1.875, 1.88; of the fee's 8.00, 0.60.
        $this->quote('classSeat', $event)->assertJsonPath('lines.0.taxes.0.amount.amount', 188);
        $this->quote('materialsFee', $event)->assertJsonPath('lines.0.taxes.0.amount.amount', 60);

        // A line put back keeps no advice, even where some is sent, since it is not set apart.
        $this->callOperationFromRead('PUT', $this->eventPath($event, 'classSeat'), ['taxClassKey' => null, 'advisedBy' => self::ADVICE], $this->withEventTag($event, $as))->assertStatus(200);
        $back = $this->stored(PricingLevel::class)->where('event_id', $event->id)->sole();
        $this->assertSame([null, null, $class->key], [$back->seat_tax_class_key, $back->seat_tax_class_advised_by, $back->materials_fee_tax_class_key], 'Only the seat is put back, with no advice.');
        $this->quote('classSeat', $event)->assertJsonPath('lines.0.taxes', []);
    }

    public function test_each_line_of_a_course_is_set_apart_for_every_class_of_it_only_on_advice_which_its_row_and_audit_entry_keep(): void
    {
        [$class, $course] = $this->classOfCourse();
        $taxed = $this->pricing->taxClass(['Sales tax' => self::SEAT_RATE]);
        [$treasurer, $as] = $this->signedIn([Permission::MoneyTaxClassEdit]);

        foreach (['classSeat' => ['seat_tax_class_key', 'seat_tax_class_advised_by'], 'materialsFee' => ['materials_fee_tax_class_key', 'materials_fee_tax_class_advised_by']] as $type => [$keyColumn, $adviceColumn]) {
            $path = $this->coursePath($course, $type);
            $this->callOperationFromRead('PUT', $path, ['taxClassKey' => $taxed->key], $this->withCourseTag($course, $as))
                ->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => ['advisedBy']]]);
            $this->assertNull($this->stored(PricingLevel::class)->where('course_id', $course->id)->value($keyColumn));

            $response = $this->callOperationFromRead('PUT', $path, ['taxClassKey' => $taxed->key, 'advisedBy' => self::ADVICE], $this->withCourseTag($course, $as));

            $response->assertStatus(200);
            $this->assertSame('no-store', $response->headers->get('Cache-Control'));
            $stored = $this->stored(PricingLevel::class)->where('course_id', $course->id)->sole();
            $this->assertSame([$taxed->key, self::ADVICE], [$stored->{$keyColumn}, $stored->{$adviceColumn}], $type);
            $entry = DB::table('audit_entries')->where('record_type', 'pricingLevel')->where('record_public_id', $stored->public_id)->orderByDesc('id')->first();
            $this->assertNotNull($entry);
            $this->assertSame([$treasurer->public_id, 'setCourseTaxClass'], [$entry->actor_person_id, $entry->operation_id], $type);
        }
        // The class keeps no level of its own: its lines are its course's. 7.5% of the member's 30.00 is 2.25;
        // of the fee's 8.00, 0.60.
        $this->assertFalse(DB::table('pricing_levels')->where('event_id', $class->id)->exists());
        $this->quote('classSeat', $class)->assertJsonPath('lines.0.taxes.0.amount.amount', 225);
        $this->quote('materialsFee', $class)->assertJsonPath('lines.0.taxes.0.amount.amount', 60);

        $this->callOperationFromRead('PUT', $this->coursePath($course, 'materialsFee'), ['taxClassKey' => null, 'advisedBy' => self::ADVICE], $this->withCourseTag($course, $as))->assertStatus(200);
        $this->callOperation('GET', '/api/v1/courses/'.$course->public_id, headers: $as)->assertStatus(200)->assertJsonPath('taxClasses', [['lineType' => 'classSeat', 'taxClassKey' => $taxed->key, 'pricingLevelId' => $this->levelIdOf('course_id', $course->id)]]);
        $this->assertSame([null, null], array_values((array) DB::table('pricing_levels')->where('course_id', $course->id)->first(['materials_fee_tax_class_key', 'materials_fee_tax_class_advised_by'])));
        $this->quote('materialsFee', $class)->assertJsonPath('lines.0.taxes', []);
    }

    public function test_an_untaxed_class_needs_no_advice_and_each_refusal_names_its_field_and_writes_nothing(): void
    {
        $event = $this->openClass(materials: 800);
        [$class, $course] = $this->classOfCourse();
        $untaxed = $this->pricing->taxClass(taxed: false);
        [, $as] = $this->signedIn([Permission::MoneyTaxClassEdit]);
        $seat = $this->eventPath($event, 'classSeat');

        $this->callOperationFromRead('PUT', $seat, ['taxClassKey' => 'noSuchClass'], $this->withEventTag($event, $as))
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference')->assertJsonPath('error.message', 'There is no tax class with that key.')->assertJsonStructure(['error' => ['fields' => ['taxClassKey']]]);
        $this->callOperationFromRead('PUT', $this->eventPath($event, 'fee'), ['taxClassKey' => $untaxed->key], $this->withEventTag($event, $as))
            ->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonPath('error.message', 'An event\'s own lines are its seat and its materials fee.')->assertJsonStructure(['error' => ['fields' => ['lineType']]]);
        $this->callOperationFromRead('PUT', $this->coursePath($course, 'membershipTerm'), ['taxClassKey' => $untaxed->key], $this->withCourseTag($course, $as))
            ->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonPath('error.message', 'A course\'s own lines are its seat and its materials fee.')->assertJsonStructure(['error' => ['fields' => ['lineType']]]);
        $this->callOperationFromRead('PUT', $this->eventPath($class, 'classSeat'), ['taxClassKey' => $untaxed->key], $this->withEventTag($class, $as))
            ->assertStatus(422)->assertJsonPath('error.code', 'setOnTheCourse')->assertJsonPath('error.message', 'A class\'s lines are taxed as its course sets them. Change them on the course.')->assertJsonStructure(['error' => ['fields' => ['lineType']]]);
        $this->callOperationFromRead('PUT', '/api/v1/events/'.$this->unknownId()->value.'/lineTypes/classSeat/taxClass', ['taxClassKey' => $untaxed->key], $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperationFromRead('PUT', $this->eventPath($event, 'noSuchType'), ['taxClassKey' => $untaxed->key], $this->withEventTag($event, $as))->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperationFromRead('PUT', $seat, ['taxClassKey' => $untaxed->key, 'advice' => 'Typed under another name.'], $this->withEventTag($event, $as))->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['advice']]]);
        $this->callOperationFromRead('PUT', $seat, [], $this->withEventTag($event, $as))->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['taxClassKey']]]);
        $this->callOperationFromRead('PUT', $seat, ['taxClassKey' => "{$untaxed->key}\n"], $this->withEventTag($event, $as))->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['taxClassKey']]]);
        $this->assertSame([null, null], array_values((array) DB::table('pricing_levels')->where('event_id', $event->id)->first(['seat_tax_class_key', 'materials_fee_tax_class_key'])));
        $this->assertFalse(DB::table('pricing_levels')->where('event_id', $class->id)->exists());
        $this->assertSame([null, null], array_values((array) DB::table('pricing_levels')->where('course_id', $course->id)->first(['seat_tax_class_key', 'materials_fee_tax_class_key'])));

        $this->callOperationFromRead('PUT', $seat, ['taxClassKey' => $untaxed->key], $this->withEventTag($event, $as))->assertStatus(200);
        $this->assertSame([$untaxed->key, null], array_values((array) DB::table('pricing_levels')->where('event_id', $event->id)->first(['seat_tax_class_key', 'seat_tax_class_advised_by'])));
        $entries = $this->auditEntries();
        $this->callOperationFromRead('PUT', $seat, ['taxClassKey' => $untaxed->key], $this->withEventTag($event, $as))->assertStatus(200);
        $this->assertSame($entries, $this->auditEntries(), 'A setting that changes nothing writes nothing.');
    }

    public function test_a_canceled_events_lines_are_set_apart_no_more_as_its_other_changes_are_refused(): void
    {
        $event = $this->openClass(materials: 800);
        $class = $this->pricing->taxClass(['Sales tax' => self::SEAT_RATE]);
        [, $as] = $this->signedIn([Permission::MoneyTaxClassEdit]);
        $this->assertInstanceOf(Event::class, $this->app->make(EventBook::class)->cancel($event, 'The building is closed.'));
        $entries = $this->auditEntries();

        $this->callOperationFromRead('PUT', $this->eventPath($event, 'classSeat'), ['taxClassKey' => $class->key, 'advisedBy' => self::ADVICE], $this->withEventTag($event, $as))
            ->assertStatus(409)->assertJsonPath('error.code', 'eventCanceled')->assertJsonPath('error.message', 'This event was canceled, and changes no more.');
        $this->assertNull($this->stored(PricingLevel::class)->where('event_id', $event->id)->value('seat_tax_class_key'));
        $this->assertSame($entries, $this->auditEntries(), 'Nothing is written.');
    }

    public function test_only_the_tax_tables_managers_set_a_line_apart_with_the_full_scope_and_a_standing_reauthentication(): void
    {
        $event = $this->openClass();
        [, $course] = $this->classOfCourse();
        $class = $this->pricing->taxClass(taxed: false);
        [, $admin] = $this->signedIn([Permission::SystemIntegrationKeyCreate, Permission::SystemIntegrationKeyDelete, Permission::SystemIntegrationKeyEdit, Permission::SystemIntegrationKeyReplace, Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit, Permission::EventsCourseCreate, Permission::EventsCourseDelete, Permission::EventsCourseEdit, Permission::EventsCourseInstructorCreate, Permission::EventsCourseInstructorDelete]);
        $keyBody = ['name' => 'Key '.$this->ids->next()->value, 'expiresAt' => now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z'), 'permissions' => [Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit->value, Permission::EventsCourseCreate, Permission::EventsCourseDelete, Permission::EventsCourseEdit, Permission::EventsCourseInstructorCreate, Permission::EventsCourseInstructorDelete->value]];
        $key = ['MH-Integration-Key' => (string) $this->callOperationFromRead('POST', '/api/v1/integrationKeys', $keyBody, $admin)->assertStatus(201)->json('key')];
        [, $viewer] = $this->signedIn([Permission::MoneyTaxTableView]);
        [$holder] = $this->signedIn([Permission::MoneyTaxClassEdit]);
        $narrowed = $this->callers->withPersonalToken($holder, [TokenScope::MoneyRead, TokenScope::RolePowers])['headers'];
        [, $as] = $this->signedIn([Permission::MoneyTaxClassEdit]);
        $body = ['taxClassKey' => $class->key];

        foreach ([$this->eventPath($event, 'classSeat'), $this->coursePath($course, 'classSeat')] as $path) {
            $this->callOperationFromRead('PUT', $path, $body)->assertStatus(401);
            foreach (['a key that manages events and courses' => $key, 'a reader of the tax table' => $viewer, 'an events admin' => $admin] as $who => $headers) {
                $this->callOperationFromRead('PUT', $path, $body, $headers)
                    ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'money.taxClass.edit');
            }
            $this->callOperationFromRead('PUT', $path, $body, $narrowed)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
            $this->reauthentications->given = false;
            $this->callOperationFromRead('PUT', $path, $body, $as)->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
            $this->reauthentications->given = true;
        }

        $this->assertNull($this->stored(PricingLevel::class)->where('event_id', $event->id)->value('seat_tax_class_key'));
        $this->assertNull($this->stored(PricingLevel::class)->where('course_id', $course->id)->value('seat_tax_class_key'));
    }

    public function test_a_reader_of_the_record_sends_its_tag_is_answered_the_record_with_its_new_tag_and_one_who_cannot_read_it_is_refused(): void
    {
        $event = $this->openClass();
        $draft = $this->openClass();
        $this->byHand($draft, ['published_at' => null]);
        [, $course] = $this->classOfCourse();
        [, $membersCourse] = $this->classOfCourse();
        $this->byHand($membersCourse, ['audience' => EventAudience::Members]);
        $class = $this->pricing->taxClass(taxed: false);
        $other = $this->pricing->taxClass(taxed: false);
        [, $eventReader] = $this->signedIn([Permission::MoneyTaxClassEdit, Permission::EventsEventView, Permission::EventsEventPublisherView]);
        // A nonmember who keeps the tax table reads a course for everyone, and neither every event nor a
        // course for members.
        [, $treasurer] = $this->signedIn([Permission::MoneyTaxClassEdit]);
        $records = [
            'the event' => [$this->eventPath($event, 'classSeat'), $this->eventPath($event, 'materialsFee'), '/api/v1/events/'.$event->public_id, $eventReader],
            'the course' => [$this->coursePath($course, 'classSeat'), $this->coursePath($course, 'materialsFee'), '/api/v1/courses/'.$course->public_id, $treasurer],
        ];

        foreach ($records as $what => [$path, $next, $read, $headers]) {
            $level = $this->levelIdOf($what === 'the event' ? 'event_id' : 'course_id', $what === 'the event' ? $event->id : $course->id);
            $tagged = $this->withTagOf($read, $headers);
            $this->assertArrayHasKey('If-Match', $tagged, "{$what}: its reader is given a tag");
            $this->callOperation('PUT', $path, ['taxClassKey' => $class->key], $headers)->assertStatus(428)->assertJsonPath('error.code', 'ifMatchNeeded');
            $set = $this->callOperation('PUT', $path, ['taxClassKey' => $class->key], $tagged)->assertStatus(200)->assertJsonPath('taxClasses', [['lineType' => 'classSeat', 'taxClassKey' => $class->key, 'pricingLevelId' => $level]]);
            $this->assertSame('no-store', $set->headers->get('Cache-Control'));
            $after = $this->callOperation('GET', $read, headers: $headers)->assertStatus(200);
            $this->assertSame([(string) $after->headers->get('ETag'), (string) $after->headers->get('ETag')], [$set->json('etag'), (string) $set->headers->get('ETag')], "{$what}: it is answered as its read now gives it");
            $this->assertNotSame($tagged['If-Match'], $set->json('etag'), "{$what}: with a new tag");
            $this->callOperation('PUT', $path, ['taxClassKey' => $other->key], $tagged)->assertStatus(412)->assertJsonPath('error.code', 'changedSinceRead');
            // The next write of the record is made from the tag answered, with no read between.
            $this->callOperation('PUT', $next, ['taxClassKey' => $other->key], [...$headers, 'If-Match' => (string) $set->json('etag')])->assertStatus(200)
                ->assertJsonPath('taxClasses', [['lineType' => 'classSeat', 'taxClassKey' => $class->key, 'pricingLevelId' => $level], ['lineType' => 'materialsFee', 'taxClassKey' => $other->key, 'pricingLevelId' => $level]]);
        }
        // Who may set the line and not read the record drew no version, and may not write what they are not
        // given: they are refused naming the read's permission, and nothing is written.
        $entries = $this->auditEntries();
        foreach (['a draft event' => $this->eventPath($draft, 'materialsFee'), 'a course for members' => $this->coursePath($membersCourse, 'classSeat')] as $what => $path) {
            $this->callOperationFromRead('PUT', $path, ['taxClassKey' => $class->key], $treasurer)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        }
        $this->assertSame($entries, $this->auditEntries());
        $this->assertSame([null, null], array_values((array) DB::table('pricing_levels')->where('event_id', $draft->id)->first(['seat_tax_class_key', 'materials_fee_tax_class_key'])));
        $this->assertSame([null, null], array_values((array) DB::table('pricing_levels')->where('course_id', $membersCourse->id)->first(['seat_tax_class_key', 'materials_fee_tax_class_key'])));
        $this->assertSame([$class->key, $other->key], array_values((array) DB::table('pricing_levels')->where('event_id', $event->id)->first(['seat_tax_class_key', 'materials_fee_tax_class_key'])));
        $this->assertSame([$class->key, $other->key], array_values((array) DB::table('pricing_levels')->where('course_id', $course->id)->first(['seat_tax_class_key', 'materials_fee_tax_class_key'])));
    }

    public function test_a_seat_and_a_materials_fee_are_taxed_by_the_events_classes_wherever_they_are_priced(): void
    {
        $event = $this->openClass(seats: 10, nonmember: 4000, member: 2500, materials: 800);
        [$seatClass, $feeClass] = $this->setApart($event);
        $member = $this->member();
        $this->signAgreement($member);
        $visitor = $this->nonmemberWithCard();

        // The member's seat: 7.5% of 25.00 is 1.875, 1.88. The fee: 6% of 8.00 is 0.48. 25.00 + 1.88 + 8.00 + 0.48.
        $this->quote('classSeat', $event)->assertJsonPath('lines.0.taxes.0.amount.amount', 188);
        $this->quote('materialsFee', $event)->assertJsonPath('lines.0.taxes.0.amount.amount', 48);
        $this->assertSame(['amount' => 3536, 'currency' => self::CURRENCY], self::withoutTags($this->callOperation('GET', $this->walkInPath($this->code($event)), headers: $this->signedIn(person: $member)[1])->assertStatus(200)->json('price')), 'the read of a walk-in code');
        // A visitor's seat: 7.5% of 40.00 is 3.00. 40.00 + 3.00 + 8.00 + 0.48.
        $opened = $this->answered($this->buyWith($event, null), 201, 'the purchase held at the checkout');
        $this->assertSame(5148, $opened->json('purchase.price.total.amount'), 'the purchase held at the checkout');
        $charged = $this->answered($this->registerWith($member, $event, null), 201, 'the saved method');
        $this->assertSame(3536, $charged->json('charge.amount.amount'), 'the saved method is charged the taxed seat and fee');
        $this->assertSame([[$seatClass->key, 188], [$feeClass->key, 48]], $this->pricedLinesOf($this->stored(Registration::class)->where('event_id', $event->id)->where('person_id', $member->id)->sole()), 'the charged invoice keeps each line\'s class and tax');

        [, $admin] = $this->signedIn([Permission::EventsEventPurchaseDelete, Permission::EventsEventRegistrationCreate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $this->callOperationFromRead('POST', '/api/v1/events/'.$event->public_id.'/registrations', ['personId' => $visitor->public_id, 'reason' => 'Registered at the desk.', 'withoutCharge' => false], [...$admin, 'Idempotency-Key' => 'admin-'.$this->unknownId()->value])->assertStatus(201);
        $this->assertSame([[$seatClass->key, 300], [$feeClass->key, 48]], $this->pricedLinesOf($this->stored(Registration::class)->where('event_id', $event->id)->where('person_id', $visitor->id)->sole()), 'an admin\'s registration is invoiced at each line\'s class');
    }

    public function test_a_classs_seat_and_fee_are_taxed_by_its_courses_classes_wherever_they_are_priced(): void
    {
        [$class, $course] = $this->classOfCourse();
        $seatClass = $this->pricing->taxClass(['Sales tax' => self::SEAT_RATE]);
        $feeClass = $this->pricing->taxClass(['Use tax' => self::FEE_RATE]);
        [, $as] = $this->signedIn([Permission::MoneyTaxClassEdit]);
        $this->callOperationFromRead('PUT', $this->coursePath($course, 'classSeat'), ['taxClassKey' => $seatClass->key, 'advisedBy' => self::ADVICE], $this->withCourseTag($course, $as))->assertStatus(200);
        $this->callOperationFromRead('PUT', $this->coursePath($course, 'materialsFee'), ['taxClassKey' => $feeClass->key, 'advisedBy' => self::ADVICE], $this->withCourseTag($course, $as))->assertStatus(200);
        $member = $this->member();
        $this->signAgreement($member);

        // 7.5% of 30.00 is 2.25; 6% of 8.00 is 0.48. 30.00 + 2.25 + 8.00 + 0.48.
        $this->quote('classSeat', $class)->assertJsonPath('lines.0.taxes.0.amount.amount', 225);
        $this->assertSame(['amount' => 4073, 'currency' => self::CURRENCY], self::withoutTags($this->callOperation('GET', $this->walkInPath($this->code($class)), headers: $this->signedIn(person: $member)[1])->assertStatus(200)->json('price')), 'the read of a walk-in code');
        // A visitor's seat: 7.5% of 45.00 is 3.375, 3.38. 45.00 + 3.38 + 8.00 + 0.48.
        $this->assertSame(5686, $this->answered($this->buyWith($class, null), 201, 'the purchase')->json('purchase.price.total.amount'));
        $this->assertSame(4073, $this->answered($this->registerWith($member, $class, null), 201, 'the saved method')->json('charge.amount.amount'));
    }

    public function test_a_line_priced_before_a_change_keeps_its_class_and_taxes_and_gives_back_at_them(): void
    {
        $event = $this->openClass(seats: 10, nonmember: 4000, member: 2500, materials: 800);
        [$seatClass, $feeClass] = $this->setApart($event);
        $member = $this->member();
        $this->signAgreement($member);
        $this->assertSame(3536, $this->answered($this->registerWith($member, $event, null), 201, 'the saved method')->json('charge.amount.amount'));
        $registration = $this->stored(Registration::class)->where('event_id', $event->id)->where('person_id', $member->id)->sole();
        $this->work();

        [, $as] = $this->signedIn([Permission::MoneyTaxClassEdit]);
        $this->callOperationFromRead('PUT', $this->eventPath($event, 'classSeat'), ['taxClassKey' => null], $this->withEventTag($event, $as))->assertStatus(200);
        $this->callOperationFromRead('PUT', $this->eventPath($event, 'materialsFee'), ['taxClassKey' => null], $this->withEventTag($event, $as))->assertStatus(200);

        $this->quote('classSeat', $event)->assertJsonPath('lines.0.taxes', []);
        $this->assertSame([[$seatClass->key, 188], [$feeClass->key, 48]], $this->pricedLinesOf($registration), 'the invoice keeps the class and the tax each line was priced with');
        $canceled = $this->callOperationFromRead('POST', '/api/v1/eventRegistrations/'.$registration->public_id.'/cancel', ['reason' => 'I cannot come after all.'], $this->signedIn(person: $member)[1])->assertStatus(200);
        $this->assertSame(3536, $canceled->json('givenBack.amount'), 'The cancel gives back the tax at the rates it was charged.');
    }

    public function test_a_repeat_of_a_general_event_carries_its_classes_and_their_advice(): void
    {
        $event = $this->openClass(seats: 10, nonmember: 4000, member: 2500, materials: 800);
        [$seatClass, $feeClass] = $this->setApart($event);
        $stored = $this->stored(Event::class)->whereKey($event->id)->sole();

        $repeats = $this->app->make(EventRepeats::class)->repeat($stored, RecurrenceFrequency::Weekly, 1, [], [], 3, null);

        $this->assertIsArray($repeats);
        foreach ($repeats as $repeat) {
            $this->assertSame([$seatClass->key, self::ADVICE, $feeClass->key, self::ADVICE], array_values((array) DB::table('pricing_levels')->where('event_id', $repeat->id)->first(['seat_tax_class_key', 'seat_tax_class_advised_by', 'materials_fee_tax_class_key', 'materials_fee_tax_class_advised_by'])));
            // 7.5% of the member's 25.00 is 1.88, as at the event repeated.
            $this->quote('classSeat', $repeat)->assertJsonPath('lines.0.taxes.0.amount.amount', 188);
        }
    }

    public function test_the_lines_set_apart_are_given_to_a_reader_of_the_tax_table_and_left_out_for_anyone_else(): void
    {
        $event = $this->openClass(materials: 800);
        [$class, $course] = $this->classOfCourse();
        [$seatClass, $feeClass] = $this->setApart($event);
        [, $as] = $this->signedIn([Permission::MoneyTaxClassEdit]);
        $this->callOperationFromRead('PUT', $this->coursePath($course, 'materialsFee'), ['taxClassKey' => $feeClass->key, 'advisedBy' => self::ADVICE], $this->withCourseTag($course, $as))->assertStatus(200);
        [, $taxReader] = $this->signedIn([Permission::EventsEventView, Permission::EventsEventPublisherView, Permission::EventsCourseView, Permission::MoneyTaxTableView]);
        [, $eventsAdmin] = $this->signedIn([Permission::EventsEventView, Permission::EventsEventPublisherView, Permission::EventsCourseView]);
        $plain = $this->callOperation('GET', '/api/v1/events/'.$this->openClass()->public_id, headers: $taxReader)->assertStatus(200);

        $this->callOperation('GET', '/api/v1/events/'.$event->public_id, headers: $taxReader)->assertStatus(200)
            ->assertJsonPath('taxClasses', [['lineType' => 'classSeat', 'taxClassKey' => $seatClass->key, 'pricingLevelId' => $this->levelIdOf('event_id', $event->id)], ['lineType' => 'materialsFee', 'taxClassKey' => $feeClass->key, 'pricingLevelId' => $this->levelIdOf('event_id', $event->id)]]);
        $this->assertSame([], $plain->json('taxClasses'), 'An event with no line set apart gives none.');
        $read = $this->callOperation('GET', '/api/v1/events/'.$class->public_id, headers: $taxReader)->assertStatus(200);
        $this->assertArrayNotHasKey('taxClasses', (array) $read->json(), 'A class gives none of its own, and leaves the field out: its course answers it.');
        $this->callOperation('GET', '/api/v1/courses/'.$course->public_id, headers: $taxReader)->assertStatus(200)
            ->assertJsonPath('taxClasses', [['lineType' => 'materialsFee', 'taxClassKey' => $feeClass->key, 'pricingLevelId' => $this->levelIdOf('course_id', $course->id)]]);
        $this->assertArrayNotHasKey('taxClasses', (array) $this->callOperation('GET', '/api/v1/events/'.$event->public_id, headers: $eventsAdmin)->assertStatus(200)->json());
        $this->assertArrayNotHasKey('taxClasses', (array) $this->callOperation('GET', '/api/v1/courses/'.$course->public_id, headers: $eventsAdmin)->assertStatus(200)->json());
    }

    /**
     * Set a general event's seat apart in a class taxed at the seat's rate and its materials fee in one
     * taxed at the fee's, through the operation.
     *
     * @param  Event  $event  The event.
     * @return array{0: TaxClass, 1: TaxClass} The seat's class and the fee's.
     */
    private function setApart(Event $event): array
    {
        $seatClass = $this->pricing->taxClass(['Sales tax' => self::SEAT_RATE]);
        $feeClass = $this->pricing->taxClass(['Use tax' => self::FEE_RATE]);
        [, $as] = $this->signedIn([Permission::MoneyTaxClassEdit]);
        $this->callOperationFromRead('PUT', $this->eventPath($event, 'classSeat'), ['taxClassKey' => $seatClass->key, 'advisedBy' => self::ADVICE], $this->withEventTag($event, $as))->assertStatus(200);
        $this->callOperationFromRead('PUT', $this->eventPath($event, 'materialsFee'), ['taxClassKey' => $feeClass->key, 'advisedBy' => self::ADVICE], $this->withEventTag($event, $as))->assertStatus(200);

        return [$seatClass, $feeClass];
    }

    /**
     * A published class ten days from now of a course of its own, a member's seat at 30.00, a nonmember's at
     * 45.00 and a materials fee of 8.00.
     *
     * @return array{0: Event, 1: Course} The class and its course.
     */
    private function classOfCourse(): array
    {
        $facts = $this->ground->twoPriceCourse($this->money(3000), $this->money(4500), $this->money(800));
        $course = $this->app->make(Courses::class)->record($facts->id);
        $this->assertInstanceOf(Course::class, $course);

        return [$this->events->twoPriceClass($this->ground->area(), $this->category, $facts, $this->at(10)), $course];
    }

    /**
     * The public id of the one pricing level of an event or a course.
     *
     * @param  string  $owner  `event_id` or `course_id`.
     * @param  int  $key  The owner's row key.
     */
    private function levelIdOf(string $owner, int $key): string
    {
        return (string) DB::table('pricing_levels')->where($owner, $key)->value('public_id');
    }

    /**
     * The path that sets one of an event's lines apart.
     *
     * @param  Event  $event  The event.
     * @param  string  $lineType  The type of line.
     */
    private function eventPath(Event $event, string $lineType): string
    {
        return '/api/v1/events/'.$event->public_id.'/lineTypes/'.$lineType.'/taxClass';
    }

    /**
     * The path that sets one of a course's lines apart.
     *
     * @param  Course  $course  The course.
     * @param  string  $lineType  The type of line.
     */
    private function coursePath(Course $course, string $lineType): string
    {
        return '/api/v1/courses/'.$course->public_id.'/lineTypes/'.$lineType.'/taxClass';
    }

    /**
     * A caller's headers with the tag of an event as they read it now: a person signed in reads a published
     * event.
     *
     * @param  Event  $event  The event.
     * @param  array<string, string>  $headers  The caller's headers.
     * @return array<string, string>
     */
    private function withEventTag(Event $event, array $headers): array
    {
        return $this->withTagOf('/api/v1/events/'.$event->public_id, $headers);
    }

    /**
     * A caller's headers with the tag of a course as they read it now: a person signed in reads a course
     * for everyone.
     *
     * @param  Course  $course  The course.
     * @param  array<string, string>  $headers  The caller's headers.
     * @return array<string, string>
     */
    private function withCourseTag(Course $course, array $headers): array
    {
        return $this->withTagOf('/api/v1/courses/'.$course->public_id, $headers);
    }

    /**
     * The public price quote of one line of an event, for nobody named.
     *
     * @param  string  $type  The type of line.
     * @param  Event  $event  The event.
     * @return TestResponse<Response>
     */
    private function quote(string $type, Event $event): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/quotePrice', ['type' => $type, 'thingId' => $event->public_id])->assertStatus(200);
    }

    /**
     * The path that reads a walk-in code with its secret.
     *
     * @param  array{id: string, secret: string}  $code  The code.
     */
    private function walkInPath(array $code): string
    {
        return '/api/v1/eventWalkInCodes/'.$code['id'].'?secret='.urlencode($code['secret']);
    }

    /**
     * Each invoice line of a registration, in order, with the class it was priced in and the tax it carries.
     *
     * @param  Registration  $registration  The registration.
     * @return list<array{0: ?string, 1: int}>
     */
    private function pricedLinesOf(Registration $registration): array
    {
        $lines = [];
        foreach ($this->stored(InvoiceLine::class)->where('for_record', $registration->public_id)->orderBy('id')->get() as $line) {
            $lines[] = [$line->tax_class_key, (int) $this->stored(InvoiceLineTax::class)->where('invoice_line_id', $line->id)->sum('amount')];
        }

        return $lines;
    }
}

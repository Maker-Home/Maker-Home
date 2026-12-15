<?php

declare(strict_types=1);

namespace Tests\Feature\Pricing;

use App\Contracts\Pricing\PriceQuotes;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\TokenScope;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\InvoiceLineTax;
use App\Models\Pricing\TaxClass;
use App\Models\Programs\Program;
use App\Models\Registrations\Registration;
use App\Models\Sessions\PricingLevel;
use App\Models\Sessions\Session;
use App\Services\Pricing\PricingQuotes;
use App\Services\Programs\Programs;
use App\Support\Purchases\PurchasesSettings;
use App\Support\RateLimits\RateLimitSettings;
use Database\Fixtures\PricingFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Registrations\WalkInsTestCase;

/**
 * Setting a program's lines apart in a tax class for every session of it (docs/design.md PAY-66, PAY-67,
 * PAY-72, EVT-1): setProgramTaxClass, the tax table's own operation for them, under the treasurer's
 * permission with a standing reauthentication and on advice where the class is taxed, which the row and its
 * audit entry keep, taking the tag of the program from a caller who reads it. A session's lines are its
 * program's, a class's and an event's alike. Every place a session's seat or materials fee is priced taxes
 * it by its program's class: the price quote, the read of a walk-in code, a purchase held at the checkout, a
 * charge of the saved method and an admin's registration left as an invoice; a line priced before a change
 * keeps its class and its taxes, and gives back at them. The clock stands still, at
 * noon of the test's day. Every tax is worked by hand in whole minor units in a comment beside its
 * assertion.
 */
final class ProgramTaxClassOperationsTest extends WalkInsTestCase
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
        $this->swap(PriceQuotes::class, $this->app->make(PricingQuotes::class));
        $this->settings->set(RateLimitSettings::perSource(RateLimitClass::PublicWriting), 1000);
        $this->settings->set(PurchasesSettings::OPEN_PER_ADDRESS, 1000);
        $this->pricing = $this->app->make(PricingFixture::class);
    }

    public function test_each_line_of_a_program_is_set_apart_for_every_class_of_it_only_on_advice_which_its_row_and_audit_entry_keep(): void
    {
        [$class, $program] = $this->classOfProgram();
        $taxed = $this->pricing->taxClass(['Sales tax' => self::SEAT_RATE]);
        [$treasurer, $as] = $this->signedIn([Permission::MoneyTaxClassEdit]);

        foreach (['classSeat' => ['seat_tax_class_key', 'seat_tax_class_advised_by'], 'materialsFee' => ['materials_fee_tax_class_key', 'materials_fee_tax_class_advised_by']] as $type => [$keyColumn, $adviceColumn]) {
            $path = $this->programPath($program, $type);
            $this->callOperationFromRead('PUT', $path, ['taxClassKey' => $taxed->key], $this->withProgramTag($program, $as))
                ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['advisedBy']]]);
            $this->assertNull($this->stored(PricingLevel::class)->where('program_id', $program->id)->value($keyColumn));

            $response = $this->callOperationFromRead('PUT', $path, ['taxClassKey' => $taxed->key, 'advisedBy' => self::ADVICE], $this->withProgramTag($program, $as));

            $response->assertStatus(200);
            $this->assertSame('no-store', $response->headers->get('Cache-Control'));
            $stored = $this->stored(PricingLevel::class)->where('program_id', $program->id)->sole();
            $this->assertSame([$taxed->key, self::ADVICE], [$stored->{$keyColumn}, $stored->{$adviceColumn}], $type);
            $entry = DB::table('audit_entries')->where('record_type', 'pricingLevel')->where('record_public_id', $stored->public_id)->orderByDesc('id')->first();
            $this->assertNotNull($entry);
            $this->assertSame([$treasurer->public_id, 'setProgramTaxClass'], [$entry->actor_person_id, $entry->operation_id], $type);
        }
        // The class keeps no level of its own: its lines are its program's. 7.5% of the member's 30.00 is 2.25;
        // of the fee's 8.00, 0.60.
        $this->assertFalse(DB::table('pricing_levels')->where('session_id', $class->id)->exists());
        $this->quote('classSeat', $class)->assertJsonPath('lines.0.taxes.0.amount.amount', 225);
        $this->quote('materialsFee', $class)->assertJsonPath('lines.0.taxes.0.amount.amount', 60);

        $this->callOperationFromRead('PUT', $this->programPath($program, 'materialsFee'), ['taxClassKey' => null, 'advisedBy' => self::ADVICE], $this->withProgramTag($program, $as))->assertStatus(200);
        $this->callOperation('GET', '/api/v1/programs/'.$program->public_id, headers: $as)->assertStatus(200)->assertJsonPath('taxClasses', [['lineType' => 'classSeat', 'taxClassKey' => $taxed->key, 'pricingLevelId' => $this->levelIdOf('program_id', $program->id)]]);
        $this->assertSame([null, null], array_values((array) DB::table('pricing_levels')->where('program_id', $program->id)->first(['materials_fee_tax_class_key', 'materials_fee_tax_class_advised_by'])));
        $this->quote('materialsFee', $class)->assertJsonPath('lines.0.taxes', []);
    }

    public function test_an_untaxed_class_needs_no_advice_and_each_refusal_names_its_field_and_writes_nothing(): void
    {
        [$class, $program] = $this->classOfProgram();
        $untaxed = $this->pricing->taxClass(taxed: false);
        [, $as] = $this->signedIn([Permission::MoneyTaxClassEdit]);
        $seat = $this->programPath($program, 'classSeat');

        $this->callOperationFromRead('PUT', $seat, ['taxClassKey' => 'noSuchClass'], $this->withProgramTag($program, $as))
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference')->assertJsonPath('error.message', 'There is no tax class with that key.')->assertJsonStructure(['error' => ['fields' => ['taxClassKey']]]);
        $this->callOperationFromRead('PUT', $this->programPath($program, 'membershipTerm'), ['taxClassKey' => $untaxed->key], $this->withProgramTag($program, $as))
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonPath('error.message', 'A program\'s own lines are its seat and its materials fee.')->assertJsonStructure(['error' => ['fields' => ['lineType']]]);
        $this->callOperationFromRead('PUT', '/api/v1/programs/'.$this->unknownId()->value.'/lineTypes/classSeat/taxClass', ['taxClassKey' => $untaxed->key], $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperationFromRead('PUT', $this->programPath($program, 'noSuchType'), ['taxClassKey' => $untaxed->key], $this->withProgramTag($program, $as))->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperationFromRead('PUT', $seat, ['taxClassKey' => $untaxed->key, 'advice' => 'Typed under another name.'], $this->withProgramTag($program, $as))->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['advice']]]);
        $this->callOperationFromRead('PUT', $seat, [], $this->withProgramTag($program, $as))->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['taxClassKey']]]);
        $this->callOperationFromRead('PUT', $seat, ['taxClassKey' => "{$untaxed->key}\n"], $this->withProgramTag($program, $as))->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['taxClassKey']]]);
        $this->assertFalse(DB::table('pricing_levels')->where('session_id', $class->id)->exists());
        $this->assertSame([null, null], array_values((array) DB::table('pricing_levels')->where('program_id', $program->id)->first(['seat_tax_class_key', 'materials_fee_tax_class_key'])));

        $this->callOperationFromRead('PUT', $seat, ['taxClassKey' => $untaxed->key], $this->withProgramTag($program, $as))->assertStatus(200);
        $this->assertSame([$untaxed->key, null], array_values((array) DB::table('pricing_levels')->where('program_id', $program->id)->first(['seat_tax_class_key', 'seat_tax_class_advised_by'])));
        $entries = $this->auditEntries();
        $this->callOperationFromRead('PUT', $seat, ['taxClassKey' => $untaxed->key], $this->withProgramTag($program, $as))->assertStatus(200);
        $this->assertSame($entries, $this->auditEntries(), 'A setting that changes nothing writes nothing.');
    }

    public function test_only_the_tax_tables_managers_set_a_line_apart_with_the_full_scope_and_a_standing_reauthentication(): void
    {
        [, $program] = $this->classOfProgram();
        $class = $this->pricing->taxClass(taxed: false);
        [, $admin] = $this->signedIn([Permission::SystemIntegrationKeyCreate, Permission::SystemIntegrationKeyDelete, Permission::SystemIntegrationKeyEdit, Permission::SystemIntegrationKeyReplace, Permission::EventsSessionCancel, Permission::EventsSessionCreate, Permission::EventsSessionEdit, Permission::EventsSessionPublish, Permission::EventsSessionRepeat, Permission::EventsSessionAreaView, Permission::EventsSessionChangeRequestListView, Permission::EventsSessionPublisherEdit, Permission::EventsProgramCreate, Permission::EventsProgramDelete, Permission::EventsProgramEdit, Permission::EventsProgramInstructorCreate, Permission::EventsProgramInstructorDelete]);
        $keyBody = ['name' => 'Key '.$this->ids->next()->value, 'expiresAt' => now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z'), 'permissions' => [Permission::EventsSessionCancel, Permission::EventsSessionCreate, Permission::EventsSessionEdit, Permission::EventsSessionPublish, Permission::EventsSessionRepeat, Permission::EventsSessionAreaView, Permission::EventsSessionChangeRequestListView, Permission::EventsSessionPublisherEdit->value, Permission::EventsProgramCreate, Permission::EventsProgramDelete, Permission::EventsProgramEdit, Permission::EventsProgramInstructorCreate, Permission::EventsProgramInstructorDelete->value]];
        $key = ['MH-Integration-Key' => (string) $this->callOperationFromRead('POST', '/api/v1/integrationKeys', $keyBody, $admin)->assertStatus(201)->json('key')];
        [, $viewer] = $this->signedIn([Permission::MoneyTaxTableView]);
        [$holder] = $this->signedIn([Permission::MoneyTaxClassEdit]);
        $narrowed = $this->callers->withPersonalToken($holder, [TokenScope::MoneyRead, TokenScope::RolePowers])['headers'];
        [, $as] = $this->signedIn([Permission::MoneyTaxClassEdit]);
        $body = ['taxClassKey' => $class->key];

        $path = $this->programPath($program, 'classSeat');
        $this->callOperationFromRead('PUT', $path, $body)->assertStatus(401);
        foreach (['a key that manages sessions and programs' => $key, 'a reader of the tax table' => $viewer, 'an events admin' => $admin] as $who => $headers) {
            $this->callOperationFromRead('PUT', $path, $body, $headers)
                ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'money.taxClass.edit');
        }
        $this->callOperationFromRead('PUT', $path, $body, $narrowed)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->reauthentications->given = false;
        $this->callOperationFromRead('PUT', $path, $body, $as)->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->reauthentications->given = true;

        $this->assertNull($this->stored(PricingLevel::class)->where('program_id', $program->id)->value('seat_tax_class_key'));
    }

    public function test_a_reader_of_the_record_sends_its_tag_is_answered_the_record_with_its_new_tag_and_one_who_cannot_read_it_is_refused(): void
    {
        [, $program] = $this->classOfProgram();
        [, $retiredProgram] = $this->classOfProgram();
        $this->app->make(Programs::class)->retire($retiredProgram);
        $class = $this->pricing->taxClass(taxed: false);
        $other = $this->pricing->taxClass(taxed: false);
        // A nonmember who keeps the tax table reads a program not retired, and not a retired one.
        [, $treasurer] = $this->signedIn([Permission::MoneyTaxClassEdit]);
        [$path, $next, $read] = [$this->programPath($program, 'classSeat'), $this->programPath($program, 'materialsFee'), '/api/v1/programs/'.$program->public_id];

        $level = $this->levelIdOf('program_id', $program->id);
        $tagged = $this->withTagOf($read, $treasurer);
        $this->assertArrayHasKey('If-Match', $tagged, 'Its reader is given a tag.');
        $this->callOperation('PUT', $path, ['taxClassKey' => $class->key], $treasurer)->assertStatus(428)->assertJsonPath('error.code', 'ifMatchNeeded');
        $set = $this->callOperation('PUT', $path, ['taxClassKey' => $class->key], $tagged)->assertStatus(200)->assertJsonPath('taxClasses', [['lineType' => 'classSeat', 'taxClassKey' => $class->key, 'pricingLevelId' => $level]]);
        $this->assertSame('no-store', $set->headers->get('Cache-Control'));
        $after = $this->callOperation('GET', $read, headers: $treasurer)->assertStatus(200);
        $this->assertSame([(string) $after->headers->get('ETag'), (string) $after->headers->get('ETag')], [$set->json('etag'), (string) $set->headers->get('ETag')], 'It is answered as its read now gives it.');
        $this->assertNotSame($tagged['If-Match'], $set->json('etag'), 'With a new tag.');
        $this->callOperation('PUT', $path, ['taxClassKey' => $other->key], $tagged)->assertStatus(412)->assertJsonPath('error.code', 'changedSinceRead');
        // The next write of the record is made from the tag answered, with no read between.
        $this->callOperation('PUT', $next, ['taxClassKey' => $other->key], [...$treasurer, 'If-Match' => (string) $set->json('etag')])->assertStatus(200)
            ->assertJsonPath('taxClasses', [['lineType' => 'classSeat', 'taxClassKey' => $class->key, 'pricingLevelId' => $level], ['lineType' => 'materialsFee', 'taxClassKey' => $other->key, 'pricingLevelId' => $level]]);
        // Who may set the line and not read the record drew no version, and may not write what they are not
        // given: they are refused naming the read's permission, and nothing is written.
        $entries = $this->auditEntries();
        $this->callOperationFromRead('PUT', $this->programPath($retiredProgram, 'classSeat'), ['taxClassKey' => $class->key], $treasurer)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertSame($entries, $this->auditEntries());
        $this->assertSame([null, null], array_values((array) DB::table('pricing_levels')->where('program_id', $retiredProgram->id)->first(['seat_tax_class_key', 'materials_fee_tax_class_key'])));
        $this->assertSame([$class->key, $other->key], array_values((array) DB::table('pricing_levels')->where('program_id', $program->id)->first(['seat_tax_class_key', 'materials_fee_tax_class_key'])));
    }

    public function test_an_event_s_seat_and_fee_are_taxed_by_its_programs_classes_wherever_they_are_priced(): void
    {
        $session = $this->openClass(seats: 10, nonmember: 4000, member: 2500, materials: 800);
        [$seatClass, $feeClass] = $this->setApart($session);
        $member = $this->member();
        $this->signAgreement($member);
        $visitor = $this->nonmemberWithCard();

        // The member's seat: 7.5% of 25.00 is 1.875, 1.88. The fee: 6% of 8.00 is 0.48. 25.00 + 1.88 + 8.00 + 0.48.
        $this->quote('classSeat', $session)->assertJsonPath('lines.0.taxes.0.amount.amount', 188);
        $this->quote('materialsFee', $session)->assertJsonPath('lines.0.taxes.0.amount.amount', 48);
        $this->assertSame(['amount' => 3536, 'currency' => self::CURRENCY], self::withoutTags($this->callOperation('GET', $this->walkInPath($this->code($session)), headers: $this->signedIn(person: $member)[1])->assertStatus(200)->json('price')), 'the read of a walk-in code');
        // A visitor's seat: 7.5% of 40.00 is 3.00. 40.00 + 3.00 + 8.00 + 0.48.
        $opened = $this->answered($this->buyWith($session, null), 201, 'the purchase held at the checkout');
        $this->assertSame(5148, $opened->json('purchase.price.total.amount'), 'the purchase held at the checkout');
        $charged = $this->answered($this->registerWith($member, $session, null), 201, 'the saved method');
        $this->assertSame(3536, $charged->json('charge.amount.amount'), 'the saved method is charged the taxed seat and fee');
        $this->assertSame([[$seatClass->key, 188], [$feeClass->key, 48]], $this->pricedLinesOf($this->stored(Registration::class)->where('session_id', $session->id)->where('person_id', $member->id)->sole()), 'the charged invoice keeps each line\'s class and tax');

        [, $admin] = $this->signedIn([Permission::EventsSessionPurchaseDelete, Permission::EventsRegistrationCreate, Permission::MembersPersonView, Permission::MembersPersonPhotoView]);
        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/registrations', ['personId' => $visitor->public_id, 'reason' => 'Registered at the desk.', 'withoutCharge' => false], [...$admin, 'Idempotency-Key' => 'admin-'.$this->unknownId()->value])->assertStatus(201);
        $this->assertSame([[$seatClass->key, 300], [$feeClass->key, 48]], $this->pricedLinesOf($this->stored(Registration::class)->where('session_id', $session->id)->where('person_id', $visitor->id)->sole()), 'an admin\'s registration is invoiced at each line\'s class');
    }

    public function test_a_classs_seat_and_fee_are_taxed_by_its_programs_classes_wherever_they_are_priced(): void
    {
        [$class, $program] = $this->classOfProgram();
        $seatClass = $this->pricing->taxClass(['Sales tax' => self::SEAT_RATE]);
        $feeClass = $this->pricing->taxClass(['Use tax' => self::FEE_RATE]);
        [, $as] = $this->signedIn([Permission::MoneyTaxClassEdit]);
        $this->callOperationFromRead('PUT', $this->programPath($program, 'classSeat'), ['taxClassKey' => $seatClass->key, 'advisedBy' => self::ADVICE], $this->withProgramTag($program, $as))->assertStatus(200);
        $this->callOperationFromRead('PUT', $this->programPath($program, 'materialsFee'), ['taxClassKey' => $feeClass->key, 'advisedBy' => self::ADVICE], $this->withProgramTag($program, $as))->assertStatus(200);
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
        $session = $this->openClass(seats: 10, nonmember: 4000, member: 2500, materials: 800);
        [$seatClass, $feeClass] = $this->setApart($session);
        $member = $this->member();
        $this->signAgreement($member);
        $this->assertSame(3536, $this->answered($this->registerWith($member, $session, null), 201, 'the saved method')->json('charge.amount.amount'));
        $registration = $this->stored(Registration::class)->where('session_id', $session->id)->where('person_id', $member->id)->sole();
        $this->work();

        [, $as] = $this->signedIn([Permission::MoneyTaxClassEdit]);
        $program = $this->programOf($session);
        $this->callOperationFromRead('PUT', $this->programPath($program, 'classSeat'), ['taxClassKey' => null], $this->withProgramTag($program, $as))->assertStatus(200);
        $this->callOperationFromRead('PUT', $this->programPath($program, 'materialsFee'), ['taxClassKey' => null], $this->withProgramTag($program, $as))->assertStatus(200);

        $this->quote('classSeat', $session)->assertJsonPath('lines.0.taxes', []);
        $this->assertSame([[$seatClass->key, 188], [$feeClass->key, 48]], $this->pricedLinesOf($registration), 'the invoice keeps the class and the tax each line was priced with');
        $canceled = $this->callOperationFromRead('POST', '/api/v1/registrations/'.$registration->public_id.'/cancel', ['reason' => 'I cannot come after all.'], $this->signedIn(person: $member)[1])->assertStatus(200);
        $this->assertSame(3536, $canceled->json('givenBack.amount'), 'The cancel gives back the tax at the rates it was charged.');
    }

    public function test_the_lines_set_apart_are_given_to_a_reader_of_the_tax_table_and_left_out_for_anyone_else(): void
    {
        [$class, $program] = $this->classOfProgram();
        [, $plainProgram] = $this->classOfProgram();
        $feeClass = $this->pricing->taxClass(['Use tax' => self::FEE_RATE]);
        [, $as] = $this->signedIn([Permission::MoneyTaxClassEdit]);
        $this->callOperationFromRead('PUT', $this->programPath($program, 'materialsFee'), ['taxClassKey' => $feeClass->key, 'advisedBy' => self::ADVICE], $this->withProgramTag($program, $as))->assertStatus(200);
        [, $taxReader] = $this->signedIn([Permission::EventsSessionView, Permission::EventsSessionPublisherView, Permission::EventsProgramView, Permission::MoneyTaxTableView]);
        [, $sessionsAdmin] = $this->signedIn([Permission::EventsSessionView, Permission::EventsSessionPublisherView, Permission::EventsProgramView]);

        $this->callOperation('GET', '/api/v1/programs/'.$program->public_id, headers: $taxReader)->assertStatus(200)
            ->assertJsonPath('taxClasses', [['lineType' => 'materialsFee', 'taxClassKey' => $feeClass->key, 'pricingLevelId' => $this->levelIdOf('program_id', $program->id)]]);
        $this->assertSame([], $this->callOperation('GET', '/api/v1/programs/'.$plainProgram->public_id, headers: $taxReader)->assertStatus(200)->json('taxClasses'), 'A program with no line set apart gives none.');
        $read = $this->callOperation('GET', '/api/v1/sessions/'.$class->public_id, headers: $taxReader)->assertStatus(200);
        $this->assertArrayNotHasKey('taxClasses', (array) $read->json(), 'A session gives none of its own: its program answers them.');
        $this->assertArrayNotHasKey('taxClasses', (array) $this->callOperation('GET', '/api/v1/programs/'.$program->public_id, headers: $sessionsAdmin)->assertStatus(200)->json());
    }

    /**
     * Set the seat of a session's program apart in a class taxed at the seat's rate and its materials fee in
     * one taxed at the fee's, through the operation.
     *
     * @param  Session  $session  The session.
     * @return array{0: TaxClass, 1: TaxClass} The seat's class and the fee's.
     */
    private function setApart(Session $session): array
    {
        $program = $this->programOf($session);
        $seatClass = $this->pricing->taxClass(['Sales tax' => self::SEAT_RATE]);
        $feeClass = $this->pricing->taxClass(['Use tax' => self::FEE_RATE]);
        [, $as] = $this->signedIn([Permission::MoneyTaxClassEdit]);
        $this->callOperationFromRead('PUT', $this->programPath($program, 'classSeat'), ['taxClassKey' => $seatClass->key, 'advisedBy' => self::ADVICE], $this->withProgramTag($program, $as))->assertStatus(200);
        $this->callOperationFromRead('PUT', $this->programPath($program, 'materialsFee'), ['taxClassKey' => $feeClass->key, 'advisedBy' => self::ADVICE], $this->withProgramTag($program, $as))->assertStatus(200);

        return [$seatClass, $feeClass];
    }

    /**
     * A published session ten days from now of a program of its own, a member's seat at 30.00, a nonmember's at
     * 45.00 and a materials fee of 8.00.
     *
     * @return array{0: Session, 1: Program} The class and its program.
     */
    private function classOfProgram(): array
    {
        $details = $this->ground->twoPriceProgram($this->money(3000), $this->money(4500), $this->money(800));
        $program = $this->app->make(Programs::class)->record($details->id);
        $this->assertInstanceOf(Program::class, $program);

        return [$this->sessions->twoPriceClass($this->ground->area(), $this->category, $details, $this->at(10)), $program];
    }

    /**
     * The public id of the one pricing level of a session or a program.
     *
     * @param  string  $owner  `session_id` or `program_id`.
     * @param  int  $key  The owner's row key.
     */
    private function levelIdOf(string $owner, int $key): string
    {
        return (string) DB::table('pricing_levels')->where($owner, $key)->value('public_id');
    }

    /**
     * The path that sets one of a program's lines apart.
     *
     * @param  Program  $program  The program.
     * @param  string  $lineType  The type of line.
     */
    private function programPath(Program $program, string $lineType): string
    {
        return '/api/v1/programs/'.$program->public_id.'/lineTypes/'.$lineType.'/taxClass';
    }

    /**
     * A caller's headers with the tag of a program as they read it now: a person signed in reads a program
     * for everyone.
     *
     * @param  Program  $program  The program.
     * @param  array<string, string>  $headers  The caller's headers.
     * @return array<string, string>
     */
    private function withProgramTag(Program $program, array $headers): array
    {
        return $this->withTagOf('/api/v1/programs/'.$program->public_id, $headers);
    }

    /**
     * The public price quote of one line of a session, for nobody named.
     *
     * @param  string  $type  The type of line.
     * @param  Session  $session  The session.
     * @return TestResponse<Response>
     */
    private function quote(string $type, Session $session): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/quotePrice', ['type' => $type, 'thingId' => $session->public_id])->assertStatus(200);
    }

    /**
     * The path that reads a walk-in code with its secret.
     *
     * @param  array{id: string, secret: string}  $code  The code.
     */
    private function walkInPath(array $code): string
    {
        return '/api/v1/walkInCodes/'.$code['id'].'?secret='.urlencode($code['secret']);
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

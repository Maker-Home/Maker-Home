<?php

declare(strict_types=1);

namespace Tests\Feature\Joining;

use App\Contracts\Memberships\MembershipStatuses;
use App\Contracts\People\PersonRepository;
use App\Contracts\People\SignInAddressRepository;
use App\Enums\Agreements\AgreementSigningPlace;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Integrations\PluginState;
use App\Enums\Memberships\MembershipStatus;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Enums\Purchases\PurchaseState;
use App\Jobs\Ledger\SendLedgerNotice;
use App\Jobs\SignInPages\SendSetUpLink;
use App\Models\Agreements\AgreementSignature;
use App\Models\Documents\Document;
use App\Models\Imports\ImportLink;
use App\Models\Integrations\PluginRecord;
use App\Models\Joining\MembershipPurchase;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\Payment;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Models\Purchases\Purchase;
use App\Services\Billing\BillingDays;
use App\Services\Documents\DocumentRepository;
use App\Services\Ledger\LedgerReader;
use App\Services\Memberships\MembershipDays;
use App\Services\Payments\PaymentMethods;
use App\Services\Purchases\Purchases;
use App\Services\SignInPages\LinkLandings;
use App\Support\Documents\DocumentChange;
use App\Support\Joining\JoiningSettings;
use App\Support\People\NewPerson;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\SignInPages\SignInPagesUrls;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\Agreements\TestAgreements;
use Tests\Support\FirstParty\MarkedFrontends;
use Tests\Support\RateLimits\GuessesCountedOnce;
use Tests\Support\TableText;

/**
 * Joining online (docs/design.md MEM-4, MEM-5, D224): a visitor with no record joins and pays, and one
 * payment makes one member in good standing; an address on file stops the form before anything is made,
 * and is written as a refused credential and counted once, as a failure of the class;
 * the agreements are signed before the payment, each at its own moment.
 */
final class JoinOnlineTest extends JoiningTestCase
{
    use GuessesCountedOnce;

    public function test_a_visitor_who_signs_and_pays_becomes_one_member_in_good_standing_with_a_saved_card(): void
    {
        $plan = $this->fixture->plan();
        $body = $this->visitor(['phone' => '+1 555 0100']);
        $started = $this->join($plan, $body)->assertStatus(201)->assertHeader('Cache-Control', 'no-store')
            ->assertJsonPath('purchase.type', 'membership')->assertJsonPath('purchase.state', 'open')
            ->assertJsonPath('purchase.subject.type', 'plan')->assertJsonPath('purchase.subject.id', $plan->public_id)
            ->assertJsonPath('purchase.price.total.amount', 2500)->assertJsonPath('purchase.savesMethod', true)
            ->assertJsonPath('purchase.agreements.0.documentId', $this->agreement->public_id)->assertJsonPath('purchase.agreements.0.required', true)
            ->assertJsonPath('purchase.agreements.0.signed', false);
        $purchaseId = (string) $started->json('purchase.id');
        $secret = (string) $started->json('secret');
        $this->assertSame([], $this->peopleAt($body['email']), 'Nobody is made before the payment.');
        $this->assertSame($plan->id, $this->stored(MembershipPurchase::class)->where('purchase_id', $this->purchase($purchaseId)->id)->value('plan_id'));

        $this->checkout($purchaseId, $secret)->assertStatus(422)->assertJsonPath('error.code', 'agreementNeeded')
            ->assertJsonPath('error.fields.'.$this->agreement->public_id, 'This agreement is to be read and signed first.');
        $signedAt = $this->app->make(MembershipDays::class)->now();
        $this->signAll($purchaseId, $secret);
        $this->travel(5)->minutes();
        [$checkoutId, $checkoutSecret] = $this->payFor($purchaseId, $secret);

        $people = $this->peopleAt($body['email']);
        $this->assertCount(1, $people, 'One person is made.');
        $person = $people[0];
        $this->assertSame(['Sample Joiner', 'Sample Joiner'], [$person->legal_name, $person->display_name], 'Left out, the display name is a copy of the legal name.');
        $signIn = $this->app->make(SignInAddressRepository::class)->findForPerson($person);
        $this->assertNotNull($signIn);
        $this->assertSame($body['email'], $signIn->value);
        $this->assertTrue($signIn->for_messages, 'The address typed is where their messages go and how they sign in.');
        $this->assertNull($signIn->confirmed_at, 'Nobody has shown yet that they receive at it.');
        $this->assertSame('+1 555 0100', $this->app->make(PersonRepository::class)->getPhone($person)?->value);
        $signature = $this->stored(AgreementSignature::class)->where('person_id', $person->id)->sole();
        $this->assertSame(AgreementSigningPlace::Joining, $signature->place);
        $this->assertSame($signedAt->format('Y-m-d H:i'), $signature->signed_at->format('Y-m-d H:i'), 'The signature keeps the moment it was given.');

        $membership = $this->stored(Membership::class)->where('person_id', $person->id)->sole();
        $this->assertSame($plan->id, $membership->plan_id);
        $purchase = $this->purchase($purchaseId);
        $this->assertSame(PurchaseState::Completed, $this->app->make(Purchases::class)->stateOf($purchase));
        $invoice = $this->stored(Invoice::class)->whereKey($purchase->invoice_id)->sole();
        $this->assertSame($person->id, $invoice->payer_person_id);
        $this->assertSame(0, $this->app->make(LedgerReader::class)->view($invoice)->owed());
        $this->assertSame(1, $this->stored(Payment::class)->where('payer_person_id', $person->id)->count());
        $this->assertSame(MembershipStatus::Good, $this->app->make(MembershipStatuses::class)->getStatusNow($person)->status, 'Paid and signed, the member is in good standing.');
        $this->assertSame($this->fixture->day(0), $this->app->make(BillingDays::class)->forMembership($membership)?->countedFrom, 'The day it was paid is the billing day.');
        $this->assertNotNull($this->app->make(PaymentMethods::class)->savedFor($person), 'The card entered is saved.');
        $this->callOperation('GET', '/api/v1/purchases/'.$purchaseId.'?secret='.urlencode($secret))->assertJsonPath('made.1.type', 'membership')
            ->assertJsonPath('made.1.id', $membership->public_id);

        $this->complete($checkoutId, $checkoutSecret)->assertStatus(202);
        $this->work();
        $this->assertCount(1, $this->peopleAt($body['email']), 'Paid twice, it is still one member.');
        $this->assertSame(1, $this->stored(Membership::class)->where('person_id', $person->id)->count());
    }

    public function test_a_visitor_who_joins_through_a_frontend_not_on_file_is_sent_the_set_up_link_to_land_on_it(): void
    {
        $frontends = $this->app->make(MarkedFrontends::class);
        $frontends->make();
        $this->travel(5)->seconds();
        $through = $frontends->make();
        $as = $through->headers();
        $body = $this->visitor();
        [$purchaseId, $secret] = $this->joined($this->fixture->plan(), $body, $as);
        $this->signAll($purchaseId, $secret);
        $begun = $this->checkout($purchaseId, $secret)->assertStatus(201);

        $this->complete((string) $begun->json('checkout.id'), (string) $begun->json('secret'), headers: $as)->assertStatus(202);
        $taken = 0;
        while (DB::table('jobs')->where('queue', $this->queue)->where('available_at', '<=', now()->getTimestamp())->exists()) {
            // As a worker takes them, so each job acts as the actor its payload names.
            [$exitCode, $output] = $this->runCommand('queue:work', ['--queue' => $this->queue, '--once' => true, '--sleep' => 0, '--tries' => 1]);
            $this->assertSame(0, $exitCode, $output);
            $this->assertLessThan(50, ++$taken, 'The job queue drains.');
        }

        $person = $this->peopleAt($body['email'])[0];
        $asked = [];
        foreach (DB::table('jobs')->where('payload', 'like', '%'.class_basename(SendSetUpLink::class).'%')->where('payload', 'like', '%'.$person->public_id.'%')->get() as $row) {
            $command = json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR)['data']['command'] ?? '';
            $job = is_string($command) ? unserialize($command, ['allowed_classes' => [SendSetUpLink::class]]) : null;
            if ($job instanceof SendSetUpLink) {
                $asked[] = $job->askedFrom;
            }
        }
        $this->assertSame([$through->origin], $asked, 'The charge is carried out in a worker, which carries the frontend the visitor joined through.');
        $this->assertSame($through->origin.SignInPagesUrls::FRONTEND_LINK, $this->app->make(LinkLandings::class)->landing($asked[0]));
    }

    public function test_a_new_member_is_sent_the_set_up_link_then_the_receipt_then_the_welcome_and_none_carries_what_was_typed(): void
    {
        $body = $this->visitor(['phone' => '+1 555 0142', 'emergencyContact' => ['name' => 'Sample Contact', 'phone' => '+1 555 0143']]);
        [$purchaseId, $secret] = $this->joined($this->fixture->plan(), $body);
        $this->signAll($purchaseId, $secret);
        $this->payFor($purchaseId, $secret);
        $person = $this->peopleAt($body['email'])[0];
        $payment = $this->stored(Payment::class)->where('payer_person_id', $person->id)->sole();

        $link = DB::table('jobs')->where('payload', 'like', '%'.class_basename(SendSetUpLink::class).'%')->where('payload', 'like', '%'.$person->public_id.'%')->value('id');
        $receipt = DB::table('jobs')->where('payload', 'like', '%'.class_basename(SendLedgerNotice::class).'%')->where('payload', 'like', '%'.$payment->public_id.'%')->value('id');
        $this->assertIsInt($link, 'The set-up link is asked for.');
        $this->assertIsInt($receipt, 'The receipt is asked for.');
        $this->assertLessThan($receipt, $link, 'The set-up link goes before the receipt.');
        $announced = array_map(static fn (array $hook): string => $hook[0]->value, $this->hooks->announced);
        $this->assertContains('membership.started', $announced, 'The start of the membership is announced, which sends the welcome.');
        $this->assertLessThan(array_search('membership.started', $announced, true), array_search('payment.succeeded', $announced, true), 'The welcome comes after the receipt.');

        foreach (['Sample Joiner', $body['email'], '+1 555 0142', 'Sample Contact'] as $typed) {
            $this->assertFalse(TableText::anyHolds(['jobs', 'hook_outbox'], $typed), 'No message is asked for with a value the visitor typed.');
        }
        $this->assertTrue(TableText::anyHolds(['contact_points'], '+1 555 0142'), 'What they typed is on their record.');
    }

    public function test_a_declined_card_makes_nobody_and_a_second_try_makes_one_member(): void
    {
        $body = $this->visitor();
        [$purchaseId, $secret] = $this->joined($this->fixture->plan(), $body);
        $this->signAll($purchaseId, $secret);

        [$checkoutId, $checkoutSecret] = $this->payFor($purchaseId, $secret, 'declined');

        $this->assertSame([], $this->peopleAt($body['email']), 'A declined card leaves no person.');
        $this->callOperation('POST', '/api/v1/checkouts/'.$checkoutId.'/retry', ['secret' => $checkoutSecret])->assertStatus(200);
        $this->complete($checkoutId, $checkoutSecret)->assertStatus(202);
        $this->work();
        $this->assertCount(1, $this->peopleAt($body['email']));
    }

    public function test_an_address_on_file_stops_the_form_before_anything_is_made(): void
    {
        $plan = $this->fixture->plan();
        $member = $this->people->withSignIn();
        $address = (string) $this->app->make(SignInAddressRepository::class)->findForPerson($member)?->value;
        $purchasesBefore = $this->stored(Purchase::class)->count();

        $this->join($plan, $this->visitor(['email' => strtoupper($address)]))->assertStatus(409)->assertJsonPath('error.code', 'accountExists')
            ->assertJsonPath('error.message', 'An account with this email address exists already. Sign in, with your password or a link sent to that address, and join as yourself.');

        $this->assertSame($purchasesBefore, $this->stored(Purchase::class)->count(), 'Nothing is made.');
        $this->assertCount(1, $this->peopleAt($address), 'No second record is made.');
    }

    public function test_an_address_on_file_is_written_once_and_counted_once_as_a_failure_of_the_class(): void
    {
        $plan = $this->fixture->plan();
        $onFile = (string) $this->app->make(SignInAddressRepository::class)->findForPerson($this->people->withSignIn())?->value;
        $address = $this->countGuessesOf(RateLimitClass::PublicWriting, [JoiningSettings::PURCHASES_PER_MINUTE => 100]);

        $this->assertEachGuessCountedOnce(
            $address,
            fn (): TestResponse => $this->join($plan, $this->visitor(['email' => $onFile])),
            [409, 'accountExists'],
            fn (): TestResponse => $this->join($plan, $this->visitor()),
            201,
            $onFile,
            fn (): int => $this->stored(Purchase::class)->count(),
        );
    }

    public function test_a_record_the_move_brought_with_no_sign_in_address_yet_is_on_file_and_an_address_nobody_proved_is_not(): void
    {
        $plan = $this->fixture->plan();
        $records = $this->app->make(PersonRepository::class);
        $broughtAddress = 'brought-'.bin2hex(random_bytes(5)).'@example.org';
        $brought = DB::transaction(fn (): Person => $records->create(new NewPerson('Sample Brought', email: $broughtAddress, emailConfirmed: true)));
        $this->bring($brought);
        $typedAtAClass = 'typed-'.bin2hex(random_bytes(5)).'@example.org';
        DB::transaction(fn (): Person => $records->create(new NewPerson('Sample Stranger', email: $typedAtAClass)));

        $this->join($plan, $this->visitor(['email' => $broughtAddress]))->assertStatus(409)->assertJsonPath('error.code', 'accountExists');
        $this->join($plan, $this->visitor(['email' => $typedAtAClass]))->assertStatus(201);
    }

    public function test_the_fourth_join_in_a_minute_from_one_caller_is_over_the_limit_whatever_the_answers_were(): void
    {
        $plan = $this->fixture->plan();
        $onFile = (string) $this->app->make(SignInAddressRepository::class)->findForPerson($this->people->withSignIn())?->value;

        $this->join($plan, $this->visitor(['email' => $onFile]))->assertStatus(409);
        $this->join($plan, $this->visitor())->assertStatus(201);
        $this->join($plan, $this->visitor(['dateOfBirth' => $this->people->bornYearsAgo(15)->format('Y-m-d')]))->assertStatus(422);

        $this->join($plan, $this->visitor())->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
    }

    public function test_a_visitor_under_18_is_told_to_come_with_a_guardian(): void
    {
        $body = $this->visitor(['dateOfBirth' => $this->people->bornYearsAgo(16)->format('Y-m-d')]);

        $this->join($this->fixture->plan(), $body)->assertStatus(422)->assertJsonPath('error.code', 'guardianNeeded')
            ->assertJsonPath('error.fields.dateOfBirth', 'A person under 18 joins with a parent or guardian.');
    }

    public function test_a_new_version_published_after_the_signing_still_records_the_version_signed(): void
    {
        $body = $this->visitor();
        [$purchaseId, $secret] = $this->joined($this->fixture->plan(), $body);
        $this->signAll($purchaseId, $secret);
        $this->travel(1)->minutes();
        $this->app->make(TestAgreements::class)->publish($this->agreement, 'The agreement\'s second text.');

        $this->payFor($purchaseId, $secret);

        $person = $this->peopleAt($body['email'])[0];
        $signature = $this->stored(AgreementSignature::class)->where('person_id', $person->id)->sole();
        $this->assertSame($this->app->make(TestAgreements::class)->findVersion($this->agreement, 1)?->id, $signature->document_version_id, 'The signature is of the version signed.');
    }

    public function test_an_agreement_narrowed_to_members_after_it_was_signed_is_dropped_from_the_join_which_places_the_membership(): void
    {
        $body = $this->visitor();
        [$purchaseId, $secret] = $this->joined($this->fixture->plan(), $body);
        $this->signAll($purchaseId, $secret);
        $this->assertInstanceOf(Document::class, $this->app->make(DocumentRepository::class)->change($this->agreement, new DocumentChange(true, new PeopleSetChoice(PeopleSetKey::GoodStanding)), null));

        $this->callOperation('GET', '/api/v1/purchases/'.$purchaseId.'?secret='.urlencode($secret))->assertStatus(200)->assertJsonPath('agreements', []);
        $this->callOperation('POST', '/api/v1/purchases/'.$purchaseId.'/agreementSignatures', ['secret' => $secret, 'documentId' => $this->agreement->public_id, 'versionNumber' => 1, 'nameAsSigned' => 'Sample Joiner'])
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->payFor($purchaseId, $secret);

        $person = $this->peopleAt($body['email'])[0];
        $this->assertSame(PurchaseState::Completed, $this->app->make(Purchases::class)->stateOf($this->purchase($purchaseId)), 'Placing does not fail on the signature dropped.');
        $this->assertSame(0, $this->stored(AgreementSignature::class)->where('person_id', $person->id)->count(), 'The kept signature, refused for its audience, is not recorded.');
        $this->assertSame(MembershipStatus::Good, $this->app->make(MembershipStatuses::class)->getStatusNow($person)->status, 'A document for a set holds no membership.');

        $this->join($this->fixture->plan(), $this->visitor())->assertStatus(201)->assertJsonPath('purchase.agreements', []);
    }

    public function test_two_joins_with_one_address_leave_the_first_open_and_one_being_paid_holds_the_other(): void
    {
        $plan = $this->fixture->plan();
        $body = $this->visitor();
        [$first] = $this->joined($plan, $body);
        [$second, $secret] = $this->joined($plan, $body);
        $this->assertSame(PurchaseState::Open, $this->app->make(Purchases::class)->stateOf($this->purchase($first)), 'A join typed with an address cancels no other: only its secret replaces it.');

        $this->signAll($second, $secret);
        $begun = $this->checkout($second, $secret)->assertStatus(201);
        $this->complete((string) $begun->json('checkout.id'), (string) $begun->json('secret'))->assertStatus(202);
        [$other, $otherSecret] = $this->joined($this->fixture->plan(), $body);
        $this->signAll($other, $otherSecret);

        $this->checkout($other, $otherSecret)->assertStatus(409)->assertJsonPath('error.code', 'paymentUnderWay');
        $this->work();
        $this->checkout($other, $otherSecret)->assertStatus(409)->assertJsonPath('error.code', 'accountExists');
        $this->assertCount(1, $this->peopleAt($body['email']));
    }

    public function test_choosing_another_plan_cancels_the_joining_and_leaves_the_email_free_to_join_again(): void
    {
        $plan = $this->fixture->plan();
        $body = $this->visitor();
        [$id, $secret] = $this->joined($plan, $body);

        $this->callOperationFromRead('POST', '/api/v1/purchases/'.$id.'/cancel', ['secret' => $secret])->assertStatus(200)->assertJsonPath('state', 'canceled');

        $this->assertSame(PurchaseState::Canceled, $this->app->make(Purchases::class)->stateOf($this->purchase($id)));
        $this->callOperation('GET', '/api/v1/purchases/'.$id.'?secret='.rawurlencode($secret))->assertStatus(200)->assertJsonPath('state', 'canceled');
        $this->joined($this->fixture->plan(), $body);
    }

    public function test_a_display_name_typed_beside_the_legal_name_is_kept_until_the_person_is_made(): void
    {
        $body = $this->visitor(['displayName' => 'Sam J']);
        [$purchaseId, $secret] = $this->joined($this->fixture->plan(), $body);
        $this->signAll($purchaseId, $secret);
        $this->payFor($purchaseId, $secret);

        $person = $this->peopleAt($body['email'])[0];
        $this->assertSame(['Sample Joiner', 'Sam J'], [$person->legal_name, $person->display_name]);
    }

    public function test_the_input_is_held_to_what_the_operation_declares(): void
    {
        $plan = $this->fixture->plan();

        $this->join($plan, $this->visitor(['extra' => 'x']))->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->join($plan, ['legalName' => 'Sample Joiner'])->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')
            ->assertJsonPath('error.fields.email', 'This is asked of a person who is not on record.');
        $this->callOperation('POST', '/api/v1/plans/'.$this->unknownId()->value.'/purchases', $this->visitor())->assertStatus(404);
    }

    /**
     * Link a person from an import source of the test's own, as the move brings them.
     *
     * @param  Person  $person  The person.
     */
    private function bring(Person $person): void
    {
        DB::transaction(function () use ($person): void {
            $source = new PluginRecord(['name' => 'Source'.bin2hex(random_bytes(4)), 'state' => PluginState::InUse, 'manifest_version' => '1.0.0', 'manifest_hash' => str_repeat('a', 64)]);
            $source->save();
            (new ImportLink(['plugin_id' => $source->id, 'type' => ImportLinkType::Person, 'source_reference' => 'p-'.bin2hex(random_bytes(5)), 'person_id' => $person->id]))->save();
        });
    }
}

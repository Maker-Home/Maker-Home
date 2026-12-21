<?php

declare(strict_types=1);

namespace Tests\Feature\Sessions;

use App\Enums\Catalogue\Permission;
use App\Enums\Sessions\AgeLine;
use App\Enums\Sessions\ProgramAudience;
use App\Enums\Sessions\ProgramType;
use App\Enums\Sessions\SessionRegistration;
use App\Models\Memberships\Membership;
use App\Models\Sessions\PricingLevel;
use App\Models\Sessions\Session;
use App\Services\Programs\Programs;
use App\Support\Programs\NewProgram;
use App\Support\Sessions\PricingLevelInput;
use App\Support\Sessions\ProgramDetails;
use Database\Fixtures\ProgramFixture;
use Database\Fixtures\SessionFixture;
use Illuminate\Support\Facades\DB;

/**
 * A class follows its program's prices, materials fee, length and seats (docs/design.md EVT-1, EVT-2,
 * EVT-5, EVT-6, EVT-15, P6): a class is sent none of them, and each sent, null included, is refused as a
 * field the session does not take; a program's change is read on a published session at once, and none of the five is kept on
 * a class; a class sent with no end takes the program's length at that moment; a draft given another program
 * reads that program's and keeps none; a session started from a class and a
 * repeat of one copy none of them; the calendar's `free` filter gives the answer its read gives; a program
 * keeps a price a published session still to come needs; and publishing a class whose program has no price
 * says to set it on the program. A class copies its program's terms for registering and canceling as its own
 * when it is made, and a later change of the program's changes no class (EVT-7).
 */
final class SessionFollowsProgramTest extends SessionsTestCase
{
    public function test_a_class_is_refused_each_of_its_programs_prices_and_seats_null_included_and_nothing_is_saved(): void
    {
        [, $as] = $this->admin();
        $program = $this->ground->twoPriceProgram($this->money(1000), $this->money(2000), $this->money(300));
        $currency = $this->money(0)->currency;
        $before = DB::table('sessions')->count();

        foreach ([['seats' => 4], ['seats' => null], ['pricingLevels' => [['memberPrice' => ['amount' => 5, 'currency' => $currency]]]], ['pricingLevels' => [['nonmemberPrice' => null]]], ['pricingLevels' => [['materialsFee' => ['amount' => 0, 'currency' => $currency]]]]] as $sent) {
            $field = (string) array_key_first($sent);
            $refused = $this->callOperationFromRead('POST', '/api/v1/programs/'.$program->id.'/sessions', [...$this->timesBody(), ...$sent], [...$as, 'Idempotency-Key' => 'event-'.self::idempotencyKey()])
                ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
            $this->assertSame([$field], array_values(array_unique(array_map(static fn (string $key): string => explode('.', $key)[0], array_keys((array) $refused->json('error.fields'))))));
        }
        $all = $this->callOperationFromRead('POST', '/api/v1/programs/'.$program->id.'/sessions', [...$this->timesBody(), 'seats' => 2, 'pricingLevels' => [['memberPrice' => null, 'nonmemberPrice' => null, 'materialsFee' => null]]], [...$as, 'Idempotency-Key' => 'event-'.self::idempotencyKey()])
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->assertEqualsCanonicalizing(['seats', 'pricingLevels'], array_values(array_unique(array_map(static fn (string $key): string => explode('.', $key)[0], array_keys((array) $all->json('error.fields'))))));
        $this->assertSame($before, DB::table('sessions')->count());

        $session = $this->sessions->event('A class', [$this->ground->category()], self::elsewhere(), $this->at(5), ['programId' => $program->id], publish: false);
        $this->callOperationFromRead('PATCH', '/api/v1/sessions/'.$session->public_id, ['seats' => null], $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['seats']]]);
        $this->callOperationFromRead('PATCH', '/api/v1/sessions/'.$session->public_id, ['pricingLevels' => [['memberPrice' => ['amount' => 1, 'currency' => $currency]]]], $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->assertSame([null, null], [$this->fresh($session)->seat_limit, $this->ownPrices($session)]);
    }

    public function test_a_change_on_the_program_is_read_on_its_published_class_at_once_and_nothing_of_it_is_kept_on_the_class(): void
    {
        [, $programs] = $this->signedIn([Permission::EventsProgramCreate, Permission::EventsProgramDelete, Permission::EventsProgramEdit, Permission::EventsProgramInstructorCreate, Permission::EventsProgramInstructorDelete, Permission::EventsProgramView]);
        $program = $this->ground->twoPriceProgram($this->money(1000), $this->money(2000), $this->money(300));
        $category = $this->ground->category();
        $session = $this->sessions->event('A class', [$category], self::elsewhere(), $this->at(5), ['programId' => $program->id]);
        $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id)->assertStatus(200)
            ->assertJsonPath('pricingLevels.0.memberPrice.amount', 1000)->assertJsonPath('pricingLevels.0.nonmemberPrice.amount', 2000)->assertJsonPath('pricingLevels.0.materialsFee.amount', 300)->assertJsonPath('seats.limit', 12);
        $hooks = count($this->sessionHooks());

        $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$program->id, ['pricingLevels' => [['id' => $program->pricingLevels[0]->id, 'memberPrice' => ['amount' => 1200, 'currency' => $this->money(0)->currency], 'nonmemberPrice' => ['amount' => 0, 'currency' => $this->money(0)->currency], 'materialsFee' => null]], 'seats' => 5], $programs)->assertStatus(200);

        $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id)->assertStatus(200)
            ->assertJsonPath('pricingLevels.0.memberPrice.amount', 1200)->assertJsonPath('pricingLevels.0.nonmemberPrice.amount', 0)->assertJsonPath('pricingLevels.0.materialsFee', null)
            ->assertJsonPath('seats.limit', 5)->assertJsonPath('seats.left', 5);
        $listed = $this->callOperation('GET', '/api/v1/sessions?'.$this->span($category->id))->assertStatus(200);
        $this->assertSame([$session->public_id, 1200, 5], [$listed->json('items.0.id'), $listed->json('items.0.pricingLevels.0.memberPrice.amount'), $listed->json('items.0.seats.limit')]);
        $stored = $this->fresh($session);
        $this->assertSame([null, null], [$stored->seat_limit, $this->ownPrices($session)]);
        $this->assertCount($hooks, $this->sessionHooks(), 'A change on the program is no change of the event.');
    }

    public function test_a_class_copies_its_programs_terms_as_its_own_when_it_is_made_and_a_later_change_of_the_programs_changes_no_class(): void
    {
        [, $programs] = $this->signedIn([Permission::EventsProgramCreate, Permission::EventsProgramDelete, Permission::EventsProgramEdit, Permission::EventsProgramInstructorCreate, Permission::EventsProgramInstructorDelete, Permission::EventsProgramView]);
        $program = $this->ground->twoPriceProgram($this->money(1000), $this->money(2000), $this->money(300));
        $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$program->id, ['cancelHoursBefore' => 72, 'cancellationFeePercent' => 25, 'registrationClosesHoursBefore' => 5], $programs)->assertStatus(200)
            ->assertJsonPath('cancelHoursBefore', 72)->assertJsonPath('cancellationFeePercent', 25)->assertJsonPath('registrationClosesHoursBefore', 5);

        $session = $this->sessions->event('A class', [$this->ground->category()], self::elsewhere(), $this->at(5), ['programId' => $program->id]);
        $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$program->id, ['cancelHoursBefore' => 24, 'registrationClosesHoursBefore' => null], $programs)->assertStatus(200)
            ->assertJsonPath('cancelHoursBefore', 24)->assertJsonMissingPath('registrationClosesHoursBefore');

        $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id)->assertStatus(200)
            ->assertJsonPath('effectiveTerms.cancelHoursBefore', 72)->assertJsonPath('effectiveTerms.cancellationFeePercent', 25)->assertJsonPath('effectiveTerms.registrationClosesHoursBefore', 5)
            ->assertJsonPath('cancelHoursBefore', 72)->assertJsonPath('cancellationFeePercent', 25)->assertJsonPath('registrationClosesHoursBefore', 5);
        $stored = $this->fresh($session);
        $this->assertSame([72, 25, 5], [$stored->cancel_hours_before, $stored->cancellation_fee_percent, $stored->registration_closes_hours_before], 'The class keeps the terms it was made with.');
        $later = $this->sessions->event('A later class', [$this->ground->category()], self::elsewhere(), $this->at(8), ['programId' => $program->id]);
        $this->callOperation('GET', '/api/v1/sessions/'.$later->public_id)->assertStatus(200)->assertJsonPath('cancelHoursBefore', 24)->assertJsonMissingPath('registrationClosesHoursBefore');
        $storedLater = $this->fresh($later);
        $this->assertSame([24, 25, null], [$storedLater->cancel_hours_before, $storedLater->cancellation_fee_percent, $storedLater->registration_closes_hours_before], 'A class takes the program\'s terms exactly as it states them, null where it follows the setting.');

        [, $as] = $this->admin();
        $this->callOperationFromRead('POST', '/api/v1/programs/'.$program->id.'/sessions', ['fromSessionId' => $session->public_id, 'startsAt' => self::iso($this->at(12, 10))], [...$as, 'Idempotency-Key' => 'event-'.self::idempotencyKey()])
            ->assertStatus(201)->assertJsonPath('effectiveTerms.cancelHoursBefore', 72)->assertJsonPath('effectiveTerms.cancellationFeePercent', 25)->assertJsonPath('effectiveTerms.registrationClosesHoursBefore', 5);
        $this->callOperationFromRead('PATCH', '/api/v1/sessions/'.$session->public_id, ['cancelHoursBefore' => null, 'cancellationFeePercent' => null, 'registrationClosesHoursBefore' => null], $as)->assertStatus(200);
        $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id)->assertStatus(200)->assertJsonPath('effectiveTerms.cancelHoursBefore', 24)
            ->assertJsonMissingPath('cancelHoursBefore')->assertJsonMissingPath('cancellationFeePercent')->assertJsonMissingPath('registrationClosesHoursBefore');
    }

    public function test_a_class_sent_with_no_end_takes_the_programs_length_at_that_moment_and_a_later_change_moves_no_class(): void
    {
        [, $as] = $this->admin();
        [, $programs] = $this->signedIn([Permission::EventsProgramCreate, Permission::EventsProgramDelete, Permission::EventsProgramEdit, Permission::EventsProgramInstructorCreate, Permission::EventsProgramInstructorDelete, Permission::EventsProgramView]);
        $program = $this->ground->twoPriceProgram($this->money(1000), $this->money(2000), $this->money(0));
        $made = $this->callOperationFromRead('POST', '/api/v1/programs/'.$program->id.'/sessions', ['startsAt' => self::iso($this->at(6, 10))], [...$as, 'Idempotency-Key' => 'event-'.self::idempotencyKey()])
            ->assertStatus(201)->assertJsonPath('endsAt', self::iso($this->at(6, 13)));
        $id = (string) $made->json('id');

        $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$program->id, ['lengthSeconds' => 3600], $programs)->assertStatus(200);

        $this->callOperation('GET', '/api/v1/sessions/'.$id, headers: $as)->assertStatus(200)->assertJsonPath('endsAt', self::iso($this->at(6, 13)));
        $this->callOperationFromRead('PATCH', '/api/v1/sessions/'.$id, ['startsAt' => self::iso($this->at(13, 10)), 'place' => ['type' => 'elsewhere', 'words' => 'The lot']], $as)
            ->assertStatus(200)->assertJsonPath('endsAt', self::iso($this->at(13, 13)));
    }

    public function test_a_draft_given_another_program_reads_that_programs_prices_and_seats_and_keeps_none_of_its_own(): void
    {
        [, $as] = $this->admin();
        $program = $this->ground->twoPriceProgram($this->money(1000), $this->money(2000), $this->money(300));
        $category = $this->ground->category();
        $draft = $this->sessions->event('Own prices', [$category], self::elsewhere(), $this->at(5), ['seats' => 3, 'prices.member' => $this->money(500), 'prices.nonmember' => $this->money(700)], publish: false);
        $this->callOperation('GET', '/api/v1/sessions/'.$draft->public_id, headers: $as)->assertStatus(200)
            ->assertJsonPath('pricingLevels.0.memberPrice.amount', 500)->assertJsonPath('pricingLevels.0.nonmemberPrice.amount', 700)->assertJsonPath('seats.limit', 3);
        $this->assertSame([null, null], [$this->fresh($draft)->seat_limit, $this->ownPrices($draft)], 'A session coming keeps none of its program\'s.');

        $this->callOperationFromRead('PATCH', '/api/v1/sessions/'.$draft->public_id, ['programId' => $program->id], $as)->assertStatus(200)
            ->assertJsonPath('pricingLevels.0.memberPrice.amount', 1000)->assertJsonPath('pricingLevels.0.materialsFee.amount', 300)->assertJsonPath('seats.limit', 12);
        $this->assertSame([null, null], [$this->fresh($draft)->seat_limit, $this->ownPrices($draft)], 'Its new program\'s are read, and none kept on it.');

        $this->ground->changeProgram($program, 'Other words.', $this->money(9900), 2);
        $this->callOperation('GET', '/api/v1/sessions/'.$draft->public_id, headers: $as)->assertStatus(200)
            ->assertJsonPath('pricingLevels.0.memberPrice.amount', 9900)->assertJsonPath('seats.limit', 2);
    }

    public function test_an_event_started_from_a_class_and_the_repeats_of_a_class_copy_none_of_its_programs_prices_and_seats(): void
    {
        [, $as] = $this->admin();
        $program = $this->ground->twoPriceProgram($this->money(1000), $this->money(2000), $this->money(300));
        $area = $this->ground->area();
        $session = $this->sessions->event('A class', [$this->ground->category()], SessionFixture::area($area), $this->at(5), ['programId' => $program->id]);

        $started = $this->callOperationFromRead('POST', '/api/v1/programs/'.$program->id.'/sessions', ['fromSessionId' => $session->public_id, 'startsAt' => self::iso($this->at(40, 10)), 'areas' => [['areaId' => $area->id]]], [...$as, 'Idempotency-Key' => 'event-'.self::idempotencyKey()])
            ->assertStatus(201)->assertJsonPath('type', 'class')->assertJsonPath('pricingLevels.0.memberPrice.amount', 1000)->assertJsonPath('endsAt', self::iso($this->at(40, 13)));
        $repeats = (array) $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/repeat', ['recurrence' => ['frequency' => 'weekly', 'count' => 3]], [...$as, 'Idempotency-Key' => 'repeat-'.self::idempotencyKey()])
            ->assertStatus(201)->json('items');
        $ids = [(string) $started->json('id'), ...array_map(static fn (array $item): string => (string) $item['id'], $repeats)];
        $this->assertCount(3, $ids);
        foreach ($this->stored(Session::class)->whereIn('public_id', $ids)->get() as $made) {
            $this->assertSame([null, null], [$made->seat_limit, $this->ownPrices($made)]);
        }

        $this->ground->changeProgram($program, 'Other words.', $this->money(4400), 6);

        foreach ($ids as $id) {
            $this->callOperation('GET', '/api/v1/sessions/'.$id, headers: $as)->assertStatus(200)->assertJsonPath('pricingLevels.0.memberPrice.amount', 4400)->assertJsonPath('seats.limit', 6);
        }
    }

    public function test_the_calendars_free_filter_gives_the_answer_the_read_of_each_event_gives(): void
    {
        // A member in good standing is given every session whole, those for members among them.
        [, $as] = $this->memberSignedIn(fn (): Membership => $this->fixture->inGoodStanding());
        $category = $this->ground->category();
        $program = fn (int $member, ?int $nonmember, ?int $fee, ProgramAudience $audience = ProgramAudience::Everyone): ProgramDetails => $this->programOf($member, $nonmember, $fee, $audience);
        $at = fn (int $hour): \DateTimeImmutable => $this->at(9, $hour);
        $made = [
            $this->sessions->event('General free', [$category], self::elsewhere(), $at(1), ['prices.member' => $this->money(0), 'prices.nonmember' => $this->money(0)]),
            $this->sessions->event('General priced', [$category], self::elsewhere(), $at(2), ['prices.member' => $this->money(500), 'prices.nonmember' => $this->money(800)]),
            $this->sessions->event('General nobody registers', [$category], self::elsewhere(), $at(3), ['registration' => SessionRegistration::None]),
            $this->sessions->event('Class priced', [$category], self::elsewhere(), $at(5), ['programId' => $program(1000, 2000, null)->id]),
            $this->sessions->event('Class free', [$category], self::elsewhere(), $at(6), ['programId' => $program(0, 0, null)->id]),
            $this->sessions->event('Class nonmembers pay', [$category], self::elsewhere(), $at(8), ['programId' => $program(0, 500, 0)->id]),
            $this->sessions->event('Class for members with a nonmember price', [$category], self::elsewhere(), $at(9), ['programId' => $program(0, 500, null, ProgramAudience::Members)->id]),
            $this->sessions->event('Class with a fee', [$category], self::elsewhere(), $at(10), ['programId' => $program(0, 0, 200)->id]),
            $this->sessions->event('Class priced nobody registers', [$category], self::elsewhere(), $at(11), ['programId' => $program(1000, 2000, 300)->id, 'registration' => SessionRegistration::None]),
        ];

        $free = $this->listed($this->span($category->id).'&free=true', $as);
        $notFree = $this->listed($this->span($category->id).'&free=false', $as);

        $titles = [];
        foreach ($made as $session) {
            $titles[$session->public_id] = $session->title ?? $session->public_id;
        }
        $this->assertSame([], array_values(array_diff_key($titles, array_flip([...$free, ...$notFree]))), 'Every event is listed, free or not.');
        $this->assertCount(count($made), [...$free, ...$notFree], 'Every event is listed once.');
        $read = [];
        foreach ($made as $session) {
            $response = $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $as)->assertStatus(200);
            $amount = static fn (string $path): ?int => $response->json($path) === null ? null : (int) $response->json($path.'.amount');
            $read[$session->public_id] = $amount('pricingLevels.0.memberPrice') === 0 && in_array($amount('pricingLevels.0.nonmemberPrice'), [null, 0], true) && in_array($amount('pricingLevels.0.materialsFee'), [null, 0], true);
        }
        $this->assertEqualsCanonicalizing(array_keys(array_filter($read)), $free);
        $this->assertEqualsCanonicalizing(array_keys(array_filter($read, static fn (bool $isFree): bool => ! $isFree)), $notFree);
        $this->assertCount(5, $free, 'The general free and nobody registers, and the three classes free as their programs read them.');
    }

    public function test_a_program_keeps_a_price_a_published_class_still_to_come_needs(): void
    {
        [, $programs] = $this->signedIn([Permission::EventsProgramCreate, Permission::EventsProgramDelete, Permission::EventsProgramEdit, Permission::EventsProgramInstructorCreate, Permission::EventsProgramInstructorDelete, Permission::EventsProgramView]);
        $program = $this->ground->twoPriceProgram($this->money(1000), $this->money(2000), $this->money(0));
        $currency = $this->money(0)->currency;
        $path = '/api/v1/programs/'.$program->id;
        $draft = $this->sessions->event('A draft', [$this->ground->category()], self::elsewhere(), $this->at(5), ['programId' => $program->id], publish: false);
        $id = $program->pricingLevels[0]->id;
        $level = static fn (?int $member, ?int $nonmember, array $more = []): array => ['id' => $id, 'memberPrice' => $member === null ? null : ['amount' => $member, 'currency' => $currency], 'nonmemberPrice' => $nonmember === null ? null : ['amount' => $nonmember, 'currency' => $currency], ...$more];
        $this->callOperationFromRead('PATCH', $path, ['pricingLevels' => [$level(null, 2000)]], $programs)->assertStatus(200)->assertJsonPath('pricingLevels.0.memberPrice', null);
        $this->callOperationFromRead('PATCH', $path, ['pricingLevels' => [$level(1000, 2000)]], $programs)->assertStatus(200);
        $this->sessions->event('Published', [$this->ground->category()], self::elsewhere(), $this->at(6), ['programId' => $program->id]);
        $words = 'A published class of this program takes registrations. Give zero where it is free.';

        $this->callOperationFromRead('PATCH', $path, ['pricingLevels' => [$level(null, 2000)]], $programs)->assertStatus(422)->assertJsonPath('error.code', 'sessionIncomplete')->assertJsonPath('error.fields', ['pricingLevels.0.memberPrice' => $words]);
        $both = $this->callOperationFromRead('PATCH', $path, ['pricingLevels' => [$level(null, null)], 'name' => 'Not saved'], $programs)->assertStatus(422)->assertJsonPath('error.code', 'sessionIncomplete');
        $this->assertSame(['pricingLevels.0.memberPrice', 'pricingLevels.0.nonmemberPrice'], array_keys((array) $both->json('error.fields')));
        $added = $this->callOperationFromRead('PATCH', $path, ['pricingLevels' => [$level(1000, 2000, ['name' => 'Regular']), ['name' => 'Kit', 'memberPrice' => ['amount' => 0, 'currency' => $currency]]]], $programs)->assertStatus(422);
        $this->assertSame(['pricingLevels.1.nonmemberPrice'], array_keys((array) $added->json('error.fields')), 'A level added holds to the same rule.');
        $this->callOperation('GET', $path, headers: $programs)->assertStatus(200)->assertJsonPath('pricingLevels.0.memberPrice.amount', 1000)->assertJsonPath('pricingLevels.0.nonmemberPrice.amount', 2000)->assertJsonPath('name', $program->name);
        $this->callOperationFromRead('PATCH', $path, ['pricingLevels' => [$level(0, 0)]], $programs)->assertStatus(200);
        $this->callOperationFromRead('PATCH', $path, ['pricingLevels' => [$level(0, null)], 'whoCanCome' => ['audience' => 'members', 'ageLines' => []]], $programs)->assertStatus(200)->assertJsonPath('pricingLevels.0.nonmemberPrice', null);
        $this->assertNull($this->ownPrices($draft));

        $this->travelTo($this->at(7));
        [, $programs] = $this->signedIn([Permission::EventsProgramCreate, Permission::EventsProgramDelete, Permission::EventsProgramEdit, Permission::EventsProgramInstructorCreate, Permission::EventsProgramInstructorDelete, Permission::EventsProgramView]);
        $this->callOperationFromRead('PATCH', $path, ['pricingLevels' => [$level(null, null)]], $programs)->assertStatus(200)->assertJsonPath('pricingLevels.0.memberPrice', null);
    }

    public function test_publishing_a_class_whose_program_has_no_price_says_to_set_it_on_the_program(): void
    {
        [, $as] = $this->admin();
        $program = $this->programOf(0, 0, null);
        $this->ground->changeProgram($program, 'No price yet.', null, 4);
        $session = $this->sessions->event('A class', [$this->ground->category()], self::elsewhere(), $this->at(5), ['programId' => $program->id], publish: false, instructors: [$this->people->person()]);

        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/publish', null, $as)->assertStatus(422)->assertJsonPath('error.code', 'sessionIncomplete')
            ->assertJsonPath('error.fields', ['pricingLevels.0.memberPrice' => 'People register here, so it needs a member\'s price, zero where it is free. Set it on the program.']);
    }

    /**
     * An event's own first pricing level offered, its member's price, nonmember's price and materials fee in
     * minor units; null where it offers none of its own, as a class.
     *
     * @param  Session  $session  The session.
     * @return ?list<?int>
     */
    private function ownPrices(Session $session): ?array
    {
        $level = $this->stored(PricingLevel::class)->where('session_id', $session->id)->whereNull('retired_at')->orderBy('position')->first();

        return $level === null ? null : [$level->member_price_amount, $level->nonmember_price_amount, $level->materials_fee_amount];
    }

    /**
     * A program of the prices given, two hours long with ten seats.
     *
     * @param  int  $member  The member's price.
     * @param  ?int  $nonmember  The nonmember's price; null for none.
     * @param  ?int  $fee  The materials fee; null for none.
     * @param  ProgramAudience  $audience  Who it is for.
     */
    private function programOf(int $member, ?int $nonmember, ?int $fee, ProgramAudience $audience = ProgramAudience::Everyone): ProgramDetails
    {
        $program = $this->app->make(ProgramFixture::class)->program(new NewProgram('Program '.$this->unknownId()->value, 'Its text.', [new PricingLevelInput(null, null, null, $this->money($member), $nonmember === null ? null : $this->money($nonmember), $fee === null ? null : $this->money($fee), null)], 7200, 10, [['fromAge' => 0, 'line' => AgeLine::Alone]], ProgramType::ClassProgram, $audience));

        return $this->app->make(Programs::class)->find($program->public_id) ?? throw new \LogicException('The program is not on record.');
    }
}

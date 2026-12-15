<?php

declare(strict_types=1);

namespace Tests\Feature\Programs;

use App\Enums\Catalogue\Permission;
use App\Enums\Sessions\AgeLine;
use App\Enums\Sessions\ProgramType;
use App\Models\Programs\Program;
use App\Models\Sessions\PricingLevel;
use App\Support\Memberships\Money;
use App\Support\People\PeopleSettings;
use App\Support\Programs\NewProgram;
use App\Support\Sessions\PricingLevelInput;
use Database\Fixtures\CategoryFixture;
use Illuminate\Support\Facades\DB;

/**
 * The operations on programs (docs/design.md EVT-1, EVT-5, AGE-4, PRM-13): a program is made with what every
 * class of it shares, a default left out is no default and zero is free, a price is in the organization's
 * currency, a line names a band as the bands are set now and a band with no line reads alone, a change of
 * a line is audited, and a retired program is listed no more and still read; each answered as it declares,
 * refusing a field it does not declare and an id it does not know, never stored along the way.
 */
final class ProgramOperationsTest extends ProgramsTestCase
{
    public function test_a_program_is_made_under_the_admin_audited_and_answered_with_a_line_for_every_band(): void
    {
        [$admin, $as] = $this->signedIn([Permission::EventsProgramCreate, Permission::EventsProgramDelete, Permission::EventsProgramEdit, Permission::EventsProgramInstructorCreate, Permission::EventsProgramInstructorDelete, Permission::EventsDemandView]);
        $body = [
            'type' => 'class',
            'name' => 'Safety class one',
            'description' => "Bring closed shoes.\r\nAsk at the desk.",
            'pricingLevels' => [['memberPrice' => self::money(0), 'nonmemberPrice' => self::money(2500)]],
            'lengthSeconds' => 7200,
            'seats' => 6,
            'whoCanCome' => ['audience' => 'everyone', 'ageLines' => [['fromAge' => 0, 'line' => 'notAtAll'], ['fromAge' => 16, 'line' => 'withGuardian']]],
        ];

        $response = $this->callOperationFromRead('POST', '/api/v1/programs', $body, $this->making($as));

        $response->assertStatus(201);
        // A field with nothing to say, such as its next session or its seats, is left out (POR-8).
        $this->assertSame(['id', 'etag', 'name', 'type', 'agreementsAsked', 'registration', 'categories', 'whoCanCome', 'description', 'descriptionText', 'pricingLevels', 'grantedCertifications', 'refreshedCertifications', 'requiredCertifications', 'needsMoreInstructors', 'createdAt', 'updatedAt', 'documents', 'itemIds', 'sessionReviewPictures', 'effectiveTerms', 'lengthSeconds', 'seats', 'access', 'rosterType', 'rosterTypeDeclared', 'rosterScope', 'instructorEditableFields', 'yours', 'demand', 'pricingLevelChangeAllowed', 'links', 'effectiveReviewsAsked'], array_keys((array) $response->json()));
        $response->assertJsonPath('whoCanCome.audience', 'everyone')->assertJsonPath('categories', [])->assertJsonPath('registration', 'here');
        $response->assertJsonMissingPath('reviewsAsked'); // A new program follows the setting of reviews (EVT-47).
        $response->assertJsonPath('name', 'Safety class one')->assertJsonPath('description', "Bring closed shoes.\nAsk at the desk.")
            ->assertJsonPath('pricingLevels.0.memberPrice', self::money(0))->assertJsonPath('pricingLevels.0.nonmemberPrice', self::money(2500))->assertJsonPath('pricingLevels.0.materialsFee', null)
            ->assertJsonPath('pricingLevels.0.name', null)->assertJsonPath('pricingLevels.0.retired', false)->assertJsonCount(1, 'pricingLevels')
            ->assertJsonPath('lengthSeconds', 7200)->assertJsonPath('seats', 6)->assertJsonPath('retiredAt', null)
            ->assertJsonPath('whoCanCome.ageLines', [
                ['fromAge' => 0, 'untilAge' => 16, 'line' => 'notAtAll'],
                ['fromAge' => 16, 'untilAge' => 18, 'line' => 'withGuardian'],
                ['fromAge' => 18, 'untilAge' => null, 'line' => 'alone'],
            ]);
        $id = (string) $response->json('id');
        $entry = DB::table('audit_entries')->where('record_type', 'program')->where('record_public_id', $id)->sole();
        $this->assertSame(['created', $admin->public_id, 'createProgram'], [$entry->action, $entry->actor_person_id, $entry->operation_id]);
        $this->assertSame(2, DB::table('audit_entries')->where('record_type', 'programAgeLine')->where('operation_id', 'createProgram')->where('actor_person_id', $admin->public_id)->count());
        $this->assertSame(1, DB::table('audit_entries')->where('record_type', 'pricingLevel')->where('operation_id', 'createProgram')->where('actor_person_id', $admin->public_id)->count(), 'Its one level is made with it, through the one audit path.');
    }

    public function test_a_program_says_how_a_person_comes_and_a_change_sets_it(): void
    {
        [, $as] = $this->signedIn([Permission::EventsProgramCreate, Permission::EventsProgramEdit]);
        $body = ['type' => 'event', 'name' => 'Open night', 'categoryIds' => [$this->app->make(CategoryFixture::class)->category('Open nights')->id], 'pricingLevels' => [['memberPrice' => self::money(0), 'nonmemberPrice' => self::money(0)]], 'registration' => 'none'];

        $id = (string) $this->callOperationFromRead('POST', '/api/v1/programs', $body, $this->making($as))->assertStatus(201)->assertJsonPath('registration', 'none')->json('id');

        $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$id, ['registration' => 'here'], $as)->assertStatus(200)->assertJsonPath('registration', 'here');
        $this->assertSame('here', $this->stored(Program::class)->where('public_id', $id)->sole()->registration->value);
    }

    public function test_a_program_states_its_categories_and_who_can_come_and_a_change_replaces_them_whole(): void
    {
        [, $as] = $this->signedIn([Permission::EventsProgramCreate, Permission::EventsProgramDelete, Permission::EventsProgramEdit, Permission::EventsProgramInstructorCreate, Permission::EventsProgramInstructorDelete, Permission::EventsProgramView]);
        $categories = $this->app->make(CategoryFixture::class);
        $one = $categories->category('First');
        $two = $categories->category('Second');
        $retired = $categories->retiredCategory('Gone');

        $made = $this->callOperationFromRead('POST', '/api/v1/programs', ['type' => 'class', 'name' => 'Ruled', 'categoryIds' => [$one->id, $two->id], 'whoCanCome' => ['audience' => 'members', 'ageLines' => []]], $this->making($as))->assertStatus(201);
        $made->assertJsonPath('categories', [['id' => $one->id, 'name' => $one->name], ['id' => $two->id, 'name' => $two->name]])
            ->assertJsonPath('whoCanCome.audience', 'members')->assertJsonPath('whoCanCome.ageLines.0.line', 'alone');
        $path = '/api/v1/programs/'.$made->json('id');

        $this->callOperationFromRead('PATCH', $path, ['categoryIds' => [$two->id], 'whoCanCome' => ['audience' => 'everyone', 'ageLines' => [['fromAge' => 16, 'line' => 'withGuardian']]]], $as)->assertStatus(200)
            ->assertJsonPath('categories', [['id' => $two->id, 'name' => $two->name]])->assertJsonPath('whoCanCome.audience', 'everyone')
            ->assertJsonPath('whoCanCome.ageLines.1.line', 'withGuardian');
        $this->callOperationFromRead('PATCH', $path, ['categoryIds' => [$retired->id]], $as)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['categoryIds']]]);
        $this->callOperationFromRead('PATCH', $path, ['whoCanCome' => ['ageLines' => []]], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['whoCanCome.audience']]]);
        $this->callOperationFromRead('PATCH', $path, ['whoCanCome' => ['audience' => 'private', 'ageLines' => []]], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['whoCanCome.audience']]]);
        $this->callOperation('GET', $path, headers: $as)->assertStatus(200)->assertJsonPath('categories.0.id', $two->id);
    }

    public function test_a_default_left_out_is_none_and_zero_is_free_in_the_record_and_the_answer(): void
    {
        [, $as] = $this->signedIn([Permission::EventsProgramCreate, Permission::EventsProgramDelete, Permission::EventsProgramEdit, Permission::EventsProgramInstructorCreate, Permission::EventsProgramInstructorDelete, Permission::EventsProgramView]);

        $response = $this->callOperationFromRead('POST', '/api/v1/programs', ['type' => 'class', 'name' => 'Bare program', 'pricingLevels' => [['materialsFee' => self::money(0)]], 'seats' => null], $this->making($as))->assertStatus(201);

        $response->assertJsonPath('description', '')->assertJsonPath('pricingLevels.0.memberPrice', null)->assertJsonPath('pricingLevels.0.nonmemberPrice', null)
            ->assertJsonPath('pricingLevels.0.materialsFee', self::money(0))->assertJsonPath('lengthSeconds', null)->assertJsonPath('seats', null);
        $program = $this->stored(Program::class)->where('public_id', (string) $response->json('id'))->sole();
        $level = $this->stored(PricingLevel::class)->where('program_id', $program->id)->sole();
        $this->assertSame([null, null, 0, self::CURRENCY, null, null], [$level->member_price_amount, $level->nonmember_price_amount, $level->materials_fee_amount, $level->materials_fee_currency, $program->length_seconds, $program->seats]);
        $this->callOperation('GET', '/api/v1/programs/'.$program->public_id, headers: $as)->assertStatus(200)
            ->assertJsonPath('pricingLevels.0.memberPrice', null)->assertJsonPath('pricingLevels.0.materialsFee', self::money(0));
        $bare = $this->callOperationFromRead('POST', '/api/v1/programs', ['type' => 'class', 'name' => 'Program with nothing sent'], $this->making($as))->assertStatus(201);
        $bare->assertJsonCount(1, 'pricingLevels')->assertJsonPath('pricingLevels.0.memberPrice', null);
    }

    public function test_a_program_is_made_once_under_one_idempotency_key_and_not_at_all_without_one(): void
    {
        [, $as] = $this->signedIn([Permission::EventsProgramCreate, Permission::EventsProgramDelete, Permission::EventsProgramEdit, Permission::EventsProgramInstructorCreate, Permission::EventsProgramInstructorDelete]);
        $body = ['type' => 'class', 'name' => 'Once '.$this->unknownId()->value];
        $headers = $this->making($as);

        $this->callOperationFromRead('POST', '/api/v1/programs', $body, $as)->assertStatus(400)->assertJsonPath('error.code', 'idempotencyKeyNeeded');
        $first = $this->callOperationFromRead('POST', '/api/v1/programs', $body, $headers)->assertStatus(201);
        $second = $this->callOperationFromRead('POST', '/api/v1/programs', $body, $headers)->assertStatus(201);

        $this->assertSame($first->json('id'), $second->json('id'));
        $this->assertSame(1, DB::table('programs')->where('name', $body['name'])->count());
    }

    public function test_an_input_the_program_does_not_take_is_refused_and_changes_nothing(): void
    {
        [, $as] = $this->signedIn([Permission::EventsProgramCreate, Permission::EventsProgramDelete, Permission::EventsProgramEdit, Permission::EventsProgramInstructorCreate, Permission::EventsProgramInstructorDelete]);
        $program = $this->programs->forMembers();
        $before = DB::table('programs')->count();
        $refused = static fn (array $body): array => ['type' => 'class', 'name' => 'Refused', ...$body];

        foreach ([
            'certification' => ['certification' => 'x'],
            'name' => ['name' => ''],
            'description' => ['description' => "Bell \x07 rings."],
            'memberPrice' => ['memberPrice' => 0],
            'pricingLevels' => ['pricingLevels' => []],
            'pricingLevels.0.memberPrice.amount' => ['pricingLevels' => [['memberPrice' => ['amount' => -1, 'currency' => self::CURRENCY]]]],
            'pricingLevels.0.nonmemberPrice.amount' => ['pricingLevels' => [['nonmemberPrice' => ['amount' => '25', 'currency' => self::CURRENCY]]]],
            'pricingLevels.0.materialsFee' => ['pricingLevels' => [['materialsFee' => []]]],
            'pricingLevels.0.limit' => ['pricingLevels' => [['limit' => 0]]],
            'seats' => ['seats' => 0],
            'lengthSeconds' => ['lengthSeconds' => 1.5],
            'whoCanCome.ageLines' => ['whoCanCome' => ['audience' => 'everyone', 'ageLines' => [['fromAge' => 16, 'line' => 'alone'], ['fromAge' => 16, 'line' => 'notAtAll']]]],
            'whoCanCome.ageLines.0.line' => ['whoCanCome' => ['audience' => 'everyone', 'ageLines' => [['fromAge' => 16, 'line' => 'sometimes']]]],
        ] as $field => $body) {
            $this->callOperationFromRead('POST', '/api/v1/programs', $refused($body), $this->making($as))->assertStatus(400)->assertJsonStructure(['error' => ['fields' => [$field]]]);
        }
        $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$program->public_id, [], $as)->assertStatus(400);
        $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$program->public_id, ['name' => ''], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['name']]]);
        foreach (["Ends In A Line\n", '   '] as $name) {
            $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$program->public_id, ['name' => $name], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['name']]]);
        }
        $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$program->public_id, ['grantsCertification' => 'x'], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['grantsCertification']]]);

        $this->assertSame($before, DB::table('programs')->count());
        $this->assertSame(1, DB::table('audit_entries')->where('record_type', 'program')->where('record_public_id', $program->public_id)->count());
    }

    public function test_a_price_in_another_currency_is_refused_with_its_field_named_and_nothing_is_written(): void
    {
        [, $as] = $this->signedIn([Permission::EventsProgramCreate, Permission::EventsProgramDelete, Permission::EventsProgramEdit, Permission::EventsProgramInstructorCreate, Permission::EventsProgramInstructorDelete]);
        $program = $this->programs->forMembers(memberPrice: 500);
        $before = DB::table('programs')->count();
        $other = ['amount' => 500, 'currency' => 'EUR'];

        $this->callOperationFromRead('POST', '/api/v1/programs', ['type' => 'class', 'name' => 'Elsewhere', 'pricingLevels' => [['nonmemberPrice' => $other]]], $this->making($as))
            ->assertStatus(422)->assertJsonPath('error.code', 'currencyRefused')->assertJsonStructure(['error' => ['fields' => ['pricingLevels.0.nonmemberPrice']]]);
        $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$program->public_id, ['name' => 'Renamed', 'pricingLevels' => [['name' => 'One', 'memberPrice' => self::money(500)], ['name' => 'Two', 'materialsFee' => $other]]], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'currencyRefused')->assertJsonStructure(['error' => ['fields' => ['pricingLevels.1.materialsFee']]]);

        $this->assertSame($before, DB::table('programs')->count());
        $stored = $this->stored(Program::class)->whereKey($program->id)->sole();
        $level = $this->stored(PricingLevel::class)->where('program_id', $program->id)->sole();
        $this->assertSame([$program->name, null, 500], [$stored->name, $level->materials_fee_amount, $level->member_price_amount]);
    }

    public function test_a_line_for_an_age_that_starts_no_band_is_refused_with_its_field_named_and_nothing_is_written(): void
    {
        [, $as] = $this->signedIn([Permission::EventsProgramCreate, Permission::EventsProgramDelete, Permission::EventsProgramEdit, Permission::EventsProgramInstructorCreate, Permission::EventsProgramInstructorDelete]);
        $program = $this->programs->forMembers();
        $before = DB::table('program_age_lines')->count();

        $made = $this->callOperationFromRead('POST', '/api/v1/programs', ['type' => 'class', 'name' => 'Fifteen', 'whoCanCome' => ['audience' => 'everyone', 'ageLines' => [['fromAge' => 15, 'line' => 'notAtAll']]]], $this->making($as))
            ->assertStatus(422)->assertJsonPath('error.code', 'ageBandUnknown');
        $changed = $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$program->public_id, ['whoCanCome' => ['audience' => 'everyone', 'ageLines' => [['fromAge' => 0, 'line' => 'alone'], ['fromAge' => 17, 'line' => 'notAtAll']]]], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'ageBandUnknown');

        foreach ([$made, $changed] as $response) {
            $fields = array_keys((array) $response->json('error.fields'));
            $this->assertNotSame([], $fields);
            foreach ($fields as $field) {
                $this->assertStringStartsWith('whoCanCome.ageLines', (string) $field);
            }
        }
        $this->assertSame($before, DB::table('program_age_lines')->count());
        $this->assertSame(0, DB::table('programs')->where('name', 'Fifteen')->count());
    }

    public function test_a_change_changes_only_what_is_sent_and_null_takes_a_default_away(): void
    {
        [, $as] = $this->signedIn([Permission::EventsProgramCreate, Permission::EventsProgramDelete, Permission::EventsProgramEdit, Permission::EventsProgramInstructorCreate, Permission::EventsProgramInstructorDelete]);
        $program = $this->programs->withTwoPrices(memberPrice: 2000, nonmemberPrice: 3500, materialsFee: 1500, seats: 12);
        $path = '/api/v1/programs/'.$program->public_id;
        $levelId = $this->stored(PricingLevel::class)->where('program_id', $program->id)->sole()->public_id;
        $level = ['id' => $levelId, 'memberPrice' => self::money(0), 'materialsFee' => self::money(1500)];

        $this->callOperationFromRead('PATCH', $path, ['pricingLevels' => [$level], 'seats' => 4], $as)->assertStatus(200)
            ->assertJsonPath('name', $program->name)->assertJsonPath('pricingLevels.0.id', $levelId)->assertJsonPath('pricingLevels.0.memberPrice', self::money(0))->assertJsonPath('pricingLevels.0.nonmemberPrice', null)
            ->assertJsonPath('pricingLevels.0.materialsFee', self::money(1500))->assertJsonPath('seats', 4)->assertJsonPath('lengthSeconds', 10800);
        $this->callOperationFromRead('PATCH', $path, ['lengthSeconds' => null, 'description' => "One\rTwo"], $as)->assertStatus(200)
            ->assertJsonPath('lengthSeconds', null)->assertJsonPath('seats', 4)->assertJsonPath('description', "One\nTwo");
        $entries = DB::table('audit_entries')->whereIn('record_type', ['program', 'pricingLevel'])->count();
        $this->callOperationFromRead('PATCH', $path, ['seats' => 4, 'pricingLevels' => [$level]], $as)->assertStatus(200);

        $this->assertSame($entries, DB::table('audit_entries')->whereIn('record_type', ['program', 'pricingLevel'])->count(), 'A change that changes nothing writes nothing.');
        $stored = $this->stored(PricingLevel::class)->where('program_id', $program->id)->sole();
        $this->assertSame([0, null, null, 1500], [$stored->member_price_amount, $stored->nonmember_price_amount, $stored->nonmember_price_currency, $stored->materials_fee_amount]);
    }

    public function test_a_programs_pricing_levels_are_given_whole_kept_by_id_made_new_and_retired_when_left_out(): void
    {
        [, $as] = $this->signedIn([Permission::EventsProgramCreate, Permission::EventsProgramDelete, Permission::EventsProgramEdit, Permission::EventsProgramInstructorCreate, Permission::EventsProgramInstructorDelete, Permission::EventsProgramView]);
        $made = $this->callOperationFromRead('POST', '/api/v1/programs', ['type' => 'class', 'name' => 'Kit class', 'pricingLevels' => [
            ['name' => 'Kit A', 'description' => 'The board and its parts.', 'memberPrice' => self::money(3000), 'nonmemberPrice' => self::money(4000), 'materialsFee' => self::money(1500)],
            ['name' => 'Kit B', 'memberPrice' => self::money(3000), 'nonmemberPrice' => self::money(4000), 'materialsFee' => self::money(2500), 'limit' => 3],
        ]], $this->making($as))->assertStatus(201);
        $made->assertJsonCount(2, 'pricingLevels')->assertJsonPath('pricingLevels.0.name', 'Kit A')->assertJsonPath('pricingLevels.0.description', 'The board and its parts.')
            ->assertJsonPath('pricingLevels.1.limit', 3)->assertJsonPath('pricingLevels.1.materialsFee', self::money(2500));
        $path = '/api/v1/programs/'.$made->json('id');
        [$a, $b] = [(string) $made->json('pricingLevels.0.id'), (string) $made->json('pricingLevels.1.id')];

        $this->callOperationFromRead('PATCH', $path, ['pricingLevels' => [['name' => 'Kit B', 'memberPrice' => self::money(3000)], ['memberPrice' => self::money(0)]]], $as)
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['pricingLevels.1.name']]]);
        $this->callOperationFromRead('PATCH', $path, ['pricingLevels' => [['name' => 'One'], ['name' => 'one']]], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['pricingLevels.1.name']]]);
        $this->callOperationFromRead('PATCH', $path, ['pricingLevels' => [['id' => $this->unknownId()->value, 'name' => 'Lost']]], $as)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['pricingLevels.0.id']]]);
        $changed = $this->callOperationFromRead('PATCH', $path, ['pricingLevels' => [
            ['id' => $b, 'name' => 'Kit B', 'memberPrice' => self::money(3200), 'nonmemberPrice' => self::money(4000), 'materialsFee' => self::money(2500), 'limit' => 3],
            ['name' => 'Kit C', 'memberPrice' => self::money(3000), 'nonmemberPrice' => self::money(4000), 'materialsFee' => self::money(4000)],
        ]], $as)->assertStatus(200);

        $changed->assertJsonCount(3, 'pricingLevels')
            ->assertJsonPath('pricingLevels.0.id', $b)->assertJsonPath('pricingLevels.0.memberPrice', self::money(3200))
            ->assertJsonPath('pricingLevels.1.name', 'Kit C')->assertJsonPath('pricingLevels.2.id', $a)->assertJsonPath('pricingLevels.2.retired', true);
        $this->assertNotNull($this->stored(PricingLevel::class)->where('public_id', $a)->sole()->retired_at, 'A level left out is retired, never deleted.');
        [, $reader] = $this->signedIn([Permission::EventsProgramView]);
        $this->callOperation('GET', $path, headers: $reader)->assertStatus(200)->assertJsonCount(2, 'pricingLevels');
        $this->callOperationFromRead('PATCH', $path, ['pricingLevels' => [['id' => $a, 'name' => 'Kit A', 'memberPrice' => self::money(3000)]]], $as)->assertStatus(200)
            ->assertJsonPath('pricingLevels.0.id', $a)->assertJsonPath('pricingLevels.0.retired', false);
    }

    public function test_a_program_limits_its_seats_by_its_own_number_or_by_its_levels_never_both(): void
    {
        [, $as] = $this->signedIn([Permission::EventsProgramCreate, Permission::EventsProgramDelete, Permission::EventsProgramEdit, Permission::EventsProgramInstructorCreate, Permission::EventsProgramInstructorDelete, Permission::EventsProgramView]);
        $words = 'You can\'t limit the seats both here and on the options. Clear the seats, or each option\'s number.';
        $this->callOperationFromRead('POST', '/api/v1/programs', ['type' => 'class', 'name' => 'Both', 'seats' => 6, 'pricingLevels' => [['limit' => 2]]], $this->making($as))
            ->assertStatus(400)->assertJsonPath('error.fields', ['seats' => $words]);
        $made = $this->callOperationFromRead('POST', '/api/v1/programs', ['type' => 'class', 'name' => 'By levels', 'pricingLevels' => [['name' => 'A', 'limit' => 2], ['name' => 'B', 'limit' => 3]]], $this->making($as))->assertStatus(201)->assertJsonPath('seats', null);

        $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$made->json('id'), ['seats' => 4], $as)->assertStatus(400)->assertJsonPath('error.fields', ['seats' => $words]);
    }

    public function test_a_change_may_empty_the_description_and_spaces_alone_are_no_description(): void
    {
        [, $as] = $this->signedIn([Permission::EventsProgramCreate, Permission::EventsProgramDelete, Permission::EventsProgramEdit, Permission::EventsProgramInstructorCreate, Permission::EventsProgramInstructorDelete]);
        $program = $this->programs->withTwoPrices(memberPrice: 2000, nonmemberPrice: 3500, materialsFee: 1500, seats: 12);
        $path = '/api/v1/programs/'.$program->public_id;

        $this->callOperationFromRead('PATCH', $path, ['description' => 'Something to say'], $as)->assertStatus(200)->assertJsonPath('description', 'Something to say');
        $this->callOperationFromRead('PATCH', $path, ['description' => ''], $as)->assertStatus(200)->assertJsonPath('description', '')->assertJsonPath('name', $program->name);
        $this->assertSame('', $this->stored(Program::class)->whereKey($program->id)->sole()->description);
        $this->callOperationFromRead('PATCH', $path, ['description' => 'Back again'], $as)->assertStatus(200);
        $this->callOperationFromRead('PATCH', $path, ['description' => "  \n "], $as)->assertStatus(200)->assertJsonPath('description', '');
        $this->callOperationFromRead('PATCH', $path, ['name' => ''], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['name']]]);
    }

    public function test_a_description_is_kept_as_its_markdown_and_answered_beside_it_as_plain_text(): void
    {
        [, $as] = $this->signedIn([Permission::EventsProgramCreate, Permission::EventsProgramEdit]);
        $markdown = "## What you make\n\nA **tote bag**, _lined_, to\ntake home.\n\n- Wear [closed shoes](https://example.org/shoes \"Shoes\").\n1. Bring \\*nothing\\* &amp; come.\n\n> Ask at <https://example.org>.\n\n---\n\n![A bag](file:abc) and <b>bold</b>";

        $response = $this->callOperationFromRead('POST', '/api/v1/programs', ['type' => 'class', 'name' => 'Tote bag', 'description' => $markdown], $this->making($as));

        $response->assertStatus(201)->assertJsonPath('description', $markdown)
            ->assertJsonPath('descriptionText', "What you make\nA tote bag, lined, to take home.\nWear closed shoes.\nBring *nothing* & come.\nAsk at https://example.org.\n![A bag](file:abc) and <b>bold</b>");
    }

    public function test_the_lines_sent_replace_the_programs_whole_and_each_change_of_a_line_is_audited(): void
    {
        [$admin, $as] = $this->signedIn([Permission::EventsProgramCreate, Permission::EventsProgramDelete, Permission::EventsProgramEdit, Permission::EventsProgramInstructorCreate, Permission::EventsProgramInstructorDelete]);
        $program = $this->programs->forMembers();
        $path = '/api/v1/programs/'.$program->public_id;
        $lineEntries = static fn (string $action): int => DB::table('audit_entries')->where('record_type', 'programAgeLine')->where('operation_id', 'changeProgram')->where('actor_person_id', $admin->public_id)->where('action', $action)->count();

        $this->callOperationFromRead('PATCH', $path, ['whoCanCome' => ['audience' => 'everyone', 'ageLines' => [['fromAge' => 0, 'line' => 'withGuardian'], ['fromAge' => 18, 'line' => 'alone']]]], $as)->assertStatus(200)
            ->assertJsonPath('whoCanCome.ageLines.0.line', 'withGuardian')->assertJsonPath('whoCanCome.ageLines.1.line', 'alone')->assertJsonPath('whoCanCome.ageLines.2.line', 'alone');
        $this->assertSame([1, 1, 0], [$lineEntries('updated'), $lineEntries('created'), $lineEntries('deleted')]);

        $this->callOperationFromRead('PATCH', $path, ['whoCanCome' => ['audience' => 'everyone', 'ageLines' => [['fromAge' => 16, 'line' => 'notAtAll']]]], $as)->assertStatus(200)
            ->assertJsonPath('whoCanCome.ageLines.0.line', 'alone')->assertJsonPath('whoCanCome.ageLines.1.line', 'notAtAll')->assertJsonPath('whoCanCome.ageLines.2.line', 'alone');
        $this->assertSame([1, 2, 2], [$lineEntries('updated'), $lineEntries('created'), $lineEntries('deleted')]);
        $this->assertSame([16], DB::table('program_age_lines')->where('program_id', $program->id)->pluck('from_age')->all());

        $this->callOperationFromRead('PATCH', $path, ['whoCanCome' => ['audience' => 'everyone', 'ageLines' => []]], $as)->assertStatus(200)->assertJsonPath('whoCanCome.ageLines.1.line', 'alone');
        $this->assertSame(0, DB::table('program_age_lines')->where('program_id', $program->id)->count());
        $this->assertSame(3, $lineEntries('deleted'));
    }

    public function test_the_lines_follow_the_bands_as_the_setting_sets_them_now(): void
    {
        [, $as] = $this->signedIn([Permission::EventsProgramView, Permission::EventsProgramCreate, Permission::EventsProgramDelete, Permission::EventsProgramEdit, Permission::EventsProgramInstructorCreate, Permission::EventsProgramInstructorDelete]);
        $program = $this->programs->program(new NewProgram('Banded '.$this->unknownId()->value, '', [new PricingLevelInput(null, null, null, null, null, null, null)], null, null, [['fromAge' => 16, 'line' => AgeLine::WithGuardian]], ProgramType::ClassProgram));
        $path = '/api/v1/programs/'.$program->public_id;

        $this->settings->set(PeopleSettings::AGE_BANDS, [0, 12, 16]);

        $this->callOperation('GET', $path, headers: $as)->assertStatus(200)->assertJsonPath('whoCanCome.ageLines', [
            ['fromAge' => 0, 'untilAge' => 12, 'line' => 'alone'],
            ['fromAge' => 12, 'untilAge' => 16, 'line' => 'alone'],
            ['fromAge' => 16, 'untilAge' => null, 'line' => 'withGuardian'],
        ]);
        $this->callOperationFromRead('PATCH', $path, ['whoCanCome' => ['audience' => 'everyone', 'ageLines' => [['fromAge' => 12, 'line' => 'notAtAll']]]], $as)->assertStatus(200)->assertJsonPath('whoCanCome.ageLines.1.line', 'notAtAll');
        $this->callOperationFromRead('PATCH', $path, ['whoCanCome' => ['audience' => 'everyone', 'ageLines' => [['fromAge' => 18, 'line' => 'notAtAll']]]], $as)->assertStatus(422)->assertJsonPath('error.code', 'ageBandUnknown');
    }

    public function test_the_programs_not_retired_are_listed_by_name_in_pages(): void
    {
        [, $as] = $this->signedIn([Permission::EventsProgramView]);
        $tail = $this->unknownId()->value;
        $made = [];
        foreach (['Program C '.$tail, 'Program A '.$tail, 'Program B '.$tail] as $name) {
            $made[$name] = $this->programs->program(new NewProgram($name, '', [new PricingLevelInput(null, null, null, new Money(0, self::CURRENCY), null, null, null)], 3600, 5, [], ProgramType::ClassProgram));
        }

        $first = $this->callOperation('GET', '/api/v1/programs?limit=2', headers: $as)->assertStatus(200);
        $programs = $this->listed($as);
        $listed = array_column($programs, 'name');

        $this->assertCount(2, (array) $first->json('items'));
        $this->assertIsString($first->json('nextCursor'));
        $ours = array_values(array_filter($listed, static fn (string $name): bool => str_ends_with($name, $tail)));
        $this->assertSame(['Program A '.$tail, 'Program B '.$tail, 'Program C '.$tail], $ours);
        $ids = array_column($programs, 'id');
        $this->assertSame(count($ids), count(array_unique($ids)), 'No program is listed on two pages.');
        $this->callOperation('GET', '/api/v1/programs?cursor=madeUp', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['cursor']]]);
    }

    public function test_a_search_keeps_to_the_programs_whose_name_holds_every_word_and_a_page_costs_the_same_however_many(): void
    {
        [, $as] = $this->signedIn([Permission::EventsProgramView]);
        $few = $this->unknownId()->value;
        $many = $this->unknownId()->value;
        $wanted = $this->programs->program(new NewProgram("Welding basics {$few}", '', [new PricingLevelInput(null, null, null, new Money(0, self::CURRENCY), null, null, null)], 3600, 5, [], ProgramType::ClassProgram));
        foreach (["Welding further {$few}", "Lathe basics {$few}"] as $name) {
            $this->programs->program(new NewProgram($name, '', [new PricingLevelInput(null, null, null, new Money(0, self::CURRENCY), null, null, null)], 3600, 5, [], ProgramType::ClassProgram));
        }
        foreach (range(1, 6) as $n) {
            $this->programs->program(new NewProgram("Program {$many} {$n}", '', [new PricingLevelInput(null, null, null, new Money(0, self::CURRENCY), null, null, null)], 3600, 5, [], ProgramType::ClassProgram));
        }
        $searched = fn (string $words): array => array_column((array) $this->callOperation('GET', '/api/v1/programs?'.http_build_query(['limit' => 200, 'search' => $words]), headers: $as)->assertStatus(200)->json('items'), 'id');
        $searched($few);

        $this->assertSame([$wanted->public_id], $searched("BASICS welding {$few}"));
        $count = 0;
        DB::listen(static function () use (&$count): void {
            $count++;
        });
        $before = $count;
        $this->assertCount(3, $searched($few));
        $forFew = $count - $before;
        $before = $count;
        $this->assertCount(6, $searched($many));
        $this->assertSame($forFew, $count - $before, 'A page costs the same statements however many rows it holds.');
    }

    public function test_a_retired_program_is_listed_no_more_is_still_read_and_a_second_retiring_answers_as_the_first(): void
    {
        [, $as] = $this->signedIn([Permission::EventsProgramView, Permission::EventsProgramCreate, Permission::EventsProgramDelete, Permission::EventsProgramEdit, Permission::EventsProgramInstructorCreate, Permission::EventsProgramInstructorDelete]);
        $program = $this->programs->forMembers();
        $path = '/api/v1/programs/'.$program->public_id;

        $first = $this->callOperationFromRead('DELETE', $path, headers: $as)->assertStatus(200);
        $retiredAt = $first->json('retiredAt');
        $this->assertIsString($retiredAt);
        $this->travel(5)->minutes();
        $this->callOperationFromRead('DELETE', $path, headers: $as)->assertStatus(200)->assertJsonPath('retiredAt', $retiredAt);

        $this->callOperation('GET', $path, headers: $as)->assertStatus(200)->assertJsonPath('retiredAt', $retiredAt)->assertJsonPath('seats', $program->seats);
        $this->assertNotContains($program->name, $this->listedNames($as));
        $this->callOperationFromRead('PATCH', $path, ['name' => 'Kept name '.$this->unknownId()->value], $as)->assertStatus(200)->assertJsonPath('retiredAt', $retiredAt);
        $this->assertSame(1, $this->stored(Program::class)->whereKey($program->id)->count());
    }

    public function test_the_operations_are_refused_without_their_permission_and_to_a_personal_token_whose_role_asks_a_second_factor(): void
    {
        $program = $this->programs->forMembers();
        $path = '/api/v1/programs/'.$program->public_id;
        [, $nonmember] = $this->signedIn();
        [, $viewer] = $this->signedIn([Permission::EventsProgramView]);
        [, $personal] = $this->signedInWithPersonalToken([Permission::EventsProgramView, Permission::EventsProgramCreate, Permission::EventsProgramDelete, Permission::EventsProgramEdit, Permission::EventsProgramInstructorCreate, Permission::EventsProgramInstructorDelete]);

        $this->assertNotContains($program->name, $this->listedNames($nonmember), 'A program for members is not listed to a nonmember.');
        $this->callOperation('GET', $path, headers: $nonmember)->assertStatus(200)->assertJsonPath('whoCanCome.audience', 'members');
        $this->callOperation('GET', $path, headers: $viewer)->assertStatus(200);
        $this->callOperationFromRead('POST', '/api/v1/programs', ['type' => 'class', 'name' => 'Taken over'], $this->making($viewer))->assertStatus(403)->assertJsonPath('error.permission', 'events.program.create');
        $this->callOperationFromRead('PATCH', $path, ['name' => 'Taken over'], $viewer)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperationFromRead('DELETE', $path, headers: $viewer)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertNotContains($program->name, $this->listedNames($personal), 'A role\'s powers count for a personal token only while its person has a second factor set up.');
        $this->callOperationFromRead('POST', '/api/v1/programs', ['type' => 'class', 'name' => 'Taken over'], $this->making($personal))->assertStatus(403)->assertJsonPath('error.code', 'secondFactorNeeded');

        $stored = $this->stored(Program::class)->whereKey($program->id)->sole();
        $this->assertSame([$program->name, null], [$stored->name, $stored->retired_at]);
    }

    public function test_an_id_that_names_no_program_is_not_found(): void
    {
        [, $as] = $this->signedIn([Permission::EventsProgramView, Permission::EventsProgramCreate, Permission::EventsProgramDelete, Permission::EventsProgramEdit, Permission::EventsProgramInstructorCreate, Permission::EventsProgramInstructorDelete]);
        $unknown = '/api/v1/programs/'.$this->unknownId()->value;

        $this->callOperation('GET', $unknown, headers: $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperationFromRead('PATCH', $unknown, ['name' => 'No program'], $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperationFromRead('DELETE', $unknown, headers: $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
    }

    /**
     * The names of every program the list answers a caller, following its cursor.
     *
     * @param  array<string, string>  $headers  The caller's headers.
     * @return list<string>
     */
    private function listedNames(array $headers): array
    {
        return array_column($this->listed($headers), 'name');
    }

    /**
     * The ID and name of every program the list answers a caller, in the order of its pages, following its
     * cursor.
     *
     * @param  array<string, string>  $headers  The caller's headers.
     * @return list<array{id: string, name: string}>
     */
    private function listed(array $headers): array
    {
        $programs = [];
        $cursor = null;
        do {
            $response = $this->callOperation('GET', '/api/v1/programs?limit=200'.($cursor === null ? '' : '&cursor='.$cursor), headers: $headers)->assertStatus(200);
            foreach ((array) $response->json('items') as $item) {
                $programs[] = ['id' => (string) ((array) $item)['id'], 'name' => (string) ((array) $item)['name']];
            }
            $next = $response->json('nextCursor');
            $cursor = is_string($next) ? $next : null;
        } while ($cursor !== null);

        return $programs;
    }
}

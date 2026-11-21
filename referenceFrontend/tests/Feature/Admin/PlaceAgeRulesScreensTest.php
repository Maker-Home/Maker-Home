<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Http\Middleware\AnswerModal;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\AccessRecordWords;
use Psr\Log\LoggerInterface;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;
use Tests\Support\MemoryLogger;

/**
 * The Age rules card on a tool's and an area's page (docs/design.md AGE-4, PRM-13), with the client
 * faked: a row for each band with its line in force in words, the area above that sets one named with a
 * link to its page, and a sentence where every age is let in by themselves; Edit age rules, which opens
 * the form in a modal whose choices each say who they let in or shut out, with a note under a band an area
 * above holds; Save, which sends every band whole with the place's version tag through the reauthentication
 * and redraws the card in place; a save over another's change refused in place with what was chosen put
 * back; each refusal drawn beside its band, and one of the whole form above the rows; Edit drawn disabled
 * for a person who may not manage the place, and left out on a deleted one. And the words the access
 * record gives each reason the client knows.
 */
final class PlaceAgeRulesScreensTest extends AdminScreenTestCase
{
    /** The version tag of the tool and the area as the API answers them. */
    private const string TAG = '"rd36b7b3110816836da70cca8c8386b79"';

    /** The version tag of the tool after someone else changed it. */
    private const string NEWER = '"r0000000000000000000000000000beef"';

    public function test_a_tools_card_says_each_bands_line_in_force_and_offers_edit_in_a_modal(): void
    {
        $this->signInHolding(['access.tool.view', 'access.tool.manage']);
        $id = A::id('saw');
        $this->api->answer('GET', '/api/v1/tools/'.$id, 200, self::lines(['notAtAll', 'withGuardian', 'alone']) + PlaceScreensTest::tool('saw', 'Table saw'));

        $page = $this->get('/admin/tools/'.$id);

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['Requires', 'Age rules', 'Edit age rules', 'Under 16', 'Shut out', '16 to 17', 'Let in only while their guardian is present', '18 and over', 'Let in by themselves', 'Hardware']);
        $page->assertSee('href="http://localhost/admin/tools/'.$id.'/ageLines/edit" data-mh-modal data-mh-target="placeHead placeRequires placeAgeRules" data-testid="editAgeRules"', false);
        $page->assertDontSee('Every age is let in by themselves.')->assertDontSee('data-testid="ageRuleFrom"', false);
    }

    public function test_an_areas_card_says_its_own_lines(): void
    {
        $this->signInHolding(['access.area.view', 'access.area.manage']);
        $id = A::id('wood');
        $this->api->answer('GET', '/api/v1/areas/'.$id, 200, ['hardware' => []] + self::lines(['withGuardian', 'withGuardian', 'alone']) + PlaceScreensTest::area('wood', 'Wood shop'));
        $this->api->answer('GET', '/api/v1/areas', 200, A::list([PlaceScreensTest::area('wood', 'Wood shop')]));

        $page = $this->get('/admin/areas/'.$id);

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['Age rules', 'Under 16', 'Let in only while their guardian is present', '16 to 17', 'Let in only while their guardian is present', '18 and over', 'Let in by themselves', 'Areas inside']);
        $page->assertSee('href="http://localhost/admin/areas/'.$id.'/ageLines/edit"', false);
    }

    public function test_a_line_in_force_from_an_area_above_names_that_area_with_a_link_to_its_page(): void
    {
        $this->signInHolding(['access.tool.view', 'access.area.view']);
        $id = A::id('saw');
        $wood = ['id' => A::id('wood'), 'etag' => '"r350b2c0d4deeb08ae6ca12a5fc98299c"', 'name' => 'Wood shop'];
        $this->api->answer('GET', '/api/v1/tools/'.$id, 200, self::lines(['notAtAll', 'withGuardian', 'alone'], [$wood, null, null], ['alone', 'withGuardian', 'alone']) + PlaceScreensTest::tool('saw', 'Table saw'));

        $card = InPlace::part((string) $this->get('/admin/tools/'.$id)->assertOk()->getContent(), 'placeAgeRules');

        $this->assertMatchesRegularExpression('#Shut out\s*<div class="form-hint" data-testid="ageRuleFrom">Set by\s*<a href="http://localhost/admin/areas/'.A::id('wood').'">Wood shop</a>,\s*which holds here\.</div>#', $card);
        $this->assertSame(1, substr_count($card, 'data-testid="ageRuleFrom"'), 'Only the band the area sets names it.');
    }

    public function test_where_every_line_in_force_is_alone_the_card_says_every_age_is_let_in(): void
    {
        $this->signInHolding(['access.tool.view', 'access.tool.manage']);
        $id = A::id('printer');
        $this->api->answer('GET', '/api/v1/tools/'.$id, 200, self::lines(['alone', 'alone', 'alone']) + PlaceScreensTest::tool('printer', 'Printer'));

        $this->get('/admin/tools/'.$id)->assertOk()->assertSeeInOrder(['Age rules', 'Every age is let in by themselves.', 'Under 16', 'Let in by themselves']);
    }

    public function test_the_form_offers_each_band_the_three_settings_labelled_with_what_they_do_and_notes_a_band_an_area_above_holds(): void
    {
        $this->signInHolding(['access.tool.view', 'access.tool.manage']);
        $id = A::id('saw');
        $wood = ['id' => A::id('wood'), 'etag' => '"r350b2c0d4deeb08ae6ca12a5fc98299c"', 'name' => 'Wood shop'];
        $this->api->answer('GET', '/api/v1/tools/'.$id, 200, self::lines(['notAtAll', 'withGuardian', 'alone'], [$wood, null, null], ['alone', 'withGuardian', 'alone']) + PlaceScreensTest::tool('saw', 'Table saw'));

        $form = $this->get('/admin/tools/'.$id.'/ageLines/edit');

        self::assertAdminPage($form);
        $form->assertSeeInOrder([
            'Age rules of Table saw',
            'Under 16', 'Alone: let in by themselves', 'With a guardian: let in only while their guardian is present', 'Not at all: shut out',
            'Wood shop sets “Shut out” for this age, which holds here whatever is chosen.',
            '16 to 17', 'Alone: let in by themselves', '18 and over', 'Not at all: shut out', 'Save',
        ]);
        $form->assertDontSee('These rules hold for every tool and area inside');
        $html = (string) $form->getContent();
        $this->assertSame(1, substr_count($html, 'data-testid="ageLineFromAbove"'));
        $this->assertMatchesRegularExpression('#name="ageLines\[0\]\[line\]" value="alone" checked#', $html, 'A row starts from the place\'s own line.');
        $this->assertMatchesRegularExpression('#name="ageLines\[16\]\[line\]" value="withGuardian" checked#', $html, 'A row is named by the age its band starts at.');
        $form->assertSee('<input type="hidden" name="etag" value="'.e(self::TAG).'">', false);
        $form->assertSee('action="http://localhost/admin/tools/'.$id.'/ageLines"', false)->assertSee('name="_method" value="PUT"', false);
    }

    public function test_an_areas_form_says_its_rules_hold_for_everything_inside_it(): void
    {
        $this->signInHolding(['access.area.view', 'access.area.manage']);
        $id = A::id('wood');
        $this->api->answer('GET', '/api/v1/areas/'.$id, 200, ['hardware' => []] + self::lines(['alone', 'alone', 'alone']) + PlaceScreensTest::area('wood', 'Wood & metal'));

        $this->get('/admin/areas/'.$id.'/ageLines/edit')->assertOk()
            ->assertSeeInOrder(['Age rules of Wood &amp; metal', 'These rules hold for every tool and area inside Wood &amp; metal.', 'Under 16'], false);
    }

    public function test_save_sends_every_band_whole_through_the_reauthentication_and_redraws_the_card_in_place(): void
    {
        $this->signInHolding(['access.tool.view', 'access.tool.manage']);
        $id = A::id('saw');
        $page = 'http://localhost/admin/tools/'.$id;
        $before = self::lines(['alone', 'withGuardian', 'alone']) + PlaceScreensTest::tool('saw', 'Table saw');
        $after = self::lines(['notAtAll', 'withGuardian', 'alone']) + PlaceScreensTest::tool('saw', 'Table saw');
        $input = self::sent(['notAtAll', 'withGuardian', 'alone']);
        $this->api->answer('GET', '/api/v1/tools/'.$id, 200, $before);
        $this->api->answer('GET', '/api/v1/tools/'.$id, 200, $before);

        $this->sendThroughReauthentication('PUT', '/api/v1/tools/'.$id.'/ageLines', 200, $after, '/admin/tools/'.$id.'/ageLines/edit', 'PUT', '/admin/tools/'.$id.'/ageLines',
            $input, 'setToolAgeLines', ['toolId' => $id])
            ->assertRedirect('/admin/tools/'.$id);
        $this->assertSame(['ageLines' => [['fromAge' => 0, 'line' => 'notAtAll'], ['fromAge' => 16, 'line' => 'withGuardian'], ['fromAge' => 18, 'line' => 'alone']]],
            $this->api->callsTo('PUT', '/api/v1/tools/'.$id.'/ageLines')[1]['body']);
        $this->assertSame([self::TAG, self::TAG], array_map(static fn (array $call): ?string => $call['headers']['If-Match'] ?? null, $this->api->callsTo('PUT', '/api/v1/tools/'.$id.'/ageLines')),
            'The form kept through the dialog sends the tag it was drawn with.');

        $this->api->answer('PUT', '/api/v1/tools/'.$id.'/ageLines', 200, $after);
        $this->api->answer('GET', '/api/v1/tools/'.$id, 200, $after);
        $this->call('PUT', '/admin/tools/'.$id.'/ageLines', $input, [], [], InPlace::fromModal($page))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $page);
        $redrawn = $this->get($page, InPlace::read('placeAgeRules'))->assertOk();

        $card = InPlace::part((string) $redrawn->getContent(), 'placeAgeRules');
        $this->assertMatchesRegularExpression('#Under 16</dt>\s*<dd class="col-7" data-testid="ageRule">\s*Shut out#', $card);
        $redrawn->assertSee('data-mh-notice data-testid="done">Age rules saved. Scans here are checked against them from now on.</div>', false);
    }

    public function test_a_save_with_nothing_changed_sends_nothing_and_a_change_sends_each_bands_own_line_never_the_line_in_force(): void
    {
        $this->signInHolding(['access.tool.view', 'access.tool.manage']);
        $id = A::id('saw');
        $wood = ['id' => A::id('wood'), 'etag' => '"r350b2c0d4deeb08ae6ca12a5fc98299c"', 'name' => 'Wood shop'];
        $this->api->fallback('GET', '/api/v1/tools/'.$id, 200, self::lines(['notAtAll', 'withGuardian', 'alone'], [$wood, null, null], ['alone', 'withGuardian', 'alone']) + PlaceScreensTest::tool('saw', 'Table saw'));
        $drawn = self::formInput((string) $this->get('/admin/tools/'.$id.'/ageLines/edit')->assertOk()->getContent());

        $this->put('/admin/tools/'.$id.'/ageLines', $drawn)->assertRedirect('/admin/tools/'.$id);
        $this->assertCount(0, $this->api->callsTo('PUT', '/api/v1/tools/'.$id.'/ageLines'), 'Nothing changed, so nothing is sent.');

        $drawn['ageLines'][18]['line'] = 'withGuardian';
        $this->api->answer('PUT', '/api/v1/tools/'.$id.'/ageLines', 200, self::lines(['notAtAll', 'withGuardian', 'withGuardian']) + PlaceScreensTest::tool('saw', 'Table saw'));
        $this->put('/admin/tools/'.$id.'/ageLines', $drawn)->assertRedirect('/admin/tools/'.$id);
        $this->assertSame(['ageLines' => [['fromAge' => 0, 'line' => 'alone'], ['fromAge' => 16, 'line' => 'withGuardian'], ['fromAge' => 18, 'line' => 'withGuardian']]],
            $this->api->callsTo('PUT', '/api/v1/tools/'.$id.'/ageLines')[0]['body'], 'Under 16 is sent as its own line, not the line the area above holds it to.');
    }

    public function test_a_save_over_another_change_is_refused_in_place_with_what_was_chosen_put_back_and_the_tag_it_was_sent_with(): void
    {
        $this->signInHolding(['access.tool.view', 'access.tool.manage']);
        $id = A::id('saw');
        $this->api->answer('GET', '/api/v1/tools/'.$id, 200, self::lines(['alone', 'alone', 'alone']) + PlaceScreensTest::tool('saw', 'Table saw'));
        $this->api->answer('PUT', '/api/v1/tools/'.$id.'/ageLines', 412, A::refusal('changedSinceRead', 'Someone changed this since you opened it. Open it again and make your change there.'));
        $this->api->answer('GET', '/api/v1/tools/'.$id, 200, ['etag' => self::NEWER] + self::lines(['notAtAll', 'alone', 'alone']) + PlaceScreensTest::tool('saw', 'Table saw'));

        $answer = $this->put('/admin/tools/'.$id.'/ageLines', self::sent(['alone', 'alone', 'notAtAll']));

        $answer->assertRedirect('/admin/tools/'.$id.'/ageLines/edit');
        $this->assertSame(self::TAG, $this->api->callsTo('PUT', '/api/v1/tools/'.$id.'/ageLines')[0]['headers']['If-Match'] ?? null);
        $form = $this->get('/admin/tools/'.$id.'/ageLines/edit')->assertOk();
        $form->assertSeeInOrder(['data-testid="refusal"', 'Someone changed this since you opened it. Open it again and make your change there.', 'Under 16'], false);
        $html = (string) $form->getContent();
        $this->assertMatchesRegularExpression('#name="ageLines\[18\]\[line\]" value="notAtAll" checked#', $html, 'What was chosen is put back.');
        $form->assertSee('<input type="hidden" name="etag" value="'.e(self::TAG).'">', false);
    }

    public function test_a_second_press_of_a_save_already_made_reads_as_done_and_sends_nothing(): void
    {
        $this->signInHolding(['access.tool.view', 'access.tool.manage']);
        $id = A::id('saw');
        $this->api->fallback('GET', '/api/v1/tools/'.$id, 200, self::lines(['notAtAll', 'alone', 'alone']) + PlaceScreensTest::tool('saw', 'Table saw'));

        $this->put('/admin/tools/'.$id.'/ageLines', self::sent(['notAtAll', 'alone', 'alone']))->assertRedirect('/admin/tools/'.$id);

        $this->assertCount(0, $this->api->callsTo('PUT', '/api/v1/tools/'.$id.'/ageLines'));
        $this->get('/admin/tools/'.$id)->assertSee('data-mh-notice data-testid="done">Age rules saved. Scans here are checked against them from now on.</div>', false);
    }

    public function test_a_form_sent_without_its_tag_sends_nothing_and_is_drawn_as_the_server_would_with_the_fault_logged(): void
    {
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        $this->signInHolding(['access.tool.view', 'access.tool.manage']);
        $id = A::id('saw');
        $this->api->fallback('GET', '/api/v1/tools/'.$id, 200, self::lines(['alone', 'alone', 'alone']) + PlaceScreensTest::tool('saw', 'Table saw'));

        $answer = $this->put('/admin/tools/'.$id.'/ageLines', ['ageLines' => [0 => ['line' => 'notAtAll'], 16 => ['line' => 'alone'], 18 => ['line' => 'alone']]]);

        $answer->assertRedirect('/admin/tools/'.$id.'/ageLines/edit');
        $this->assertCount(0, $this->api->callsTo('PUT', '/api/v1/tools/'.$id.'/ageLines'));
        $this->assertTrue($log->has('error', RefusalsForPeople::UNTAGGED));
        $form = (string) $this->get('/admin/tools/'.$id.'/ageLines/edit')->assertSeeInOrder(['data-testid="refusal"', 'Open it first, then save.'], false)->getContent();
        $this->assertMatchesRegularExpression('#name="ageLines\[0\]\[line\]" value="notAtAll" checked#', $form, 'What was chosen is put back.');
    }

    public function test_a_form_drawn_with_no_tag_sends_the_empty_one_and_the_save_goes_through(): void
    {
        $this->signInHolding(['access.tool.view', 'access.tool.manage']);
        $id = A::id('saw');
        $this->api->fallback('GET', '/api/v1/tools/'.$id, 200, self::lines(['alone', 'alone', 'alone']) + PlaceScreensTest::tool('saw', 'Table saw'));
        $this->api->answer('PUT', '/api/v1/tools/'.$id.'/ageLines', 200, self::lines(['notAtAll', 'alone', 'alone']) + PlaceScreensTest::tool('saw', 'Table saw'));

        $this->put('/admin/tools/'.$id.'/ageLines', ['etag' => ''] + self::sent(['notAtAll', 'alone', 'alone']))->assertRedirect('/admin/tools/'.$id);

        $this->assertSame([''], array_map(static fn (array $call): ?string => $call['headers']['If-Match'] ?? null, $this->api->callsTo('PUT', '/api/v1/tools/'.$id.'/ageLines')),
            'The frontend refuses nothing for lack of a tag: the server decides.');
    }

    public function test_a_refused_band_is_drawn_beside_its_row_in_the_servers_words(): void
    {
        $this->signInHolding(['access.area.view', 'access.area.manage']);
        $id = A::id('wood');
        $this->api->fallback('GET', '/api/v1/areas/'.$id, 200, ['hardware' => []] + self::lines(['alone', 'alone', 'alone']) + PlaceScreensTest::area('wood', 'Wood shop'));
        $this->api->answer('PUT', '/api/v1/areas/'.$id.'/ageLines', 422, A::refusal('ageBandUnknown', 'The age groups changed. Look again before you save.', ['ageLines.1.fromAge' => 'No age group starts at 16 now.']));

        $answer = $this->put('/admin/areas/'.$id.'/ageLines', self::sent(['alone', 'notAtAll', 'alone']));

        $answer->assertRedirect('/admin/areas/'.$id.'/ageLines/edit');
        $form = (string) $this->get('/admin/areas/'.$id.'/ageLines/edit')->assertOk()->assertSeeInOrder(['data-testid="refusal"', 'The age groups changed. Look again before you save.', 'Under 16'], false)->getContent();
        $this->assertMatchesRegularExpression('#name="ageLines\[16\]\[line\]" value="notAtAll" checked#', $form, 'The row keeps what was chosen.');
        $this->assertMatchesRegularExpression('#name="ageLines\[16\]\[line\]" value="notAtAll" checked.*?<div class="invalid-feedback d-block" data-testid="ageLineFault">No age group starts at 16 now.</div>\s*</div>\s*<div class="mb-3" data-testid="ageLineRow">\s*<div class="form-label" aria-hidden="true">18 and over#s', $form, 'It is drawn beside its own row.');
        $this->assertSame(1, substr_count($form, 'data-testid="ageLineFault"'));
    }

    public function test_after_a_refusal_a_choice_is_put_back_only_on_the_band_it_was_chosen_for(): void
    {
        $this->signInHolding(['access.tool.view', 'access.tool.manage']);
        $id = A::id('saw');
        $this->api->answer('GET', '/api/v1/tools/'.$id, 200, self::lines(['alone', 'alone', 'alone']) + PlaceScreensTest::tool('saw', 'Table saw'));
        $this->api->answer('PUT', '/api/v1/tools/'.$id.'/ageLines', 422, A::refusal('ageBandUnknown', 'The age groups changed. Look again before you save.', ['ageLines.1.fromAge' => 'No age group starts at 16 now.']));
        $moved = ['ageLines' => [
            ['fromAge' => 0, 'untilAge' => 14, 'line' => 'alone', 'lineInForce' => 'alone', 'lineInForceFrom' => null],
            ['fromAge' => 14, 'untilAge' => 18, 'line' => 'alone', 'lineInForce' => 'alone', 'lineInForceFrom' => null],
            ['fromAge' => 18, 'untilAge' => null, 'line' => 'alone', 'lineInForce' => 'alone', 'lineInForceFrom' => null],
        ]];
        $this->api->answer('GET', '/api/v1/tools/'.$id, 200, $moved + PlaceScreensTest::tool('saw', 'Table saw'));

        $this->put('/admin/tools/'.$id.'/ageLines', self::sent(['alone', 'notAtAll', 'alone']))->assertRedirect('/admin/tools/'.$id.'/ageLines/edit');

        $form = (string) $this->get('/admin/tools/'.$id.'/ageLines/edit')->assertOk()->assertSeeInOrder(['Under 14', '14 to 17', '18 and over'])->getContent();
        $this->assertMatchesRegularExpression('#name="ageLines\[14\]\[line\]" value="alone" checked#', $form, 'The choice made for 16 to 17 does not land on 14 to 17.');
        $this->assertStringNotContainsString('value="notAtAll" checked', $form);
    }

    public function test_a_refusal_of_the_whole_form_is_drawn_above_the_rows_in_the_servers_words_and_after_one_whose_outcome_is_not_known_the_tag_sent_is_put_back(): void
    {
        $this->signInHolding(['access.tool.view', 'access.tool.manage']);
        $id = A::id('saw');
        $this->api->answer('GET', '/api/v1/tools/'.$id, 200, self::lines(['alone', 'alone', 'alone']) + PlaceScreensTest::tool('saw', 'Table saw'));
        $this->api->answer('PUT', '/api/v1/tools/'.$id.'/ageLines', 503, A::refusal('unavailable', 'You can\'t change age lines until the update finishes.'));
        $this->api->answer('GET', '/api/v1/tools/'.$id, 200, ['etag' => self::NEWER] + self::lines(['notAtAll', 'alone', 'alone']) + PlaceScreensTest::tool('saw', 'Table saw'));

        $answer = $this->put('/admin/tools/'.$id.'/ageLines', self::sent(['notAtAll', 'alone', 'alone']));

        $answer->assertRedirect('/admin/tools/'.$id.'/ageLines/edit');
        $this->get('/admin/tools/'.$id.'/ageLines/edit')->assertOk()->assertSeeInOrder(['data-testid="refusal"', 'You can&#039;t change age lines until the update finishes.', 'Under 16'], false)
            ->assertSee('<input type="hidden" name="etag" value="'.e(self::TAG).'">', false);
    }

    public function test_a_person_who_may_not_manage_the_tool_sees_the_card_with_edit_drawn_disabled(): void
    {
        $this->signInHolding(['access.tool.view']);
        $id = A::id('saw');
        $this->api->answer('GET', '/api/v1/tools/'.$id, 200, self::lines(['notAtAll', 'withGuardian', 'alone']) + PlaceScreensTest::tool('saw', 'Table saw'));

        $page = $this->get('/admin/tools/'.$id);

        $page->assertSeeInOrder(['Age rules', 'Under 16', 'Shut out'])->assertDontSee('/ageLines/edit"', false);
        PlaceScreensTest::assertDrawnDisabled($page, 'editAgeRules');
    }

    public function test_a_deleted_tool_shows_its_card_and_no_edit(): void
    {
        $this->signInHolding(['access.tool.view', 'access.tool.manage']);
        $id = A::id('saw');
        $this->api->answer('GET', '/api/v1/tools/'.$id, 200, ['retiredAt' => PlaceScreensTest::moment()] + self::lines(['notAtAll', 'withGuardian', 'alone']) + PlaceScreensTest::tool('saw', 'Table saw'));

        $page = $this->get('/admin/tools/'.$id);

        $page->assertSeeInOrder(['Age rules', 'Under 16', 'Shut out'])->assertDontSee('data-testid="editAgeRules"', false);
    }

    public function test_the_access_record_gives_every_reason_its_words(): void
    {
        $words = [
            'agreementMissing' => 'Waiver not signed', 'ageLimit' => 'Age limit', 'guardianRequired' => 'Guardian needed',
            'certificationMissing' => 'Certification missing', 'certificationExpired' => 'Certification expired',
            'passNotValidNow' => 'Pass not valid now', 'passNotValidHere' => 'Pass not valid here', 'registrationCanceled' => 'Registration canceled',
            'addressNotConfirmed' => 'Email not confirmed', 'instructorNotPresent' => 'Instructor not present',
        ];
        foreach ($words as $reason => $said) {
            $this->assertSame($said, AccessRecordWords::reason($reason));
        }
    }

    /**
     * A place's age lines as the API answers them, for the three bands under 16, 16 to 17 and 18 and over.
     *
     * @param  list<string>  $inForce  Each band's line in force.
     * @param  list<?array<string, string>>  $from  The area above that sets each band's line in force; null for none.
     * @param  ?list<string>  $own  Each band's own line; the line in force where null.
     * @return array<string, mixed>
     */
    private static function lines(array $inForce, array $from = [null, null, null], ?array $own = null): array
    {
        $bands = [[0, 16], [16, 18], [18, null]];
        $lines = [];
        foreach ($bands as $at => [$fromAge, $untilAge]) {
            $lines[] = ['fromAge' => $fromAge, 'untilAge' => $untilAge, 'line' => ($own ?? $inForce)[$at], 'lineInForce' => $inForce[$at], 'lineInForceFrom' => $from[$at]];
        }

        return ['ageLines' => $lines];
    }

    /**
     * A form as Save sends it for the three bands, by the age each starts at, with the tag it was drawn with.
     *
     * @param  list<string>  $chosen  The line chosen for each band.
     * @return array<string, mixed>
     */
    private static function sent(array $chosen): array
    {
        $form = [];
        foreach ([0, 16, 18] as $at => $fromAge) {
            $form[$fromAge] = ['line' => $chosen[$at]];
        }

        return ['ageLines' => $form, 'etag' => self::TAG];
    }

    /**
     * What the drawn form sends as it stands: its tag and each band's chosen line.
     *
     * @param  string  $html  The form's page.
     * @return array<string, mixed>
     */
    private static function formInput(string $html): array
    {
        preg_match('#<input type="hidden" name="etag" value="([^"]*)">#', $html, $tag);
        preg_match_all('#name="ageLines\[(\d+)\]\[line\]" value="(\w+)" checked#', $html, $checked, PREG_SET_ORDER);
        $form = [];
        foreach ($checked as [, $fromAge, $line]) {
            $form[(int) $fromAge]['line'] = $line;
        }

        return ['ageLines' => $form, 'etag' => html_entity_decode($tag[1] ?? '', ENT_QUOTES)];
    }
}

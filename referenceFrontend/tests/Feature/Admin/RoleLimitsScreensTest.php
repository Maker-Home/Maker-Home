<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Http\Controllers\Admin\Roles\ShowPersonRoles;
use App\Http\Middleware\RespondToModal;
use App\Services\Admin\AdminFeedback;
use App\Support\Kit\NoPermission;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;
use Tests\Support\ProgramAnswers;

/**
 * A holding of a role limited to one area, one program or one mailing list, and for a time
 * (docs/design.md PRM-5, PRM-6, PRM-7): what Give a role and a holding's Change offer as Limited to, each
 * from the API's answers, what each sends, the faults found before the API is asked and the API's refusals
 * drawn beside the field, and the line under each holding that says what it is limited to, on the person's
 * roles and on the report of who has which role.
 */
final class RoleLimitsScreensTest extends AdminScreenTestCase
{
    /**
     * The roles the bar of Who has which role offers as its Role filter, none unless a test answers them.
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->api->fallback('GET', '/api/v1/roles', 200, A::list([]));
    }

    /** What a person who may change roles holds. */
    private const array MAY_CHANGE = ['system.role.view', 'system.globalAdmin'];

    /** The version tag of a holding as the contract's samples give it, which a form drawn from it sends back. */
    private const string TAG = '"rbe701ba0d5e06b83a2dac5f435fad6dd"';

    /** The header the script sends from a modal. */
    private const array FROM_MODAL = [RespondToModal::HEADER => '1'];

    /**
     * A mailing list, as listMailingLists answers it to a caller who reads every list.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $name  Its name.
     * @return array<string, mixed>
     */
    private static function mailingList(string $word, string $name): array
    {
        return [
            'id' => A::id($word),
            'etag' => '"r0a283d7eafd57568596add29f6308802"', 'name' => $name, 'description' => 'A list.', 'takesSignUps' => false, 'type' => 'subscribed', 'openToPublic' => false,
            'inCharge' => 'system', 'size' => 3, 'createdAt' => A::MOMENT,
        ];
    }

    /**
     * A holding of the role Employee by the sample holder, limited as given.
     *
     * @param  string  $word  The word its id is made from.
     * @param  ?array{type: string, recordId: string}  $limit  What it is limited to; null for nothing.
     * @param  ?string  $endsAt  When it ends; null for no end.
     * @return array<string, mixed>
     */
    private static function holding(string $word, ?array $limit, ?string $endsAt = null): array
    {
        return ['etag' => '"rcac42c69b8c0771c987f078dc0ed1792"', ...A::roleGrant($word, 'sam', 'Sample Holder', 'front', 'Employee', endsAt: $endsAt), 'limit' => $limit];
    }

    /** Script the three reads Limited to is drawn from: two areas, one inside the other, a program and a list. */
    private function limitReads(): void
    {
        $this->api->respond('GET', '/api/v1/areas', 200, A::list([PlaceScreensTest::area('quarry', 'Quarry room'), PlaceScreensTest::area('loft', 'Quarry loft', parent: 'quarry')]));
        $this->api->respond('GET', '/api/v1/programs', 200, A::list([ProgramAnswers::program('binding', ['name' => 'Bookbinding basics'])]));
        $this->api->respond('GET', '/api/v1/mailingLists', 200, A::list([self::mailingList('stitchers', 'Stitchers news')]));
    }

    /**
     * Script what the give form reads.
     *
     * @param  string  $personId  The person's id.
     */
    private function giveFormReads(string $personId): void
    {
        $this->api->respond('GET', '/api/v1/roles', 200, A::list([A::role('front', 'Employee')]));
        $this->api->respond('GET', '/api/v1/people/'.$personId, 200, A::person('sam', 'Sample Holder'));
        $this->limitReads();
    }

    /**
     * Script the person's record with the roles they hold, as the change form and the person's roles read it.
     *
     * @param  string  $personId  The person's id.
     * @param  list<array<string, mixed>>  $held  The roles they hold.
     */
    private function personHolds(string $personId, array $held): void
    {
        $this->api->respond('GET', '/api/v1/people/'.$personId, 200, ['etag' => '"r76235e7582c7771e81cd76a05f8d6d8d"', ...A::person('sam', 'Sample Holder'), 'roles' => $held]);
    }

    /**
     * The select of Limited to on a page.
     *
     * @param  string  $html  The page.
     */
    private static function limitSelect(string $html): string
    {
        self::assertSame(1, preg_match('#<select[^>]*name="limit"[^>]*>.*?</select>#s', $html, $found), 'The page draws Limited to.');

        return $found[0] ?? '';
    }

    public function test_give_a_role_offers_everything_then_the_areas_as_their_tree_the_programs_and_the_lists_with_the_hint(): void
    {
        $this->signInHolding(self::MAY_CHANGE);
        $personId = A::id('sam');
        $this->giveFormReads($personId);

        $html = (string) $this->get('/admin/roles/people/'.$personId.'/give')->assertOk()->getContent();

        $select = self::limitSelect($html);
        $this->assertMatchesRegularExpression('#<option value="" selected>Everything</option>\s*<optgroup label="Areas">\s*<option value="area:'.A::id('quarry').'" >Quarry room</option>\s*<option value="area:'.A::id('loft').'" >\x{00A0}\x{00A0}\x{00A0}Quarry loft</option>\s*</optgroup>\s*<optgroup label="Programs">\s*<option value="program:'.A::id('binding').'" >Bookbinding basics</option>\s*</optgroup>\s*<optgroup label="Mailing lists">\s*<option value="mailingList:'.A::id('stitchers').'" >Stitchers news</option>\s*</optgroup>#u', $select);
        $this->assertStringContainsString('An area reaches that area and everything inside it. A program reaches the instructors&#039; own classes and the certifications it grants. A mailing list limits sending to that list.', $html);
        $this->assertSame('200', $this->api->callsTo('GET', '/api/v1/programs')[0]['query']['limit']);
        $this->assertSame('200', $this->api->callsTo('GET', '/api/v1/mailingLists')[0]['query']['limit']);
    }

    public function test_give_a_role_sends_its_reads_together_after_who_is_calling(): void
    {
        $this->signInHolding(self::MAY_CHANGE);
        $personId = A::id('sam');
        $this->giveFormReads($personId);

        $this->get('/admin/roles/people/'.$personId.'/give')->assertOk();

        $this->assertSame([['readOrganization', 'listRoles', 'readPerson', 'listAreas', 'listPrograms', 'listMailingLists']], $this->api->sentTogether);
    }

    public function test_change_sends_its_reads_together_after_who_is_calling(): void
    {
        $this->signInHolding(self::MAY_CHANGE);
        $personId = A::id('sam');
        $this->personHolds($personId, [self::holding('holding', null)]);
        $this->limitReads();

        $this->get('/admin/roles/people/'.$personId.'/'.A::id('holding').'/change')->assertOk();

        $this->assertSame([['readOrganization', 'readPerson', 'listAreas', 'listPrograms', 'listMailingLists']], $this->api->sentTogether);
    }

    public function test_a_group_whose_read_is_refused_holds_one_disabled_option_that_says_so(): void
    {
        $this->signInHolding(self::MAY_CHANGE);
        $personId = A::id('sam');
        $this->api->respond('GET', '/api/v1/roles', 200, A::list([A::role('front', 'Employee')]));
        $this->api->respond('GET', '/api/v1/people/'.$personId, 200, A::person('sam', 'Sample Holder'));
        $this->api->respond('GET', '/api/v1/areas', 403, A::refusal('permissionMissing', 'You may not see the areas.'));
        $this->api->respond('GET', '/api/v1/programs', 403, A::refusal('permissionMissing', 'You may not see the programs.'));
        $this->api->respond('GET', '/api/v1/mailingLists', 200, A::list([self::mailingList('stitchers', 'Stitchers news')]));

        $select = self::limitSelect((string) $this->get('/admin/roles/people/'.$personId.'/give')->assertOk()->getContent());

        $this->assertMatchesRegularExpression('#<optgroup label="Areas">\s*<option value="" disabled>Could not be read.</option>\s*</optgroup>\s*<optgroup label="Programs">\s*<option value="" disabled>Could not be read.</option>\s*</optgroup>#', $select);
        $this->assertStringContainsString('>Stitchers news</option>', $select);
        $this->assertSame(2, substr_count($select, 'Could not be read.'), 'The list that was read is offered whole.');
    }

    public function test_give_a_role_sends_each_type_of_limit_and_everything_sends_none(): void
    {
        $this->signInHolding(self::MAY_CHANGE);
        $personId = A::id('sam');
        $path = '/api/v1/people/'.$personId.'/roleGrants';
        $sent = ['' => null, 'area:'.A::id('loft') => ['type' => 'area', 'recordId' => A::id('loft')], 'program:'.A::id('binding') => ['type' => 'program', 'recordId' => A::id('binding')], 'mailingList:'.A::id('stitchers') => ['type' => 'mailingList', 'recordId' => A::id('stitchers')]];
        foreach (array_keys($sent) as $_) {
            $this->api->respond('POST', $path, 201, A::roleGrant('holding', 'sam', 'Sample Holder', 'front', 'Employee'));
        }

        foreach (array_keys($sent) as $value) {
            $this->from('/admin/roles/people/'.$personId)->post('/admin/roles/people/'.$personId, ['roleId' => A::id('front'), 'endsAt' => '', 'limit' => (string) $value])
                ->assertRedirect('/admin/roles/people/'.$personId)->assertSessionMissing(AdminFeedback::DONE);
        }

        $bodies = array_column($this->api->callsTo('POST', $path), 'body');
        $this->assertSame(['roleId' => A::id('front')], $bodies[0], 'Everything sends no limit.');
        foreach (array_values(array_filter($sent)) as $index => $limit) {
            $this->assertSame(['roleId' => A::id('front'), 'limit' => $limit], $bodies[$index + 1]);
        }
    }

    public function test_a_value_of_no_type_and_a_type_with_no_id_are_refused_beside_the_field_before_the_api_is_asked(): void
    {
        $this->signInHolding(self::MAY_CHANGE);
        $personId = A::id('sam');

        foreach (['garden:'.A::id('loft'), 'program:', A::id('loft'), 'program:short', 'area:../'.A::id('loft')] as $value) {
            $this->from('/admin/roles/people/'.$personId)->post('/admin/roles/people/'.$personId, ['roleId' => A::id('front'), 'endsAt' => '', 'limit' => $value])
                ->assertStatus(303)->assertRedirect('/admin/roles/people/'.$personId.'/give');
            $this->assertSame('Choose one of the choices.', session(AdminFeedback::REFUSAL.'.fields')['limit'] ?? null, $value.' is refused.');
        }
        $this->giveFormReads($personId);
        $html = (string) $this->get('/admin/roles/people/'.$personId.'/give')->getContent();

        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/people/'.$personId.'/roleGrants'));
        $this->assertStringContainsString('<select class="form-select is-invalid" id="giveLimit" name="limit"', $html);
        $this->assertStringContainsString('id="giveLimit-error">Choose one of the choices.</div>', $html);
    }

    public function test_the_servers_refusal_of_a_limit_is_drawn_beside_the_field_with_what_was_chosen(): void
    {
        $this->signInHolding(self::MAY_CHANGE);
        $personId = A::id('sam');
        $this->api->respond('POST', '/api/v1/people/'.$personId.'/roleGrants', 422, A::refusal('limitNotAllowed', 'The role could not be given.', ['limit.type' => 'This role gives nothing that may be limited to a program.']));

        $this->from('/admin/roles/people/'.$personId)->post('/admin/roles/people/'.$personId, ['roleId' => A::id('front'), 'endsAt' => '', 'limit' => 'program:'.A::id('binding')], self::FROM_MODAL)
            ->assertStatus(303)->assertRedirect('http://localhost/admin/roles/people/'.$personId.'/give');
        $this->giveFormReads($personId);
        $html = (string) $this->get('/admin/roles/people/'.$personId.'/give', self::FROM_MODAL)->getContent();

        $this->assertStringContainsString('data-mh-modal-refusal', $html);
        $this->assertStringContainsString('<select class="form-select is-invalid" id="giveLimit" name="limit"', $html);
        $this->assertStringContainsString('id="giveLimit-error">This role gives nothing that may be limited to a program.</div>', $html);
        $this->assertStringContainsString('<option value="program:'.A::id('binding').'" selected>Bookbinding basics</option>', $html);
    }

    public function test_change_opens_in_a_modal_with_the_holdings_limit_and_end_and_carries_its_tag(): void
    {
        $this->signInHolding(self::MAY_CHANGE, 'America/New_York');
        $personId = A::id('sam');
        $holdingId = A::id('holding');
        $this->personHolds($personId, [self::holding('holding', ['type' => 'program', 'recordId' => A::id('binding')], '2030-03-01T18:30:00Z')]);
        $this->limitReads();

        $html = (string) $this->get('/admin/roles/people/'.$personId.'/'.$holdingId.'/change', self::FROM_MODAL)->assertOk()->assertHeader('Cache-Control', 'no-store, private')->getContent();

        $this->assertStringContainsString('data-mh-modal-title="Change Employee"', $html);
        $this->assertStringContainsString('<p class="mh-modal__line">For Sample Holder</p>', $html);
        $this->assertMatchesRegularExpression('#action="http://localhost/admin/roles/people/'.$personId.'/'.$holdingId.'" data-testid="changeGivenRoleForm">\s*<input type="hidden" name="_token"[^>]*>\s*<input type="hidden" name="etag" value="'.preg_quote(e(self::TAG), '#').'">\s*<input type="hidden" name="_method" value="PATCH">#', $html);
        $this->assertStringContainsString('<input type="hidden" name="limitShown" value="program:'.A::id('binding').'">', $html);
        $this->assertStringContainsString('<option value="program:'.A::id('binding').'" selected>Bookbinding basics</option>', $html);
        $this->assertStringContainsString('<option value="" >Everything</option>', $html);
        $this->assertMatchesRegularExpression('/id="changeEndsAt" name="endsAt" value="2030-03-01T13:30"/', $html);
        $this->assertStringContainsString('<input type="hidden" name="endsAtShown" value="2030-03-01T18:30:00+00:00">', $html);
        $this->assertStringContainsString('>Save</button>', $html);
    }

    public function test_change_keeps_a_limit_whose_record_is_not_among_those_read_chosen(): void
    {
        $this->signInHolding(self::MAY_CHANGE);
        $personId = A::id('sam');
        $this->personHolds($personId, [self::holding('holding', ['type' => 'program', 'recordId' => A::id('retired')])]);
        $this->limitReads();

        $select = self::limitSelect((string) $this->get('/admin/roles/people/'.$personId.'/'.A::id('holding').'/change')->assertOk()->getContent());

        $this->assertMatchesRegularExpression('#<optgroup label="Programs">\s*<option value="program:'.A::id('retired').'" selected>One program</option>\s*<option value="program:'.A::id('binding').'" >Bookbinding basics</option>#', $select);
    }

    public function test_change_sends_no_limit_when_it_was_not_changed_none_for_everything_a_new_one_when_changed_and_the_tag(): void
    {
        $this->signInHolding(self::MAY_CHANGE);
        $personId = A::id('sam');
        $holdingId = A::id('holding');
        $path = '/api/v1/people/'.$personId.'/roleGrants/'.$holdingId;
        $shown = 'program:'.A::id('binding');
        foreach ([1, 2, 3] as $_) {
            $this->api->respond('PATCH', $path, 200, self::holding('holding', null));
        }

        foreach ([$shown, '', 'area:'.A::id('loft')] as $chosen) {
            $this->from('/admin/roles/people/'.$personId.'/'.$holdingId.'/change')->patch('/admin/roles/people/'.$personId.'/'.$holdingId, ['limit' => $chosen, 'limitShown' => $shown, 'endsAt' => '', 'endsAtShown' => '', 'etag' => self::TAG])
                ->assertRedirect('/admin/roles/people/'.$personId)->assertSessionHas(AdminFeedback::DONE, 'Role saved');
        }

        $calls = $this->api->callsTo('PATCH', $path);
        $this->assertSame(['endsAt' => null], $calls[0]['body'], 'A limit left as it was is not sent.');
        $this->assertSame(['endsAt' => null, 'limit' => null], $calls[1]['body'], 'Everything takes the limit away.');
        $this->assertSame(['endsAt' => null, 'limit' => ['type' => 'area', 'recordId' => A::id('loft')]], $calls[2]['body']);
        foreach ($calls as $call) {
            $this->assertSame(self::TAG, $call['headers']['If-Match'] ?? null, 'Each goes with the tag the form was drawn with.');
        }
    }

    public function test_change_saved_from_the_modal_redraws_the_roles_held_and_the_permissions_in_place(): void
    {
        $this->signInHolding(self::MAY_CHANGE);
        $personId = A::id('sam');
        $holdingId = A::id('holding');
        $page = 'http://localhost/admin/roles/people/'.$personId;
        $limited = self::holding('holding', ['type' => 'area', 'recordId' => A::id('loft')]);
        $this->api->respond('PATCH', '/api/v1/people/'.$personId.'/roleGrants/'.$holdingId, 200, $limited);
        $this->personHolds($personId, [$limited]);
        $this->api->respond('GET', '/api/v1/people/'.$personId.'/permissions', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));
        $this->api->fallback('GET', '/api/v1/roles', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/areas', 200, A::list([PlaceScreensTest::area('loft', 'Quarry loft')]));

        $this->call('PATCH', '/admin/roles/people/'.$personId.'/'.$holdingId, ['limit' => 'area:'.A::id('loft'), 'limitShown' => '', 'endsAt' => '', 'endsAtShown' => '', 'etag' => self::TAG], [], [], InPlace::fromModal($page))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $page);
        $html = (string) $this->get($page, InPlace::read(ShowPersonRoles::HELD))->assertOk()->getContent();

        $this->assertStringContainsString('Limited to the area Quarry loft', InPlace::part($html, 'rolesHeld'));
        $this->assertStringContainsString('data-mh-notice data-testid="done">Role saved</div>', $html);
        $this->assertCount(1, $this->api->callsTo('PATCH', '/api/v1/people/'.$personId.'/roleGrants/'.$holdingId));
    }

    public function test_a_change_made_since_and_a_refused_end_are_drawn_in_the_modal_with_what_was_typed_and_the_tag_sent(): void
    {
        $this->signInHolding(self::MAY_CHANGE);
        $personId = A::id('sam');
        $holdingId = A::id('holding');
        $form = '/admin/roles/people/'.$personId.'/'.$holdingId.'/change';
        $path = '/api/v1/people/'.$personId.'/roleGrants/'.$holdingId;
        $sent = '"r1f1f1f1f1f1f1f1f1f1f1f1f1f1f1f1f"';
        $newer = '"r2e2e2e2e2e2e2e2e2e2e2e2e2e2e2e2e"';
        $this->api->respond('PATCH', $path, 412, A::refusal('changedSinceRead', 'Someone changed this since you opened it. Open it again and make your change there.'));
        $this->api->respond('PATCH', $path, 400, A::refusal('invalidArgument', 'The role could not be changed.', ['endsAt' => 'The end must be in the future.']));

        $this->from($form)->patch('/admin/roles/people/'.$personId.'/'.$holdingId, ['limit' => 'program:'.A::id('binding'), 'limitShown' => '', 'endsAt' => '', 'endsAtShown' => '', 'etag' => $sent], self::FROM_MODAL)
            ->assertStatus(303)->assertRedirect('http://localhost'.$form);
        $this->personHolds($personId, [[...self::holding('holding', null), 'etag' => $newer]]);
        $this->limitReads();
        $stale = (string) $this->get($form, self::FROM_MODAL)->assertOk()->getContent();

        $this->assertSame($sent, $this->api->callsTo('PATCH', $path)[0]['headers']['If-Match'] ?? null);
        $this->assertStringContainsString('data-mh-modal-refusal', $stale);
        $this->assertStringContainsString('Someone changed this since you opened it. Open it again and make your change there.', $stale);
        $this->assertStringContainsString('<input type="hidden" name="etag" value="'.e($sent).'">', $stale, 'The form keeps the tag it was sent with.');
        $this->assertStringContainsString('<option value="program:'.A::id('binding').'" selected>Bookbinding basics</option>', $stale, 'What was chosen is kept.');

        $this->from($form)->patch('/admin/roles/people/'.$personId.'/'.$holdingId, ['limit' => '', 'limitShown' => '', 'endsAt' => '2020-01-01T10:00', 'endsAtShown' => '', 'etag' => self::TAG], self::FROM_MODAL)
            ->assertStatus(303)->assertRedirect('http://localhost'.$form);
        $this->personHolds($personId, [self::holding('holding', null)]);
        $this->limitReads();
        $refused = (string) $this->get($form, self::FROM_MODAL)->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/class="form-control is-invalid" id="changeEndsAt" name="endsAt" value="2020-01-01T10:00"/', $refused);
        $this->assertStringContainsString('id="changeEndsAt-error">The end must be in the future.</div>', $refused);
    }

    public function test_a_change_whose_end_is_not_a_moment_or_whose_limit_is_no_choice_is_refused_before_the_api_is_asked(): void
    {
        $this->signInHolding(self::MAY_CHANGE);
        $personId = A::id('sam');
        $holdingId = A::id('holding');

        foreach ([['endsAt' => 'next week', 'limit' => ''], ['endsAt' => '', 'limit' => 'program:']] as $input) {
            $this->from('/admin/roles/people/'.$personId)->patch('/admin/roles/people/'.$personId.'/'.$holdingId, [...$input, 'limitShown' => '', 'endsAtShown' => '', 'etag' => self::TAG])
                ->assertStatus(303)->assertRedirect('/admin/roles/people/'.$personId.'/'.$holdingId.'/change')->assertSessionHas(AdminFeedback::REFUSAL);
        }

        $this->assertSame([], $this->api->callsTo('PATCH', '/api/v1/people/'.$personId.'/roleGrants/'.$holdingId));
    }

    public function test_a_give_form_drawn_again_keeps_the_program_chosen_where_the_programs_cannot_be_read(): void
    {
        $this->signInHolding(self::MAY_CHANGE);
        $personId = A::id('sam');
        $chosen = 'program:'.A::id('binding');
        $this->api->respond('POST', '/api/v1/people/'.$personId.'/roleGrants', 400, A::refusal('invalidArgument', 'The role could not be given.', ['endsAt' => 'The end must be in the future.']));

        $this->from('/admin/roles/people/'.$personId)->post('/admin/roles/people/'.$personId, ['roleId' => A::id('front'), 'endsAt' => '2020-01-01T10:00', 'limit' => $chosen])
            ->assertRedirect('/admin/roles/people/'.$personId.'/give');
        $this->api->respond('GET', '/api/v1/roles', 200, A::list([A::role('front', 'Employee')]));
        $this->api->respond('GET', '/api/v1/people/'.$personId, 200, A::person('sam', 'Sample Holder'));
        $this->api->respond('GET', '/api/v1/areas', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/programs', 403, A::refusal('permissionMissing', 'You may not see the programs.'));
        $select = self::limitSelect((string) $this->get('/admin/roles/people/'.$personId.'/give')->assertOk()->getContent());

        $this->assertMatchesRegularExpression('#<optgroup label="Programs">\s*<option value="'.preg_quote($chosen, '#').'" selected>One program</option>\s*<option value="" disabled>Could not be read.</option>#', $select);
        $this->assertStringNotContainsString('<option value="" selected>Everything</option>', $select, 'Everything is never shown in place of what was chosen.');
    }

    public function test_a_change_drawn_again_keeps_the_program_chosen_where_the_programs_cannot_be_read_and_saves_it(): void
    {
        $this->signInHolding(self::MAY_CHANGE);
        $personId = A::id('sam');
        $holdingId = A::id('holding');
        $form = '/admin/roles/people/'.$personId.'/'.$holdingId.'/change';
        $path = '/api/v1/people/'.$personId.'/roleGrants/'.$holdingId;
        $shown = 'area:'.A::id('loft');
        $chosen = 'program:'.A::id('binding');
        $this->api->respond('PATCH', $path, 400, A::refusal('invalidArgument', 'The role could not be changed.', ['endsAt' => 'The end must be in the future.']));
        $this->api->respond('PATCH', $path, 200, self::holding('holding', ['type' => 'program', 'recordId' => A::id('binding')]));

        $this->from($form)->patch('/admin/roles/people/'.$personId.'/'.$holdingId, ['limit' => $chosen, 'limitShown' => $shown, 'endsAt' => '2020-01-01T10:00', 'endsAtShown' => '', 'etag' => self::TAG])
            ->assertRedirect($form);
        $this->personHolds($personId, [self::holding('holding', ['type' => 'area', 'recordId' => A::id('loft')])]);
        $this->api->respond('GET', '/api/v1/areas', 200, A::list([PlaceScreensTest::area('loft', 'Quarry loft')]));
        $this->api->respond('GET', '/api/v1/programs', 403, A::refusal('permissionMissing', 'You may not see the programs.'));
        $html = (string) $this->get($form)->assertOk()->getContent();

        $select = self::limitSelect($html);
        $this->assertMatchesRegularExpression('#<optgroup label="Programs">\s*<option value="'.preg_quote($chosen, '#').'" selected>One program</option>#', $select);
        $this->assertSame(1, substr_count($select, ' selected>'), 'Only what was chosen is chosen.');
        $this->assertSame([$chosen], self::selectedValues($select));
        $this->from($form)->patch('/admin/roles/people/'.$personId.'/'.$holdingId, ['limit' => self::selectedValues($select)[0], 'limitShown' => self::hiddenValue($html, 'limitShown'), 'endsAt' => '', 'endsAtShown' => '', 'etag' => self::TAG])
            ->assertRedirect('/admin/roles/people/'.$personId);

        $this->assertSame(['endsAt' => null, 'limit' => ['type' => 'program', 'recordId' => A::id('binding')]], $this->api->callsTo('PATCH', $path)[1]['body'], 'The second Save sends the program chosen.');
    }

    public function test_a_limit_not_among_those_read_goes_back_through_save_unchanged(): void
    {
        $this->signInHolding(self::MAY_CHANGE);
        $personId = A::id('sam');
        $holdingId = A::id('holding');
        $form = '/admin/roles/people/'.$personId.'/'.$holdingId.'/change';
        $path = '/api/v1/people/'.$personId.'/roleGrants/'.$holdingId;
        $this->personHolds($personId, [self::holding('holding', ['type' => 'program', 'recordId' => A::id('retired')])]);
        $this->limitReads();
        $this->api->respond('PATCH', $path, 200, self::holding('holding', ['type' => 'program', 'recordId' => A::id('retired')]));

        $html = (string) $this->get($form)->assertOk()->getContent();
        $this->from($form)->patch('/admin/roles/people/'.$personId.'/'.$holdingId, ['limit' => self::selectedValues(self::limitSelect($html))[0], 'limitShown' => self::hiddenValue($html, 'limitShown'), 'endsAt' => '', 'endsAtShown' => '', 'etag' => self::TAG])
            ->assertRedirect('/admin/roles/people/'.$personId);

        $this->assertSame(['endsAt' => null], $this->api->callsTo('PATCH', $path)[0]['body'], 'The limit is left as it is.');
    }

    public function test_a_give_whose_limit_is_not_sent_as_text_is_refused_and_never_read_as_everything(): void
    {
        $this->signInHolding(self::MAY_CHANGE);
        $personId = A::id('sam');

        foreach ([['roleId' => A::id('front'), 'endsAt' => ''], ['roleId' => A::id('front'), 'endsAt' => '', 'limit' => ['type' => 'program']]] as $input) {
            $this->from('/admin/roles/people/'.$personId)->post('/admin/roles/people/'.$personId, $input)
                ->assertStatus(303)->assertRedirect('/admin/roles/people/'.$personId.'/give');
            $this->assertSame('Choose one of the choices.', session(AdminFeedback::REFUSAL.'.fields')['limit'] ?? null);
        }

        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/people/'.$personId.'/roleGrants'));
    }

    public function test_a_change_whose_limit_is_not_sent_as_text_leaves_the_limit_as_it_is(): void
    {
        $this->signInHolding(self::MAY_CHANGE);
        $personId = A::id('sam');
        $holdingId = A::id('holding');
        $path = '/api/v1/people/'.$personId.'/roleGrants/'.$holdingId;
        $this->api->respond('PATCH', $path, 200, self::holding('holding', null));
        $this->api->respond('PATCH', $path, 200, self::holding('holding', null));

        foreach ([[], ['limit' => ['type' => 'program']]] as $limit) {
            $this->patch('/admin/roles/people/'.$personId.'/'.$holdingId, [...$limit, 'limitShown' => 'area:'.A::id('loft'), 'endsAt' => '', 'endsAtShown' => '', 'etag' => self::TAG])
                ->assertRedirect('/admin/roles/people/'.$personId);
        }

        $this->assertSame([['endsAt' => null], ['endsAt' => null]], array_column($this->api->callsTo('PATCH', $path), 'body'));
    }

    /**
     * The values of the options a select draws chosen.
     *
     * @param  string  $select  The select.
     * @return list<string>
     */
    private static function selectedValues(string $select): array
    {
        preg_match_all('#<option value="([^"]*)" selected>#', $select, $found);

        return array_map(static fn (string $value): string => html_entity_decode($value), $found[1]);
    }

    /**
     * The value of a hidden field a page draws.
     *
     * @param  string  $html  The page.
     * @param  string  $name  The field's name.
     */
    private static function hiddenValue(string $html, string $name): string
    {
        self::assertSame(1, preg_match('#<input type="hidden" name="'.$name.'" value="([^"]*)">#', $html, $found), 'The page draws '.$name.'.');

        return html_entity_decode($found[1] ?? '');
    }

    public function test_the_change_form_of_a_holding_the_person_does_not_hold_is_not_found(): void
    {
        $this->signInHolding(self::MAY_CHANGE);
        $personId = A::id('sam');
        $this->personHolds($personId, [self::holding('holding', null)]);
        $this->limitReads();

        $page = $this->get('/admin/roles/people/'.$personId.'/'.A::id('other').'/change');

        self::assertAdminPage($page, 404);
        $page->assertSee('There is no such role among their roles.')->assertDontSee('data-mh-modal-body', false)->assertDontSee('Bookbinding basics');
    }

    public function test_a_change_the_server_refuses_for_want_of_the_permission_is_drawn_in_its_words(): void
    {
        $this->signInHolding(['system.role.view']);
        $personId = A::id('sam');
        $holdingId = A::id('holding');
        $form = '/admin/roles/people/'.$personId.'/'.$holdingId.'/change';
        $this->api->respond('PATCH', '/api/v1/people/'.$personId.'/roleGrants/'.$holdingId, 403, A::refusal('permissionMissing', 'You may not change roles.', permission: 'system.globalAdmin'));

        $answer = $this->from($form)->patch('/admin/roles/people/'.$personId.'/'.$holdingId, ['limit' => '', 'limitShown' => '', 'endsAt' => '', 'endsAtShown' => '', 'etag' => self::TAG]);

        $this->personHolds($personId, [self::holding('holding', null)]);
        $this->limitReads();
        $this->assertBackWithRefusal($answer, $form, 'You may not change roles.');
    }

    public function test_change_is_drawn_disabled_for_a_person_who_may_not_change_roles(): void
    {
        $this->signInHolding(['system.role.view']);
        $personId = A::id('sam');
        $this->personHolds($personId, [self::holding('holding', ['type' => 'area', 'recordId' => A::id('loft')])]);
        $this->api->respond('GET', '/api/v1/people/'.$personId.'/permissions', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));
        $this->api->fallback('GET', '/api/v1/roles', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/areas', 200, A::list([PlaceScreensTest::area('loft', 'Quarry loft')]));

        $page = $this->get('/admin/roles/people/'.$personId)->assertOk();

        foreach (['grantRole', 'changeRoleGrant', 'endRole'] as $testid) {
            self::assertControlDisabled($page, $testid);
        }
        $page->assertSee('title="'.NoPermission::WORDS.'"', false)->assertDontSee('/change"', false);
    }

    public function test_the_persons_roles_say_what_each_holding_is_limited_to_and_read_only_the_types_named(): void
    {
        $this->signInHolding(self::MAY_CHANGE);
        $personId = A::id('sam');
        $this->personHolds($personId, [
            self::holding('first', ['type' => 'area', 'recordId' => A::id('loft')]),
            self::holding('second', ['type' => 'program', 'recordId' => A::id('binding')]),
            self::holding('third', ['type' => 'program', 'recordId' => A::id('retired')]),
            self::holding('fourth', null),
        ]);
        $this->api->respond('GET', '/api/v1/people/'.$personId.'/permissions', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));
        $this->api->fallback('GET', '/api/v1/roles', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/areas', 200, A::list([PlaceScreensTest::area('loft', 'Quarry loft')]));
        $this->api->respond('GET', '/api/v1/programs', 200, A::list([ProgramAnswers::program('binding', ['name' => 'Bookbinding basics'])]));

        $html = (string) $this->get('/admin/roles/people/'.$personId)->assertOk()->getContent();

        $lines = InPlace::part($html, 'rolesHeld');
        $this->assertSame(3, substr_count($lines, 'data-testid="holdingLimit"'), 'A holding with no limit has no line.');
        $this->assertStringContainsString('data-testid="holdingLimit">Limited to the area Quarry loft</div>', $lines);
        $this->assertStringContainsString('data-testid="holdingLimit">Limited to the program Bookbinding basics</div>', $lines);
        $this->assertStringContainsString('data-testid="holdingLimit">Limited to one program</div>', $lines);
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/programs'), 'The programs are read once for the page.');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/mailingLists'), 'No holding is limited to a list, so none is read.');
    }

    public function test_a_page_whose_holdings_have_no_limit_reads_no_area_program_or_list(): void
    {
        $this->signInHolding(self::MAY_CHANGE);
        $personId = A::id('sam');
        $this->personHolds($personId, [self::holding('holding', null)]);
        $this->api->respond('GET', '/api/v1/people/'.$personId.'/permissions', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));
        $this->api->fallback('GET', '/api/v1/roles', 200, A::list([]));

        $html = (string) $this->get('/admin/roles/people/'.$personId)->assertOk()->getContent();

        $this->assertStringNotContainsString('data-testid="holdingLimit"', $html);
        $this->assertSame([], [...$this->api->callsTo('GET', '/api/v1/areas'), ...$this->api->callsTo('GET', '/api/v1/programs'), ...$this->api->callsTo('GET', '/api/v1/mailingLists')]);
    }

    public function test_the_report_says_what_each_holding_is_limited_to_in_both_lists(): void
    {
        $this->signInHolding(['system.role.view']);
        $this->api->respond('GET', '/api/v1/roleGrants', 200, A::list([
            self::holding('first', ['type' => 'mailingList', 'recordId' => A::id('stitchers')]),
            self::holding('second', ['type' => 'mailingList', 'recordId' => A::id('gone')]),
            self::holding('third', ['type' => 'area', 'recordId' => A::id('gone')]),
            self::holding('fourth', null),
            self::holding('sixth', ['type' => 'area', 'recordId' => A::id('loft')]),
        ]));
        $this->api->respond('GET', '/api/v1/roleGrants', 200, A::list([['etag' => '"r780dfae6d9f70e90a2494ad90620eab3"', ...self::holding('fifth', ['type' => 'program', 'recordId' => A::id('binding')]), 'status' => 'stopped']]));
        $this->api->respond('GET', '/api/v1/mailingLists', 200, A::list([self::mailingList('stitchers', 'Stitchers news')]));
        $this->api->respond('GET', '/api/v1/areas', 200, A::list([PlaceScreensTest::area('loft', 'Quarry loft')]));
        $this->api->respond('GET', '/api/v1/programs', 403, A::refusal('permissionMissing', 'You may not see the programs.'));

        $html = (string) $this->get('/admin/roles/holdings')->assertOk()->getContent();

        $everyone = InPlace::part($html, 'holdingsList');
        $this->assertSame(4, substr_count($everyone, 'data-testid="holdingLimit"'), 'A holding with no limit has no line.');
        $this->assertStringContainsString('data-testid="holdingLimit">Limited to the area Quarry loft</div>', $everyone);
        $this->assertStringContainsString('data-testid="holdingLimit">Limited to the mailing list Stitchers news</div>', $everyone);
        $this->assertStringContainsString('data-testid="holdingLimit">Limited to one mailing list</div>', $everyone);
        $this->assertStringContainsString('data-testid="holdingLimit">Limited to one area</div>', $everyone);
        $this->assertStringContainsString('data-testid="holdingLimit">Limited to one program</div>', InPlace::part($html, 'stoppedList'), 'A read refused names no record.');
        foreach (['/api/v1/mailingLists', '/api/v1/areas', '/api/v1/programs'] as $read) {
            $this->assertCount(1, $this->api->callsTo('GET', $read), $read.' is read once for the page.');
        }
    }
}

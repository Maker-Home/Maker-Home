<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Http\Controllers\Admin\Roles\ListGivenRoles;
use App\Services\Admin\AdminFeedback;
use App\Support\Admin\MembershipWords;
use Carbon\CarbonImmutable;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * The screens of a role that needs certifications (docs/design.md PRM-7, PRM-8, CERT-8), with the client
 * faked: the role's line of what it needs; the form's ticks of the certifications in use, drawn disabled
 * for anyone but a system admin; the step before saving with the server's preview of who would stop; the
 * save that sends what the role needs; the report's card of the roles stopped by training, ten at a time,
 * and the lines of what a holding lacks and when one due stops; and a certification's Delete refused
 * because a role needs it, in the server's words.
 */
final class RoleNeedsScreensTest extends AdminScreenTestCase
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

    private const string ADMIN = 'system.globalAdmin';

    /** The version tag of a role as the contract's samples give it. */
    private const string TAG = '"rbe701ba0d5e06b83a2dac5f435fad6dd"';

    public function test_a_roles_page_says_what_it_needs_and_nothing_where_it_needs_none(): void
    {
        $this->signInHolding(['system.role.view']);
        $roleId = A::id('steward');
        $this->api->fallback('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));
        $this->api->fallback('GET', '/api/v1/roles', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/givenRoles', 200, A::list([]));
        $this->api->answer('GET', '/api/v1/roles/'.$roleId, 200, self::role('steward', 'Shop steward', ['laser' => 'Laser cutter', 'wood' => 'Wood shop']));
        $this->api->answer('GET', '/api/v1/roles/'.$roleId, 200, self::role('steward', 'Shop steward', ['laser' => 'Laser cutter', 'wood' => 'Wood shop']));
        $this->api->answer('GET', '/api/v1/roles/'.$roleId, 200, self::role('steward', 'Shop steward'));

        $this->get('/admin/roles/'.$roleId)->assertSee('data-testid="roleNeedsLine">Needs: Laser cutter, Wood shop.</p>', false);
        $needs = $this->get('/admin/roles/'.$roleId.'/edit');

        self::assertAdminPage($needs);
        $needs->assertSee('value="'.A::id('laser').'" checked', false);
        $this->assertMatchesRegularExpression('#<fieldset disabled>.*data-testid="roleNeeds"#s', (string) $needs->getContent(), 'The ticks stand in the form drawn disabled.');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/certifications'), 'A person who may not change the role is offered no certification.');

        $this->get('/admin/roles/'.$roleId)->assertSee('data-testid="roleNeedsLine">Needs: nothing.</p>', false);
    }

    public function test_the_form_offers_the_certifications_in_use_and_making_a_role_sends_what_it_needs(): void
    {
        $this->signInHolding(['system.role.view', self::ADMIN]);
        $this->api->fallback('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));
        $this->api->fallback('GET', '/api/v1/roles', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/certifications', 200, A::list([
            self::certification('laser', 'Laser cutter'),
            self::certification('old', 'Old saw', A::MOMENT),
            self::certification('wood', 'Wood shop'),
        ]));

        $form = $this->get('/admin/roles/new')->assertOk();

        $form->assertSeeInOrder(['data-testid="rolePermissions"', 'Needs', 'Laser cutter', 'Wood shop', 'Create the role'], false);
        $form->assertSee('name="needsDrawn" value="1"', false)->assertSee('name="needsCertifications[]" value="'.A::id('wood').'"', false)->assertDontSee('Old saw');
        $this->assertSame('200', $this->api->callsTo('GET', '/api/v1/certifications')[0]['query']['limit']);

        $input = ['name' => 'Shop steward', 'permissions' => [], 'needsDrawn' => '1', 'needsCertifications' => [A::id('wood')]];
        $this->sendThroughReauthentication('POST', '/api/v1/roles', 201, self::role('steward', 'Shop steward', ['wood' => 'Wood shop']), '/admin/roles/new', 'POST', '/admin/roles', $input, 'createRole', [])
            ->assertRedirect('/admin/roles/'.A::id('steward'));

        $body = $this->api->callsTo('POST', '/api/v1/roles')[1]['body'];
        $this->assertIsArray($body);
        $this->assertSame([A::id('wood')], $body['needsCertifications'] ?? null);
    }

    public function test_a_refusal_of_what_the_role_needs_is_drawn_beside_the_ticks_in_the_servers_words(): void
    {
        $this->signInHolding(['system.role.view', self::ADMIN]);
        $this->api->fallback('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));
        $this->api->fallback('GET', '/api/v1/roles', 200, A::list([]));
        $this->api->answer('POST', '/api/v1/roles', 422, A::refusal('unknownReference', 'The role could not be created.', ['needsCertifications.0' => 'There is no such certification.']));

        $answer = $this->from('/admin/roles/new')->post('/admin/roles', ['name' => 'Shop steward', 'permissions' => [], 'needsDrawn' => '1', 'needsCertifications' => [A::id('gone')]]);

        $answer->assertRedirect('/admin/roles/new');
        $this->get('/admin/roles/new')->assertSee('id="needsCertificationsError">There is no such certification.</div>', false);
    }

    public function test_the_step_before_saving_says_who_would_stop_and_nothing_where_none_would_and_saving_sends_what_it_needs(): void
    {
        $this->signInHolding(['system.role.view', self::ADMIN]);
        $roleId = A::id('steward');
        $this->api->fallback('GET', '/api/v1/roles/'.$roleId, 200, self::role('steward', 'Shop steward', ['laser' => 'Laser cutter']));
        $this->api->fallback('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));
        $this->api->fallback('GET', '/api/v1/roles', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/givenRoles', 200, A::list([A::givenRole('first', 'sam', 'Sample Holder', 'steward', 'Shop steward')]));
        $this->api->fallback('GET', '/api/v1/certifications', 200, A::list([self::certification('laser', 'Laser cutter'), self::certification('wood', 'Wood shop')]));
        $sent = ['name' => 'Shop steward', 'permissions' => [], 'needsDrawn' => '1', 'needsCertifications' => [A::id('laser'), A::id('wood')]];
        $this->api->answer('POST', '/api/v1/roles/'.$roleId.'/previewNeeds', 200, ['stopping' => [A::personSummary('sam', 'Sample Holder'), A::personSummary('alex', 'Another Holder')]]);
        $this->api->answer('POST', '/api/v1/roles/'.$roleId.'/previewNeeds', 200, ['stopping' => []]);

        $review = $this->post('/admin/roles/'.$roleId.'/review', $sent);

        self::assertAdminPage($review);
        $review->assertSee('data-testid="roleNeedsStopping">2 holders would stop now: Sample Holder, Another Holder.</p>', false);
        $html = (string) preg_replace('/\s+/', ' ', (string) $review->getContent());
        $this->assertStringContainsString('<th scope="row">Needs</th> <td>Laser cutter</td> <td>Laser cutter, Wood shop <span class="badge bg-warning-lt">Changed</span></td>', $html);
        $this->assertStringContainsString('<input type="hidden" name="needsCertifications[]" value="'.A::id('wood').'">', $html);
        $this->assertSame(['needsCertifications' => [A::id('laser'), A::id('wood')]], $this->api->callsTo('POST', '/api/v1/roles/'.$roleId.'/previewNeeds')[0]['body']);

        $this->post('/admin/roles/'.$roleId.'/review', $sent)->assertOk()->assertDontSee('would stop now');

        // Any value marks the ticks drawn; one the dialog's own words cannot hold by chance.
        $input = ['needsDrawn' => 'drawn'] + $sent + ['etag' => self::TAG];
        $this->sendThroughReauthentication('PATCH', '/api/v1/roles/'.$roleId, 200, self::role('steward', 'Shop steward'), '/admin/roles/'.$roleId, 'PATCH', '/admin/roles/'.$roleId, $input, 'changeRole', ['roleId' => $roleId])
            ->assertRedirect('/admin/roles/'.$roleId)->assertSessionHas(AdminFeedback::DONE, 'The role was changed.');
        $body = $this->api->callsTo('PATCH', '/api/v1/roles/'.$roleId)[1]['body'];
        $this->assertIsArray($body);
        $this->assertSame([A::id('laser'), A::id('wood')], $body['needsCertifications'] ?? null);
    }

    public function test_a_refused_preview_goes_back_to_the_roles_form_with_the_refusal_drawn(): void
    {
        $this->signInHolding(['system.role.view', self::ADMIN]);
        $roleId = A::id('steward');
        $this->api->fallback('GET', '/api/v1/roles/'.$roleId, 200, self::role('steward', 'Shop steward'));
        $this->api->fallback('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));
        $this->api->fallback('GET', '/api/v1/roles', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/givenRoles', 200, A::list([]));
        $this->api->answer('POST', '/api/v1/roles/'.$roleId.'/previewNeeds', 422, A::refusal('unknownReference', 'There is no such certification.'));

        $answer = $this->from('/admin/roles/'.$roleId.'/edit')->post('/admin/roles/'.$roleId.'/review', ['name' => 'Shop steward', 'permissions' => [], 'needsDrawn' => '1', 'needsCertifications' => [A::id('gone')]]);

        $this->assertBackWithRefusal($answer, '/admin/roles/'.$roleId.'/edit', 'There is no such certification.');
    }

    public function test_the_report_lists_the_roles_stopped_by_training_ten_at_a_time_and_says_when_one_due_stops(): void
    {
        $this->signInHolding(['system.role.view']);
        $ran = CarbonImmutable::now('UTC')->modify('-3 days')->format('Y-m-d');
        $stops = CarbonImmutable::now('UTC')->modify('+20 days')->format('Y-m-d');
        $stopped = ['status' => 'stopped', 'unmetNeeds' => [['certificationId' => A::id('laser'), 'name' => 'Laser cutter', 'since' => $ran, 'reason' => 'expired'], ['certificationId' => A::id('wood'), 'name' => 'Wood shop', 'since' => null, 'reason' => 'neverHeld']]] + A::givenRole('kim', 'kim', 'Kim Sample', 'steward', 'Shop steward');
        $keeps = ['unmetNeeds' => [['certificationId' => A::id('first'), 'name' => 'First aid', 'since' => $ran, 'reason' => 'expired']]] + A::givenRole('lee', 'lee', 'Lee Sample', 'admins', 'System admin');
        $due = ['stopsOn' => $stops] + A::givenRole('max', 'max', 'Max Sample', 'steward', 'Shop steward');
        $this->api->answer('GET', '/api/v1/givenRoles', 200, A::list([$keeps, $due, $stopped]));
        $this->api->answer('GET', '/api/v1/givenRoles', 200, A::list([$stopped], 'nextStopped'));

        $page = $this->get('/admin/roles/holdings')->assertOk();

        $card = InPlace::part((string) $page->getContent(), 'stoppedList');
        $this->assertStringContainsString('Roles stopped by training', $card);
        $this->assertMatchesRegularExpression('#Kim Sample.*Shop steward.*Training out of date: Laser cutter ran out on '.preg_quote(MembershipWords::day($ran), '#').'\.#s', $card);
        $this->assertStringContainsString('Training out of date: they do not hold Wood shop.', $card, 'A need never held has no day.');
        $this->assertSame(['status' => 'stopped', 'limit' => '10', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', '/api/v1/givenRoles')[1]['query']);
        $this->assertStringContainsString(ListGivenRoles::STOPPED_CURSOR.'=nextStopped', $card, 'Its pager reads the next ten.');

        $main = InPlace::part((string) $page->getContent(), 'holdingsList');
        $this->assertMatchesRegularExpression('#Lee Sample.*System admin.*Training out of date: First aid ran out on '.preg_quote(MembershipWords::day($ran), '#').'\.#s', $main, 'A system admin\'s role that keeps working says it.');
        $this->assertStringContainsString('Stops on '.MembershipWords::day($stops).' unless its training is renewed.', $main);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/roles/'.A::id('steward')), 'No role is read for the report.');

        $this->api->answer('GET', '/api/v1/givenRoles', 200, A::list([]));
        $this->api->answer('GET', '/api/v1/givenRoles', 200, A::list([]));
        $next = $this->get('/admin/roles/holdings?'.ListGivenRoles::STOPPED_CURSOR.'=nextStopped', InPlace::read('stoppedList'))->assertOk();

        $this->assertStringContainsString('No role is stopped by training.', InPlace::part((string) $next->getContent(), 'stoppedList'));
        $this->assertSame('nextStopped', $this->api->callsTo('GET', '/api/v1/givenRoles')[3]['query']['cursor']);
    }

    public function test_the_report_words_each_unmet_need_by_its_reason(): void
    {
        $this->signInHolding(['system.role.view']);
        $since = CarbonImmutable::now('UTC')->modify('-5 days')->format('Y-m-d');
        $day = MembershipWords::day($since);
        $needs = [
            ['certificationId' => A::id('laser'), 'name' => 'Laser cutter', 'since' => $since, 'reason' => 'expired'],
            ['certificationId' => A::id('lathe'), 'name' => 'Metal lathe', 'since' => $since, 'reason' => 'lapsed'],
            ['certificationId' => A::id('weld'), 'name' => 'Welding', 'since' => $since, 'reason' => 'revoked'],
            ['certificationId' => A::id('wood'), 'name' => 'Wood shop', 'since' => null, 'reason' => 'neverHeld'],
            ['certificationId' => A::id('old'), 'name' => 'Old saw', 'since' => $since, 'reason' => 'deleted'],
            ['certificationId' => A::id('cnc'), 'name' => 'CNC router', 'since' => $since, 'reason' => 'replaced'],
            ['certificationId' => A::id('kiln'), 'name' => 'Kiln', 'since' => null, 'reason' => 'replaced'],
        ];
        $holding = ['unmetNeeds' => $needs] + A::givenRole('lee', 'lee', 'Lee Sample', 'steward', 'Shop steward');
        $this->api->answerWithAValueAdded('GET', '/api/v1/givenRoles', 200, A::list([$holding]));
        $this->api->answer('GET', '/api/v1/givenRoles', 200, A::list([]));

        $main = InPlace::part((string) $this->get('/admin/roles/holdings')->assertOk()->getContent(), 'holdingsList');

        $this->assertStringContainsString('Training out of date: Laser cutter ran out on '.$day.'.', $main);
        $this->assertStringContainsString('Training out of date: Metal lathe ran out on '.$day.'.', $main);
        $this->assertStringContainsString('Training out of date: Welding was revoked on '.$day.'.', $main);
        $this->assertStringContainsString('Training out of date: they do not hold Wood shop.', $main);
        $this->assertStringContainsString('Training out of date: Old saw was deleted.', $main);
        $this->assertStringContainsString('Training out of date: CNC router stopped counting on '.$day.'.', $main, 'A reason this frontend does not know is said by its day.');
        $this->assertStringContainsString('Training out of date: they do not hold Kiln.', $main, 'A reason it does not know, with no day.');
    }

    public function test_the_report_names_the_certifications_a_due_role_stops_on(): void
    {
        $this->signInHolding(['system.role.view']);
        $stops = CarbonImmutable::now('UTC')->modify('+20 days')->format('Y-m-d');
        $day = MembershipWords::day($stops);
        $named = static fn (array $names): array => array_map(static fn (string $word, string $name): array => ['certificationId' => A::id($word), 'name' => $name], array_keys($names), array_values($names));
        $one = ['stopsOn' => $stops, 'stopsOnCertifications' => $named(['laser' => 'Laser cutter'])] + A::givenRole('kim', 'kim', 'Kim Sample', 'steward', 'Shop steward');
        $three = ['stopsOn' => $stops, 'stopsOnCertifications' => $named(['first' => 'First aid', 'laser' => 'Laser cutter', 'wood' => 'Wood shop'])] + A::givenRole('lee', 'lee', 'Lee Sample', 'steward', 'Shop steward');
        $none = ['stopsOn' => $stops] + A::givenRole('max', 'max', 'Max Sample', 'steward', 'Shop steward');
        $this->api->answer('GET', '/api/v1/givenRoles', 200, A::list([$one, $three, $none]));
        $this->api->answer('GET', '/api/v1/givenRoles', 200, A::list([]));

        $main = InPlace::part((string) $this->get('/admin/roles/holdings')->assertOk()->getContent(), 'holdingsList');

        $this->assertStringContainsString('Stops on '.$day.' unless Laser cutter is renewed.', $main);
        $this->assertStringContainsString('Stops on '.$day.' unless First aid, Laser cutter and Wood shop are renewed.', $main);
        $this->assertStringContainsString('Stops on '.$day.' unless its training is renewed.', $main, 'A holding that names none keeps the general words.');
    }

    public function test_deleting_a_certification_a_role_needs_is_refused_beside_delete_in_the_servers_words(): void
    {
        $this->signInHolding(['certifications.certification.view', 'certifications.certification.create', 'certifications.certification.delete', 'certifications.certification.edit', 'certifications.certificationDocument.create']);
        $id = A::id('laser');
        $words = 'Laser cutter is needed by the role Shop steward. Remove it there first.';
        $this->api->answer('DELETE', '/api/v1/certifications/'.$id, 422, A::refusal('certificationInUse', $words));
        $this->api->fallback('GET', '/api/v1/certifications/'.$id, 200, self::certification('laser', 'Laser cutter'));

        $this->from('/admin/certifications/'.$id)->delete('/admin/certifications/'.$id, ['etag' => self::certification('laser', 'Laser cutter')['etag']])->assertRedirect('/admin/certifications/'.$id);

        $this->assertMatchesRegularExpression('#id="deleteCertification".*'.preg_quote($words, '#').'#s', (string) $this->get('/admin/certifications/'.$id)->assertOk()->getContent());
    }

    /**
     * A role as the API answers it, with the certifications it needs.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $name  Its name.
     * @param  array<string, string>  $needs  The certifications it needs, each name by the word of its id.
     * @return array<string, mixed>
     */
    private static function role(string $word, string $name, array $needs = []): array
    {
        $needed = [];
        foreach ($needs as $needWord => $needName) {
            $needed[] = ['certificationId' => A::id($needWord), 'name' => $needName];
        }

        return ['needsCertifications' => $needed] + A::role($word, $name);
    }

    /**
     * A certification as the API lists it.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $name  Its name.
     * @param  ?string  $retiredAt  When it was deleted; null while in use.
     * @return array<string, mixed>
     */
    private static function certification(string $word, string $name, ?string $retiredAt = null): array
    {
        return [
            'id' => A::id($word), 'etag' => self::SAMPLE_TAG, 'name' => $name, 'description' => '', 'area' => null, 'validityDays' => null, 'validityAppliesFrom' => null,
            'renewalOpensDays' => 60, 'renewableDaysAfterExpiry' => 90, 'renewalMethods' => [], 'course' => null, 'refresherCourse' => null,
            'grantedByHand' => true, 'removesFromCourseChannel' => false,
            'permissions' => [], 'permissionsWithin' => 'everywhere', 'documents' => [], 'requirements' => [], 'retiredAt' => $retiredAt, 'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT,
        ];
    }
}

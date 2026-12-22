<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\Certification;
use App\Http\Controllers\Admin\Certifications\CertificationInput;
use App\Http\Controllers\Admin\Certifications\ShowCertification;
use App\Services\Admin\Reauthentications;
use App\Support\Kit\NoPermission;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * A certification's page, which is its form, and a new certification's (docs/design.md CERT-1, CERT-2, CERT-6,
 * PRM-3, PRM-7, ADM-1, D317), with the client faked: the page under the record head, its sections, More with
 * Delete and no Edit, stepping through the list it was opened from; the form asking of renewal only while
 * it expires, and of each way of renewal only while it is ticked (formFits.js's marks); who may change which group, a group
 * closed drawn disabled and not read at the save, and a press posted without its permission refused before
 * anything is sent; Save of its own fields in one change with the tag it was drawn with; Save where what it
 * carries changed leading to the review, which carries the whole form and saves nothing, whose Save sends what
 * it carries and then the fields, each with the tag before it, and whose Go back without saving draws the page
 * with what was typed; the dialog that confirms it is you, canceled and answered; a list refused costing its
 * group alone; and a new certification's page with Create.
 */
final class CertificationPageTest extends AdminScreenTestCase
{
    /** What a system admin who keeps certifications holds. */
    private const array KEEPER = ['certifications.certification.view', 'certifications.certification.create', 'certifications.certification.delete', 'certifications.certification.edit', 'certifications.certificationDocument.create', 'system.role.view', 'system.globalAdmin'];

    /** What an area's steward holds: every change but what it carries. */
    private const array STEWARD = ['certifications.certification.view', 'certifications.certification.create', 'certifications.certification.delete', 'certifications.certification.edit', 'certifications.certificationDocument.create', 'system.role.view'];

    /** The version tag the page is drawn with. */
    private const string TAG = '"r5f753309a82514f533539bfaa73dbe5f"';

    /** The tag the save of what it carries answers. */
    private const string SET_TAG = '"r00000000000000000000000000000a11"';

    public function test_the_page_is_its_form_under_the_head_in_sections_and_steps_through_the_list_it_was_opened_from(): void
    {
        $this->signInHolding(self::KEEPER);
        $this->script(self::certification(['permissions' => ['members.person.view']]));
        $this->api->respond('GET', '/api/v1/certifications', 200, A::list([self::certification()]));
        $this->api->respond('GET', '/api/v1/certifications/'.self::id().'/neighbors', 200, [
            'etag' => '"r5e3a163a961535d1bce369dbf44b351d"',
            'previous' => null, 'next' => ['id' => A::id('after'), 'etag' => '"r03f4a0144b079cfb7598764456e29694"', 'name' => 'Lathe'], 'place' => 1, 'totalSize' => 2, 'totalSizeIsMore' => false, 'inList' => true,
        ]);

        $list = $this->get('/admin/certifications')->assertOk();
        $list->assertSee('href="http://localhost/admin/certifications/'.self::id().'?from=%2Fadmin%2Fcertifications" data-testid="certificationName"', false);
        $list->assertSee('href="http://localhost/admin/certifications/new" data-testid="addCertification"', false);
        $page = $this->get('/admin/certifications/'.self::id().'?from=%2Fadmin%2Fcertifications')->assertOk();

        $html = (string) $page->getContent();
        $head = InPlace::part($html, ShowCertification::HEAD);
        $this->assertStringContainsString('href="http://localhost/admin/certifications/'.A::id('after').'?from=%2Fadmin%2Fcertifications" rel="next"', $head);
        $this->assertStringContainsString('data-mh-record-form="'.ShowCertification::FORM_ID.'"', $head);
        $this->assertStringContainsString('data-testid="deleteCertification"', $head);
        $page->assertSeeInOrder(['Details', 'Requirements', 'Documents', 'App permissions granted', 'Holders'])->assertDontSee('data-testid="editCertification"', false)->assertDontSee('editCertificationPermissions', false);
        $form = InPlace::part($html, ShowCertification::FORM_PART);
        $this->assertStringContainsString('action="http://localhost/admin/certifications/'.self::id().'?from=%2Fadmin%2Fcertifications" data-mh-target="'.ShowCertification::DETAILS.'"', $form);
        $this->assertStringContainsString('value="Laser engraver"', $form);
        $this->assertStringContainsString('name="within" value="everywhere" checked', $form);
        $this->assertStringContainsString('data-mh-record-review', $form, 'App permissions granted is saved through the review.');
        $this->assertStringNotContainsString('<fieldset disabled', $form, 'Every group is open to a system admin.');
        $this->assertStringNotContainsString('data-testid="certificationHolders"', $form, 'The holders stand after the form.');
    }

    public function test_the_page_reads_the_certification_with_its_holders_and_no_area_alone(): void
    {
        $this->signInHolding([...self::KEEPER, 'certifications.certificationHolding.view', 'access.area.view']);
        $this->script(self::certification());

        $this->get('/admin/certifications/'.self::id())->assertOk();

        $this->assertSame('holdings', $this->api->callsTo('GET', '/api/v1/certifications/'.self::id())[0]['query']['include'] ?? null, 'The holders\' first page comes with the certification.');
        $this->assertSame(
            ['/api/v1/tokens/current', '/api/v1/certifications/'.self::id(), '/api/v1/savedViews', '/api/v1/areas', '/api/v1/documents', '/api/v1/permissions', '/api/v1/documents'],
            array_column($this->api->callsBesideTheOrganization(), 'path'),
            'No list of holders, no area read alone, and the catalogue in one page: beside the frame, the certification, the holders\' saved views, the areas with what each requires, the agreements and the documents its form offers, and the catalogue.',
        );
    }

    public function test_the_form_asks_of_renewal_only_while_it_expires_and_of_each_way_only_while_it_is_ticked(): void
    {
        $this->signInHolding(self::KEEPER);
        $this->script(self::certification());
        $document = new \DOMDocument;
        @$document->loadHTML((string) $this->get('/admin/certifications/'.self::id())->assertOk()->getContent());
        $path = new \DOMXPath($document);
        $nodes = static fn (string $query, ?\DOMNode $within = null): array => iterator_to_array($path->query($query, $within) ?: [], false);
        $mark = static function (string $query, string $attribute) use ($nodes): ?string {
            $found = $nodes($query)[0] ?? null;

            return $found instanceof \DOMElement && $found->hasAttribute($attribute) ? $found->getAttribute($attribute) : null;
        };

        $filled = '//*[@data-mh-shown-when-filled="validityDays"]';
        $this->assertCount(1, $nodes($filled.'//*[@data-testid="renewalMethodsField"]'), 'The ways of renewal stand only while it expires.');
        $this->assertCount(1, $nodes($filled.'//*[@data-testid="certificationRenewalDays"]'));
        $this->assertCount(1, $nodes($filled.'//*[@data-testid="certificationRefreshedBy"]'));
        $this->assertCount(0, $nodes($filled.'//*[@data-testid="certificationGrantedBy"] | '.$filled.'//*[@name="validityDays"]'), 'Granted by and Valid for stand always.');
        $this->assertSame('renewalMethods[]:refresherProgram program grant', $mark('//*[@data-testid="certificationRenewalDays"]', 'data-mh-shown-when'), 'The days of renewal stand while any way is ticked.');
        $this->assertCount(1, $nodes('//*[@data-testid="certificationRenewalDays"]//*[@name="renewalOpensDays"]'));
        $this->assertCount(1, $nodes('//*[@data-testid="certificationRenewalDays"]//*[@name="renewableDaysAfterExpiry"]'));
        $this->assertSame('renewalMethods[]:refresherProgram', $mark('//*[@data-testid="certificationRefreshedBy"]', 'data-mh-shown-when'));
        $this->assertNull($mark('//*[@data-testid="certificationGrantedBy"]', 'data-mh-shown-when'));
        $hints = [];
        foreach ($nodes('//*[@data-testid="renewalMethodHint"]') as $hint) {
            $this->assertInstanceOf(\DOMElement::class, $hint);
            $box = $nodes('preceding-sibling::input', $hint)[0] ?? null;
            $this->assertInstanceOf(\DOMElement::class, $box);
            $hints[$box->getAttribute('value')] = $hint->getAttribute('data-mh-shown-when');
        }
        $this->assertSame(['refresherProgram' => 'renewalMethods[]:refresherProgram', 'program' => 'renewalMethods[]:program'], $hints, 'Each way\'s hint stands while that way is ticked.');
    }

    public function test_the_server_draws_the_renewal_hidden_for_one_that_never_expires_and_shown_for_one_that_expires_by_a_way_ticked(): void
    {
        $this->signInHolding(self::KEEPER);
        $hidden = static function (string $html): array {
            $document = new \DOMDocument;
            @$document->loadHTML($html);
            $drawn = [];
            foreach ((new \DOMXPath($document))->query('//*[@data-mh-shown-when-filled or @data-mh-shown-when]') ?: [] as $part) {
                if ($part instanceof \DOMElement && $part->getAttribute('data-testid') !== '') {
                    $drawn[$part->getAttribute('data-testid')] = $part->hasAttribute('hidden');
                }
            }

            return $drawn;
        };

        $this->script(self::certification());
        $never = $hidden((string) $this->get('/admin/certifications/'.self::id())->assertOk()->getContent());
        $this->script(self::certification(['validityDays' => 365, 'renewalMethods' => ['refresherProgram']]));
        $expires = $hidden((string) $this->get('/admin/certifications/'.self::id())->assertOk()->getContent());

        $this->assertTrue($never['certificationRenewal'], 'A certification with no validity is drawn without its renewal.');
        $this->assertTrue($never['certificationRenewalDays']);
        $this->assertTrue($never['certificationRefreshedBy']);
        $this->assertFalse($expires['certificationRenewal'], 'One that expires is drawn with its renewal.');
        $this->assertFalse($expires['certificationRenewalDays'], 'A way ticked draws the days of renewal.');
        $this->assertFalse($expires['certificationRefreshedBy'], 'The refresher ticked draws Refreshed by.');
    }

    public function test_a_viewer_has_every_group_disabled_and_a_steward_what_it_carries(): void
    {
        $this->signInHolding(['certifications.certification.view', 'system.role.view']);
        $this->script(self::certification(['permissions' => ['members.person.view']]));

        $viewer = (string) $this->get('/admin/certifications/'.self::id())->getContent();

        $this->assertMatchesRegularExpression('/<fieldset disabled\s+class="mh-record__fields" data-testid="certificationOwnFields">/', $viewer);
        $this->assertMatchesRegularExpression('/<fieldset disabled\s+class="mh-record__fields" data-testid="certificationGivesFields">/', $viewer);
        $this->assertStringContainsString(NoPermission::WORDS, InPlace::part($viewer, ShowCertification::HEAD), 'Save is drawn disabled with the kit\'s words.');
        InPlace::assertDisabledIn(InPlace::part($viewer, ShowCertification::HEAD), 'deleteCertification');

    }

    public function test_a_steward_has_what_it_carries_disabled_and_its_own_fields_open(): void
    {
        $this->signInHolding(self::STEWARD);
        $this->script(self::certification(['permissions' => ['members.person.view']]));
        $steward = (string) $this->get('/admin/certifications/'.self::id())->getContent();
        $this->assertMatchesRegularExpression('/<fieldset\s+class="mh-record__fields" data-testid="certificationOwnFields">/', $steward);
        $this->assertMatchesRegularExpression('/<fieldset disabled\s+class="mh-record__fields" data-testid="certificationGivesFields">/', $steward);
        $this->assertStringContainsString('Only a system admin changes what it carries.', $steward);
    }

    public function test_a_save_of_its_own_fields_sends_one_change_with_the_tag_it_was_drawn_with(): void
    {
        $this->signInHolding(self::STEWARD);
        $this->script(self::certification());
        $page = 'http://localhost/admin/certifications/'.self::id();

        $this->api->respond('PATCH', '/api/v1/certifications/'.self::id(), 200, self::certification(['name' => 'Laser engraver two']));
        $this->from($page)->patch($page, self::form(['name' => 'Laser engraver two']))->assertRedirect($page);

        $sent = $this->api->callsTo('PATCH', '/api/v1/certifications/'.self::id());
        $this->assertCount(1, $sent);
        $this->assertSame(self::TAG, $sent[0]['headers']['If-Match'] ?? null);
        $this->assertSame('Laser engraver two', $sent[0]['body']['name'] ?? null);
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/certifications/'.self::id().'/permissions/preview'));
        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/certifications/'.self::id().'/permissions'));
    }

    public function test_a_save_where_what_it_carries_changed_draws_the_review_with_the_whole_form_and_saves_nothing(): void
    {
        $this->signInHolding(self::KEEPER);
        $this->script(self::certification(['permissions' => ['members.personList.view']]));
        $this->api->respond('POST', '/api/v1/certifications/'.self::id().'/permissions/preview', 200, ['holdersNow' => 3, 'gained' => ['members.identityCheck.view'], 'lost' => ['members.personList.view']]);
        $page = 'http://localhost/admin/certifications/'.self::id().'?from=%2Fadmin%2Fcertifications';

        $review = $this->from($page)->patch($page, self::form(['name' => 'Laser engraver two', 'permissions' => ['members.identityCheck.view', 'system.role.view'], 'within' => 'program'], ['members.personList.view']))->assertOk();

        $review->assertSeeInOrder(['Save Laser engraver?', 'Nothing is saved yet.', 'Name', 'Laser engraver', 'Laser engraver two', 'Changed', 'Within', 'data-testid="permissionsGained"', A::permission('members.identityCheck.view')['words'], 'data-testid="permissionsLost"', '3 people hold this now.', 'Not kept, since they can&#039;t be limited to a program:', A::permission('system.role.view')['words']], false);
        $review->assertSee('action="'.$page.'"', false)->assertSee('name="_method" value="PATCH"', false)->assertSee('name="reviewed" value="1"', false);
        $review->assertSee('<input type="hidden" name="name" value="Laser engraver two">', false)->assertSee('<input type="hidden" name="permissions[1]" value="system.role.view">', false);
        $review->assertSee('<input type="hidden" name="'.CertificationInput::DRAWN.'" value="', false)->assertSee('name="back" value="1"', false)->assertSee('Go back without saving');
        $this->assertSame(['permissions' => ['members.identityCheck.view'], 'within' => 'program'], $this->api->callsTo('POST', '/api/v1/certifications/'.self::id().'/permissions/preview')[0]['body'], 'What the reach can\'t carry is not sent.');
        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/certifications/'.self::id().'/permissions'));
        $this->assertSame([], $this->api->callsTo('PATCH', '/api/v1/certifications/'.self::id()));
    }

    public function test_the_reviews_save_sends_what_it_carries_and_then_its_fields_each_with_the_tag_before_it(): void
    {
        $this->signInHolding(self::KEEPER);
        $this->script(self::certification());
        $this->api->respond('PUT', '/api/v1/certifications/'.self::id().'/permissions', 200, ['etag' => self::SET_TAG] + self::certification(['permissions' => ['members.identityCheck.view']]));
        $this->api->respond('PATCH', '/api/v1/certifications/'.self::id(), 200, self::certification(['name' => 'Laser engraver two']));
        $page = 'http://localhost/admin/certifications/'.self::id();

        $this->from($page)->patch($page, self::form(['name' => 'Laser engraver two', 'permissions' => ['members.identityCheck.view'], 'reviewed' => '1', 'idempotencyKey' => str_repeat('k', 32)]))->assertRedirect($page);

        $set = $this->api->callsTo('PUT', '/api/v1/certifications/'.self::id().'/permissions');
        $changed = $this->api->callsTo('PATCH', '/api/v1/certifications/'.self::id());
        $this->assertSame(['permissions' => ['members.identityCheck.view'], 'within' => 'everywhere'], $set[0]['body']);
        $this->assertSame([self::TAG, str_repeat('k', 32)], [$set[0]['headers']['If-Match'] ?? null, $set[0]['headers']['Idempotency-Key'] ?? null]);
        $this->assertSame(self::SET_TAG, $changed[0]['headers']['If-Match'] ?? null, 'The fields go with the tag the first call answered.');
        $this->assertSame('Laser engraver two', $changed[0]['body']['name'] ?? null);
        $this->api->respond('PUT', '/api/v1/certifications/'.self::id().'/permissions', 200, ['etag' => self::SET_TAG] + self::certification(['permissions' => ['members.identityCheck.view']]));
        $this->from($page)->patch($page, self::form(['permissions' => ['members.identityCheck.view'], 'reviewed' => '1']))->assertRedirect($page);
        $this->assertCount(1, $this->api->callsTo('PATCH', '/api/v1/certifications/'.self::id()), 'Where only what it carries changed, its fields are not sent.');
    }

    public function test_go_back_without_saving_draws_the_page_with_what_was_typed_and_sends_nothing(): void
    {
        $this->signInHolding(self::KEEPER);
        $this->script(self::certification());
        $page = 'http://localhost/admin/certifications/'.self::id();

        $this->from($page)->patch($page, self::form(['name' => 'Laser engraver two', 'permissions' => ['members.identityCheck.view'], 'reviewed' => '1', 'back' => '1']))->assertRedirect($page);

        $html = (string) $this->get($page)->assertOk()->getContent();
        $this->assertStringContainsString('value="Laser engraver two"', $html);
        $this->assertMatchesRegularExpression('/value="members\.identityCheck\.view"[^>]*checked/', $html, 'What it carries comes back as typed.');
        $this->assertStringContainsString('data-mh-record-changed', InPlace::part($html, ShowCertification::HEAD));
        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/certifications/'.self::id().'/permissions'));
        $this->assertSame([], $this->api->callsTo('PATCH', '/api/v1/certifications/'.self::id()));
    }

    public function test_the_reviews_save_asks_to_confirm_it_is_you_and_a_cancel_brings_back_what_was_typed(): void
    {
        $this->signInHolding(self::KEEPER);
        $this->script(self::certification());
        $page = '/admin/certifications/'.self::id();
        $this->api->respond('PUT', '/api/v1/certifications/'.self::id().'/permissions', 403, A::refusal('reauthenticationNeeded', 'Prove it is you first.'));
        $this->api->respond('POST', '/api/v1/frontendReauthentications', 200, A::begunReauthentication());

        $this->from($page)->patch($page, self::form(['name' => 'Laser engraver two', 'permissions' => ['members.identityCheck.view'], 'reviewed' => '1']))->assertRedirect($page);
        $state = session(Reauthentications::DIALOG_KEY)['state'] ?? null;
        $this->assertIsString($state, 'The page draws the dialog.');
        $this->get('/confirm/cancel?state='.urlencode($state))->assertRedirect($page);

        $html = (string) $this->get($page)->assertOk()->getContent();
        $this->assertStringNotContainsString('data-testid="confirmDialog"', $html);
        $this->assertStringContainsString('value="Laser engraver two"', $html, 'What was typed comes back.');
        $this->assertMatchesRegularExpression('/value="members\.identityCheck\.view"[^>]*checked/', $html);
        $this->assertStringContainsString('data-mh-record-changed', InPlace::part($html, ShowCertification::HEAD));
        $this->assertCount(1, $this->api->callsTo('PUT', '/api/v1/certifications/'.self::id().'/permissions'), 'Nothing is sent again.');
        $this->assertSame([], $this->api->callsTo('PATCH', '/api/v1/certifications/'.self::id()));
    }

    public function test_confirmed_the_save_goes_through_once_for_what_it_carries_and_for_its_fields(): void
    {
        $this->signInHolding(self::KEEPER);
        $this->script(self::certification());
        $page = '/admin/certifications/'.self::id();
        $this->api->respond('PATCH', '/api/v1/certifications/'.self::id(), 200, self::certification(['name' => 'Laser engraver two']));

        $this->throughDialog('PUT', '/api/v1/certifications/'.self::id().'/permissions', 200, ['etag' => self::SET_TAG] + self::certification(['permissions' => ['members.identityCheck.view']]),
            $page, 'PATCH', $page, self::form(['name' => 'Laser engraver two', 'permissions' => ['members.identityCheck.view'], 'reviewed' => '1', 'idempotencyKey' => str_repeat('k', 32)]), 'setCertificationPermissions', ['certificationId' => self::id()])
            ->assertRedirect('http://localhost'.$page);

        $set = $this->api->callsTo('PUT', '/api/v1/certifications/'.self::id().'/permissions');
        $this->assertSame(str_repeat('k', 32), $set[1]['headers']['Idempotency-Key'] ?? null, 'The sending after the dialog carries the review\'s key.');
        $this->assertCount(1, $this->api->callsTo('PATCH', '/api/v1/certifications/'.self::id()), 'The fields are sent once.');
        $this->assertSame(self::SET_TAG, $this->api->callsTo('PATCH', '/api/v1/certifications/'.self::id())[0]['headers']['If-Match'] ?? null);
    }

    public function test_a_save_of_its_fields_alone_asks_to_confirm_it_is_you_too(): void
    {
        $this->signInHolding(self::STEWARD);
        $this->script(self::certification());
        $page = '/admin/certifications/'.self::id();

        $this->throughDialog('PATCH', '/api/v1/certifications/'.self::id(), 200, self::certification(['name' => 'Laser engraver two']),
            $page, 'PATCH', $page, self::form(['name' => 'Laser engraver two']), 'changeCertification', ['certificationId' => self::id()])->assertRedirect('http://localhost'.$page);

        $this->assertCount(2, $this->api->callsTo('PATCH', '/api/v1/certifications/'.self::id()));
    }

    public function test_after_the_dialog_the_save_comes_back_to_the_page_with_where_it_was_opened_from(): void
    {
        $this->signInHolding(self::STEWARD);
        $this->script(self::certification());
        $page = '/admin/certifications/'.self::id();
        $from = '/admin/people/'.A::id('person');
        $opened = $page.'?'.http_build_query(['from' => $from]);
        $this->assertStringContainsString('<input type="hidden" name="from" value="'.$from.'">', (string) $this->get($opened)->assertOk()->getContent(), 'The form carries where the page was opened from among its fields.');

        $this->throughDialog('PATCH', '/api/v1/certifications/'.self::id(), 200, self::certification(['name' => 'Laser engraver two']),
            $opened, 'PATCH', $page, self::form(['name' => 'Laser engraver two', 'from' => $from]), 'changeCertification', ['certificationId' => self::id()])->assertRedirect('http://localhost'.$opened);
    }

    public function test_a_press_posted_without_its_permission_is_refused_before_anything_is_sent_and_a_closed_group_is_not_read(): void
    {
        $this->signInHolding(['certifications.certification.view', 'system.role.view']);
        $this->script(self::certification());
        $page = 'http://localhost/admin/certifications/'.self::id();

        $answer = $this->from($page)->patch($page, self::form(['name' => 'Laser engraver two']));

        $this->assertBackWithRefusal($answer, $page, NoPermission::WORDS);
        $this->assertSame([], $this->api->callsTo('PATCH', '/api/v1/certifications/'.self::id()));
    }

    public function test_what_it_carries_posted_by_one_who_may_not_set_it_is_answered_as_its_disabled_grid_and_nothing_is_sent(): void
    {
        $this->signInHolding(self::STEWARD);
        $this->script(self::certification());
        $page = 'http://localhost/admin/certifications/'.self::id();
        $answer = $this->from($page)->patch($page, self::form(['name' => 'Laser engraver two', 'permissions' => ['members.identityCheck.view'], 'reviewed' => '1']));

        $this->assertBackWithRefusal($answer, $page, NoPermission::WORDS);
        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/certifications/'.self::id().'/permissions'), 'What it carries, posted by one who may not set it, is not sent.');
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/certifications/'.self::id().'/permissions/preview'));
        $this->assertSame([], $this->api->callsTo('PATCH', '/api/v1/certifications/'.self::id()), 'Nor the name beside it: no part of the save is left out without a word.');
    }

    public function test_the_page_posted_back_as_it_was_drawn_calls_nothing(): void
    {
        $this->signInHolding(self::KEEPER);
        $this->script(self::certification([
            'etag' => '"r3d21a5662f4fc77d9be05145ce650ca9"',
            'description' => "Safe use.\nAir assist on.", 'validityDays' => 365, 'renewalMethods' => ['grant', 'refresherProgram'],
            'area' => ['id' => A::id('main'), 'etag' => self::TAG, 'name' => 'Main building'], 'permissions' => ['members.person.view'], 'permissionsWithin' => 'area',
            'requirements' => [['type' => 'identityCheck', 'document' => null, 'accepts' => null], ['type' => 'credential', 'document' => null, 'accepts' => 'badge']],
            'documents' => [['id' => A::id('procedure'), 'etag' => self::TAG, 'title' => 'Procedure', 'description' => '', 'version' => 1, 'bodyFormat' => 'markdown', 'mustBeSigned' => false, 'linkUrl' => null]],
        ]));
        $this->api->fallback('GET', '/api/v1/documents', 200, A::list([A::agreement('procedure', 1, ['title' => 'Procedure', 'signing' => null])]));
        $page = 'http://localhost/admin/certifications/'.self::id();

        $drawn = self::drawnForm((string) $this->get($page)->assertOk()->getContent());
        $this->from($page)->patch($page, $drawn)->assertRedirect($page);

        $this->assertArrayHasKey(CertificationInput::DRAWN, $drawn, 'The page drew its fields open.');
        $this->assertArrayHasKey('withinDrawn', $drawn, 'And what it carries.');
        $this->assertSame([], $this->api->callsTo('PATCH', '/api/v1/certifications/'.self::id()), 'Posted back as drawn, the fields are not sent.');
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/certifications/'.self::id().'/permissions/preview'), 'Nor is what it carries reviewed.');
        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/certifications/'.self::id().'/permissions'));
    }

    public function test_the_holders_paged_on_a_page_opened_from_the_list_keep_its_stepping(): void
    {
        $this->signInHolding([...self::KEEPER, 'certifications.certificationHolding.view']);
        $this->script(self::certification());
        $this->api->fallback('GET', '/api/v1/certificationHoldings', 200, A::list([], 'nextpage'));
        $this->api->fallback('GET', '/api/v1/certifications/'.self::id().'/neighbors', 200, [
            'etag' => '"r5e3a163a961535d1bce369dbf44b351d"',
            'previous' => ['id' => A::id('before'), 'etag' => '"r03f4a0144b079cfb7598764456e29694"', 'name' => 'Bandsaw'], 'next' => ['id' => A::id('after'), 'etag' => '"r03f4a0144b079cfb7598764456e29694"', 'name' => 'Lathe'], 'place' => 2, 'totalSize' => 3, 'totalSizeIsMore' => false, 'inList' => true,
        ]);
        $from = 'from=%2Fadmin%2Fcertifications';

        $html = (string) $this->get('/admin/certifications/'.self::id().'?'.$from)->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#href="(http://localhost/admin/certifications/'.self::id().'\?[^"]*cursor=nextpage[^"]*)"#', $html);
        preg_match('#href="(http://localhost/admin/certifications/'.self::id().'\?[^"]*cursor=nextpage[^"]*)"#', $html, $next);
        $this->assertStringContainsString($from, $next[1], 'The holders\' next page keeps the list the page was opened from.');
        $this->assertStringContainsString('name="from" value="/admin/certifications"', InPlace::part($html, ShowCertification::HOLDERS), 'And so does the holders\' bar.');

        $paged = InPlace::part((string) $this->get(html_entity_decode($next[1]))->assertOk()->getContent(), ShowCertification::HEAD);
        $this->assertStringContainsString('rel="prev"', $paged);
        $this->assertStringContainsString('rel="next"', $paged);
        $this->assertStringContainsString('2 of 3', $paged, 'The place in the list stands.');
        $this->assertCount(2, $this->api->callsTo('GET', '/api/v1/certifications/'.self::id().'/neighbors'));
    }

    public function test_after_an_answer_whose_outcome_is_not_known_the_same_press_sends_the_same_key(): void
    {
        $this->signInHolding(self::KEEPER);
        $this->script(self::certification());
        $page = 'http://localhost/admin/certifications/'.self::id();
        $key = str_repeat('a', 32);
        $this->api->respond('PUT', '/api/v1/certifications/'.self::id().'/permissions', 503, A::refusal('unavailable', 'The member system did not answer in time.'));
        $this->api->respond('PUT', '/api/v1/certifications/'.self::id().'/permissions', 200, ['etag' => self::SET_TAG] + self::certification(['permissions' => ['members.identityCheck.view']]));
        $this->api->respond('POST', '/api/v1/certifications/'.self::id().'/permissions/preview', 200, ['holdersNow' => 0, 'gained' => ['members.identityCheck.view'], 'lost' => []]);

        $this->from($page)->patch($page, self::form(['permissions' => ['members.identityCheck.view'], 'reviewed' => '1', 'idempotencyKey' => $key]))->assertRedirect($page);
        $again = (string) $this->get($page)->assertOk()->getContent();
        $this->assertStringContainsString('name="idempotencyKey" value="'.$key.'"', $again, 'The page keeps the key it sent.');
        $review = $this->from($page)->patch($page, self::form(['permissions' => ['members.identityCheck.view'], 'idempotencyKey' => $key]))->assertOk();
        $review->assertSee('name="idempotencyKey" value="'.$key.'"', false);
        $this->from($page)->patch($page, self::form(['permissions' => ['members.identityCheck.view'], 'reviewed' => '1', 'idempotencyKey' => $key]))->assertRedirect($page);

        $sent = $this->api->callsTo('PUT', '/api/v1/certifications/'.self::id().'/permissions');
        $this->assertSame([$key, $key], [$sent[0]['headers']['Idempotency-Key'] ?? null, $sent[1]['headers']['Idempotency-Key'] ?? null]);
    }

    public function test_where_what_it_carries_saves_and_the_fields_are_refused_the_page_says_so_and_a_second_save_sends_the_fields_alone(): void
    {
        $this->signInHolding(self::KEEPER);
        $this->script(self::certification());
        $page = 'http://localhost/admin/certifications/'.self::id();
        $carrying = ['etag' => self::SET_TAG] + self::certification(['permissions' => ['members.identityCheck.view']]);
        $this->api->respond('PUT', '/api/v1/certifications/'.self::id().'/permissions', 200, $carrying);
        $this->api->respond('PATCH', '/api/v1/certifications/'.self::id(), 422, A::refusal('limitNotAllowed', 'Some of what you entered is not right.', ['name' => 'Give it a shorter name.']));

        $this->from($page)->patch($page, self::form(['name' => 'Laser engraver two', 'permissions' => ['members.identityCheck.view'], 'reviewed' => '1']))->assertRedirect($page);
        $this->api->respond('GET', '/api/v1/certifications/'.self::id(), 200, $carrying);
        $html = (string) $this->get($page)->assertOk()->getContent();

        $this->assertStringContainsString('The other changes were saved.', $html, 'The person is told what it carries was saved.');
        $this->assertStringContainsString('Give it a shorter name.', $html);
        $this->assertStringContainsString('value="Laser engraver two"', $html, 'What was typed and not saved stands.');
        $this->assertStringContainsString('name="permissionsDrawn[]" value="members.identityCheck.view"', $html, 'What it carries is drawn as it now stands, so a second Save does not send it again.');
        $this->assertStringContainsString('name="etag" value="'.e(self::SET_TAG).'"', $html, 'With the tag the saved call answered.');
        $this->assertCount(1, $this->api->callsTo('PUT', '/api/v1/certifications/'.self::id().'/permissions'));
    }

    public function test_a_refusal_of_the_preview_and_of_a_change_only_a_system_admin_may_make_comes_back_to_the_page_in_the_servers_words(): void
    {
        $this->signInHolding(self::KEEPER);
        $this->script(self::certification());
        $page = 'http://localhost/admin/certifications/'.self::id();
        $this->api->respond('POST', '/api/v1/certifications/'.self::id().'/permissions/preview', 422, A::refusal('limitNotAllowed', 'Only a certification that belongs to an area can carry permissions within its area.'));
        $this->api->respond('PATCH', '/api/v1/certifications/'.self::id(), 403, A::refusal('permissionMissing', 'You can\'t change how long Laser engraver lasts: it carries permissions, so a system admin changes it.', permission: 'system.globalAdmin'));

        $this->assertBackWithRefusal($this->from($page)->patch($page, self::form(['permissions' => ['access.area.edit'], 'within' => 'area'])), $page, 'Only a certification that belongs to an area can carry permissions within its area.');
        $this->assertBackWithRefusal($this->from($page)->patch($page, self::form(['validityDays' => '400'])), $page, 'You can\'t change how long Laser engraver lasts: it carries permissions, so a system admin changes it.');
    }

    public function test_a_list_refused_costs_its_group_alone(): void
    {
        $this->signInHolding(self::KEEPER);
        $this->api->respond('GET', '/api/v1/areas', 503, A::refusal('unavailable', 'The member system did not answer in time.'));
        $this->api->respond('GET', '/api/v1/permissions', 503, A::refusal('unavailable', 'The member system did not answer in time.'));
        $this->script(self::certification());

        $html = (string) $this->get('/admin/certifications/'.self::id())->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/<select [^>]*name="areaId"[^>]* disabled/', $html, 'The area is drawn disabled.');
        $this->assertStringNotContainsString('name="areaDrawn"', $html, 'And not sent.');
        $this->assertStringNotContainsString('name="withinDrawn"', $html, 'What it carries is not sent.');
        $this->assertStringContainsString('The member system did not answer in time.', $html);
        $this->assertStringContainsString('value="Laser engraver"', $html, 'The rest of the page draws.');
    }

    public function test_a_new_certification_is_made_on_a_page_with_create(): void
    {
        $this->signInHolding(self::STEWARD);
        $this->api->fallback('GET', '/api/v1/documents', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));

        $page = $this->get('/admin/certifications/new')->assertOk();

        $html = (string) $page->getContent();
        $head = InPlace::part($html, ShowCertification::HEAD);
        $this->assertStringContainsString('>Create</button>', $head);
        $this->assertStringNotContainsString('data-testid="more"', $head);
        $this->assertStringNotContainsString('data-mh-modal-body', $html);
        $page->assertSee('action="http://localhost/admin/certifications" data-mh-page', false)->assertSee('name="idempotencyKey"', false);
        $page->assertSeeInOrder(['Details', 'Requirements', 'Documents', 'App permissions granted'])->assertDontSee('data-testid="newCertificationDocument"', false);
        $this->api->respond('POST', '/api/v1/certifications', 201, self::certification());
        $this->post('/admin/certifications', ['name' => 'Laser engraver', 'idempotencyKey' => str_repeat('a', 32)])->assertRedirect('/admin/certifications/'.self::id());
        $this->assertSame(str_repeat('a', 32), $this->api->callsTo('POST', '/api/v1/certifications')[0]['headers']['Idempotency-Key'] ?? null);
        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/certifications/'.self::id().'/permissions'), 'Nothing it carries was typed, so nothing is set.');
    }

    public function test_a_new_certification_asks_what_it_carries_and_create_sets_it_once_made_without_a_review(): void
    {
        $this->signInHolding(self::KEEPER);
        $this->api->fallback('GET', '/api/v1/documents', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/areas', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));

        $html = (string) $this->get('/admin/certifications/new')->assertOk()->getContent();
        $this->assertStringContainsString('data-testid="certificationPermissionsGrid"', $html);
        $this->assertStringContainsString('name="withinDrawn" value="everywhere"', $html);
        $this->assertStringNotContainsString('data-testid="certificationPermissionsReviewed"', $html, 'A new certification has nobody to review.');

        $this->api->respond('POST', '/api/v1/certifications', 201, self::certification());
        $this->api->respond('PUT', '/api/v1/certifications/'.self::id().'/permissions', 200, ['etag' => self::SET_TAG] + self::certification(['permissions' => ['members.identityCheck.view']]));
        $this->post('/admin/certifications', ['name' => 'Laser engraver', 'idempotencyKey' => str_repeat('a', 32), 'within' => 'everywhere', 'withinDrawn' => 'everywhere', 'permissions' => ['members.identityCheck.view']])
            ->assertRedirect('/admin/certifications/'.self::id());

        $set = $this->api->callsTo('PUT', '/api/v1/certifications/'.self::id().'/permissions');
        $this->assertSame([['permissions' => ['members.identityCheck.view'], 'within' => 'everywhere']], array_column($set, 'body'));
        $this->assertSame(self::TAG, $set[0]['headers']['If-Match'] ?? null, 'Set with the tag the creation answered.');
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/certifications/'.self::id().'/permissions/preview'));
    }

    public function test_a_refusal_of_what_a_new_certification_carries_leads_to_its_page_with_the_refusal_and_what_was_typed(): void
    {
        $this->signInHolding(self::KEEPER);
        $this->script(self::certification());
        $words = 'You can\'t give a certification that permission.';
        $this->api->respond('POST', '/api/v1/certifications', 201, self::certification());
        $this->api->respond('PUT', '/api/v1/certifications/'.self::id().'/permissions', 400, A::refusal('invalidArgument', $words));

        $this->post('/admin/certifications', ['name' => 'Laser engraver', 'idempotencyKey' => str_repeat('a', 32), 'within' => 'everywhere', 'withinDrawn' => 'everywhere', 'permissions' => ['members.identityCheck.view']])
            ->assertRedirect('http://localhost/admin/certifications/'.self::id());
        $page = $this->get('/admin/certifications/'.self::id())->assertOk();

        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/certifications'), 'The certification is made once.');
        $page->assertSee($words);
        $this->assertMatchesRegularExpression('#value="members.identityCheck.view"[^>]*checked#', (string) $page->getContent(), 'What was typed is drawn again.');
    }

    public function test_what_a_new_certification_carries_asks_to_confirm_it_is_you_and_the_answer_sends_the_create_again_under_its_key(): void
    {
        $this->signInHolding(self::KEEPER);
        $this->script(self::certification());
        $this->api->respond('POST', '/api/v1/certifications', 201, self::certification());
        $this->api->respond('POST', '/api/v1/certifications', 201, self::certification());

        $this->throughDialog('PUT', '/api/v1/certifications/'.self::id().'/permissions', 200, ['etag' => self::SET_TAG] + self::certification(['permissions' => ['members.identityCheck.view']]),
            '/admin/certifications/new', 'POST', '/admin/certifications', ['name' => 'Laser engraver', 'idempotencyKey' => str_repeat('a', 32), 'within' => 'everywhere', 'withinDrawn' => 'everywhere', 'permissions' => ['members.identityCheck.view']],
            'setCertificationPermissions', ['certificationId' => self::id()])
            ->assertRedirect('http://localhost/admin/certifications/'.self::id());

        $made = $this->api->callsTo('POST', '/api/v1/certifications');
        $this->assertSame([str_repeat('a', 32), str_repeat('a', 32)], array_map(static fn (array $call): ?string => $call['headers']['Idempotency-Key'] ?? null, $made), 'The create is sent again under its key, so it answers the one it made.');
        $this->assertCount(2, $this->api->callsTo('PUT', '/api/v1/certifications/'.self::id().'/permissions'), 'What it carries is set once confirmed.');
    }

    /**
     * Send a form whose first call is refused for a reauthentication, then answer the dialog, as
     * AdminScreenTestCase::sendThroughReauthentication() does; the page's form carries figures too short to look
     * for in the dialog, so that check is the base's alone.
     *
     * @param  string  $method  The API's method of the call.
     * @param  string  $apiPath  The call's path.
     * @param  int  $status  Its status after the dialog.
     * @param  ?array<string, mixed>  $success  Its answer after the dialog.
     * @param  string  $from  The page the form is sent from.
     * @param  string  $formMethod  The form's method.
     * @param  string  $action  The form's address.
     * @param  array<string, mixed>  $input  The form.
     * @param  string  $operationId  The operation the dialog is for.
     * @param  array<string, string>  $pathParameters  Its record.
     * @return TestResponse<Response>
     */
    private function throughDialog(string $method, string $apiPath, int $status, ?array $success, string $from, string $formMethod, string $action, array $input, string $operationId, array $pathParameters): TestResponse
    {
        $this->api->respond($method, $apiPath, 403, A::refusal('reauthenticationNeeded', 'Prove it is you first.'));
        $this->api->respond($method, $apiPath, $status, $success);
        $this->api->respond('POST', '/api/v1/frontendReauthentications', 200, A::begunReauthentication());
        $this->api->respond('POST', '/api/v1/frontendReauthentications/'.A::id('reauthentication').'/answers', 204, null);

        $this->from($from)->call($formMethod, $action, $input)->assertRedirect($from);
        $this->assertSame(['operationId' => $operationId, 'pathParameters' => $pathParameters], $this->api->callsTo('POST', '/api/v1/frontendReauthentications')[0]['body']);
        $dialog = session(Reauthentications::DIALOG_KEY);
        $this->assertIsArray($dialog, 'The page draws the dialog.');
        $this->assertStringNotContainsString('Laser engraver two', (string) json_encode($dialog), 'What was typed is never in the dialog.');

        return $this->from($from)->call($formMethod, $action, [Reauthentications::STATE_FIELD => $dialog['state'], Reauthentications::WAY_FIELD => 'authenticatorCode', Reauthentications::ANSWER_FIELD => '123456']);
    }

    /**
     * What the page's form sends as it was drawn, read from its markup as a browser reads it: every named field
     * of the form not disabled and not inside a disabled fieldset, a tick or a choice only where it is checked,
     * a list's selected option, a text area's text.
     *
     * @param  string  $html  The page.
     * @return array<int|string, mixed>
     */
    private static function drawnForm(string $html): array
    {
        $document = new \DOMDocument;
        @$document->loadHTML($html);
        $pairs = [];
        foreach ((new \DOMXPath($document))->query('//form[@id="'.ShowCertification::FORM_ID.'"]//*[self::input or self::select or self::textarea][@name]') ?: [] as $field) {
            if (! $field instanceof \DOMElement || $field->hasAttribute('disabled')) {
                continue;
            }
            for ($up = $field->parentNode; $up instanceof \DOMElement; $up = $up->parentNode) {
                if ($up->nodeName === 'fieldset' && $up->hasAttribute('disabled')) {
                    continue 2;
                }
            }
            $type = strtolower($field->getAttribute('type'));
            if ($field->nodeName === 'input' && in_array($type, ['checkbox', 'radio'], true) && ! $field->hasAttribute('checked')) {
                continue;
            }
            if ($field->nodeName === 'select') {
                $chosen = '';
                foreach ($field->getElementsByTagName('option') as $at => $option) {
                    if ($at === 0 || $option->hasAttribute('selected')) {
                        $chosen = $option->getAttribute('value');
                    }
                }
                $value = $chosen;
            } elseif ($field->nodeName === 'textarea') {
                $value = preg_replace('/^\n/', '', $field->textContent) ?? '';
            } else {
                $value = $field->getAttribute('value');
            }
            $pairs[] = urlencode($field->getAttribute('name')).'='.urlencode($value);
        }
        parse_str(implode('&', $pairs), $form);

        return $form;
    }

    /**
     * Answer the reads the page makes, the certification among them.
     *
     * @param  array<string, mixed>  $certification  The certification as the API answers it.
     */
    private function script(array $certification): void
    {
        $this->api->fallback('GET', '/api/v1/certifications/'.self::id(), 200, $certification);
        $this->api->fallback('GET', '/api/v1/certificationHoldings', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/areas', 200, A::list([PlaceScreensTest::area('main', 'Main building')]));
        $this->api->fallback('GET', '/api/v1/areas/'.A::id('main'), 200, ['hardware' => [], 'requirements' => [], 'certifications' => []] + PlaceScreensTest::area('main', 'Main building'));
        $this->api->fallback('GET', '/api/v1/documents', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/directorySyncs', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));
        $this->api->fallback('GET', '/api/v1/roles', 200, A::list([]));
    }

    /**
     * What the page's form sends as it was drawn of the certification of {@see Certification()}, with what was
     * typed otherwise.
     *
     * @param  array<string, mixed>  $typed  Fields typed otherwise, and any other field the press sends.
     * @param  list<string>  $carried  The permissions the page drew it carrying.
     * @return array<string, mixed>
     */
    private static function form(array $typed = [], array $carried = []): array
    {
        $drawn = Certification::fromArray(self::certification(['permissions' => $carried]));

        return $typed + [
            'etag' => self::TAG, 'name' => 'Laser engraver', 'description' => '', 'validityDays' => '', 'drawnValidityDays' => '', 'renewalOpensDays' => '60', 'renewableDaysAfterExpiry' => '90',
            'requirementsDrawn' => '1',
            CertificationInput::DRAWN => CertificationInput::drawnDigest($drawn, false, true),
            'within' => 'everywhere', 'withinDrawn' => 'everywhere', 'permissions' => $carried, 'permissionsDrawn' => $carried,
        ];
    }

    /**
     * The certification's id.
     */
    private static function id(): string
    {
        return A::id('laser');
    }

    /**
     * A certification as the API answers it.
     *
     * @param  array<string, mixed>  $fields  Fields that differ.
     * @return array<string, mixed>
     */
    private static function certification(array $fields = []): array
    {
        return $fields + [
            'id' => self::id(),
            'etag' => self::TAG, 'name' => 'Laser engraver', 'description' => '', 'area' => null, 'validityDays' => null, 'validityAppliesFrom' => null,
            'renewalOpensDays' => 60, 'renewableDaysAfterExpiry' => 90, 'renewalMethods' => [], 'program' => null, 'refresherProgram' => null,
            'permissions' => [], 'permissionsWithin' => 'everywhere', 'documents' => [], 'requirements' => [], 'retiredAt' => null,
            'createdAt' => PlaceScreensTest::moment(), 'updatedAt' => PlaceScreensTest::moment(),
        ];
    }
}

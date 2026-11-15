<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Services\Admin\AdminFeedback;
use Carbon\CarbonImmutable;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * The Readers page (docs/design.md R576, D240, INT-14, R520): the working keys given the access check,
 * each with when it last called in plain words and whether it is overdue, what it said of itself, what
 * it shows and the demonstration it is in; starting a demonstration, with the dialog that confirms it is
 * you where the API asks it; ending one with none; the key's own page marks a reader in a demonstration;
 * and the entry of the Access group, offered to whoever may view keys.
 */
final class ReadersScreensTest extends AdminScreenTestCase
{
    /** The moment the test runs at, which every moment of its answers is built from. */
    private CarbonImmutable $now;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->now = CarbonImmutable::now('UTC')->startOfMinute();
        $this->travelTo($this->now);
    }

    public function test_an_admin_who_may_only_view_sees_the_readers_as_they_stand_and_is_offered_nothing_to_change(): void
    {
        $this->signInHolding(['system.integrationKey.view']);
        $this->api->answer('GET', '/api/v1/integrationKeys', 200, A::list($this->keys()));

        $page = $this->get('/admin/readers');

        self::assertAdminPage($page);
        self::assertMenuOffers($page, 'Readers');
        $this->assertSame(['revoked' => 'false', 'limit' => '200'], array_intersect_key($this->api->callsTo('GET', '/api/v1/integrationKeys')[0]['query'], ['revoked' => 1, 'limit' => 1]));
        $page->assertSeeInOrder(['Front door reader', '5 minutes ago', 'makerhome-reader 1.4.0', 'welcome', 'None', 'Laser reader', 'Never', 'Overdue', 'Nothing yet', 'Its own words', 'In a demonstration', 'Laser cutter, until', 'It lets nobody in until the demonstration ends.']);
        $page->assertDontSee('Office script')->assertDontSee('Ended reader');
        $page->assertDontSee('data-testid="startDemonstration"', false)->assertDontSee('data-testid="endDemonstration"', false);
        $page->assertSee('href="http://localhost/admin/keys/'.A::id('front').'"', false);
    }

    public function test_an_admin_who_may_manage_is_offered_to_start_and_to_end_a_demonstration(): void
    {
        $this->signInHolding(['system.integrationKey.view', 'system.integrationKey.manage']);
        $this->api->answer('GET', '/api/v1/integrationKeys', 200, A::list($this->keys()));

        $page = $this->get('/admin/readers');

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['Front door reader', 'Start a demonstration', 'Laser reader', 'Change the demonstration', 'End the demonstration'], false);
        $page->assertSee('href="http://localhost/admin/readers/'.A::id('front').'/demonstration" data-mh-modal', false);
    }

    public function test_the_form_offers_the_reference_readers_demonstrations_and_another_name(): void
    {
        $this->signInHolding(['system.integrationKey.view', 'system.integrationKey.manage']);
        $this->api->answer('GET', '/api/v1/integrationKeys/'.A::id('front'), 200, $this->reader('front', 'Front door reader'));

        $form = $this->get('/admin/readers/'.A::id('front').'/demonstration');

        self::assertAdminPage($form);
        $form->assertSeeInOrder(['Front door', 'Laser cutter', 'Laser, class needed', '3D printer', 'Class in session', 'Laser out of service', 'Another demonstration', 'Its name', 'Until']);
        $form->assertSee('value="frontDoor" checked', false)->assertSee('data-mh-shown-when="choice:another"', false)->assertSee('name="_method" value="PUT"', false);
    }

    public function test_starting_a_demonstration_asks_for_the_proof_and_gives_it_and_sends_the_name_alone(): void
    {
        $this->signInHolding(['system.integrationKey.view', 'system.integrationKey.manage']);
        $keyId = A::id('front');
        $done = ['demonstration' => ['name' => 'laserFree', 'endsAt' => $this->at('+2 hours')]] + $this->reader('front', 'Front door reader');

        $answer = $this->sendThroughFreshProof('PUT', '/api/v1/integrationKeys/'.$keyId.'/demonstration', 200, $done, '/admin/readers/'.$keyId.'/demonstration', 'PUT', '/admin/readers/'.$keyId.'/demonstration', ['choice' => 'laserFree', 'otherName' => '', 'endsAt' => ''], 'setIntegrationKeyDemonstration', ['integrationKeyId' => $keyId]);

        $answer->assertRedirect('/admin/readers')->assertSessionHas(AdminFeedback::DONE, 'Front door reader is showing the demonstration Laser cutter. It lets nobody in until the demonstration ends.');
        $this->assertSame(['name' => 'laserFree'], $this->api->callsTo('PUT', '/api/v1/integrationKeys/'.$keyId.'/demonstration')[1]['body']);
    }

    public function test_another_name_and_an_end_are_sent_as_typed_the_end_in_utc(): void
    {
        $this->signInHolding(['system.integrationKey.view', 'system.integrationKey.manage'], 'America/New_York');
        $keyId = A::id('front');
        $endsAt = $this->now->addHours(3);
        $this->api->answer('PUT', '/api/v1/integrationKeys/'.$keyId.'/demonstration', 200, ['demonstration' => ['name' => 'benchTest', 'endsAt' => $endsAt->format('Y-m-d\TH:i:s\Z')]] + $this->reader('front', 'Front door reader'));

        $this->put('/admin/readers/'.$keyId.'/demonstration', ['choice' => 'another', 'otherName' => ' benchTest ', 'endsAt' => $endsAt->setTimezone('America/New_York')->format('Y-m-d\TH:i')])
            ->assertRedirect('/admin/readers');

        $this->assertSame(['name' => 'benchTest', 'endsAt' => $endsAt->format('Y-m-d\TH:i:s\Z')], $this->api->callsTo('PUT', '/api/v1/integrationKeys/'.$keyId.'/demonstration')[0]['body']);
    }

    public function test_no_name_is_refused_before_the_api_is_asked_and_the_apis_refusal_comes_back_to_the_form(): void
    {
        $this->signInHolding(['system.integrationKey.view', 'system.integrationKey.manage']);
        $keyId = A::id('front');
        $this->api->fallback('GET', '/api/v1/integrationKeys/'.$keyId, 200, $this->reader('front', 'Front door reader'));
        $form = '/admin/readers/'.$keyId.'/demonstration';

        $this->assertBackWithRefusal($this->from($form)->put($form, ['choice' => 'another', 'otherName' => '  ']), $form, 'Choose a demonstration, or type its name.');
        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/integrationKeys/'.$keyId.'/demonstration'));

        $this->api->answer('PUT', '/api/v1/integrationKeys/'.$keyId.'/demonstration', 400, A::refusal('malformed', 'Nothing was changed: the name is not of the right form.', ['name' => 'A demonstration\'s name is a letter followed by letters and digits, at most 32 of them.']));
        $this->assertBackWithRefusal($this->from($form)->put($form, ['choice' => 'another', 'otherName' => 'front door']), $form, 'Nothing was changed: the name is not of the right form.', 'demonstrationName');
    }

    public function test_ending_a_demonstration_asks_no_proof_and_says_the_reader_is_back_in_use(): void
    {
        $this->signInHolding(['system.integrationKey.view', 'system.integrationKey.manage']);
        $keyId = A::id('laser');
        $this->api->answer('DELETE', '/api/v1/integrationKeys/'.$keyId.'/demonstration', 200, $this->reader('laser', 'Laser reader'));

        $this->from('/admin/readers')->delete('/admin/readers/'.$keyId.'/demonstration')
            ->assertRedirect('/admin/readers')->assertSessionHas(AdminFeedback::DONE, 'Laser reader is back in use. Its next scan is checked as usual.');
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/frontendProofs'));
        $this->assertCount(1, $this->api->callsTo('DELETE', '/api/v1/integrationKeys/'.$keyId.'/demonstration'));
    }

    public function test_the_keys_page_marks_a_reader_in_a_demonstration(): void
    {
        $this->signInHolding(['system.integrationKey.view']);
        $this->api->fallback('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));
        $this->api->answer('GET', '/api/v1/integrationKeys/'.A::id('laser'), 200, ['demonstration' => ['name' => 'laserFree', 'endsAt' => $this->at('+1 hour')]] + $this->reader('laser', 'Laser reader'));
        $this->api->answer('GET', '/api/v1/integrationKeys/'.A::id('front'), 200, $this->reader('front', 'Front door reader'));

        $this->get('/admin/keys/'.A::id('laser'))->assertSee('data-testid="keyInDemonstration"', false)->assertSee('This reader is showing the demonstration Laser cutter until')->assertSee('It lets nobody in until the demonstration ends.');
        $this->get('/admin/keys/'.A::id('front'))->assertDontSee('data-testid="keyInDemonstration"', false);
    }

    public function test_an_admin_who_may_not_view_keys_is_not_offered_the_page_and_is_shown_the_refusal(): void
    {
        $this->signInHolding(['system.role.view']);
        $this->api->answer('GET', '/api/v1/integrationKeys', 403, A::refusal('permissionMissing', 'You may not see the keys.', permission: 'system.integrationKey.view'));

        $page = $this->get('/admin/readers');

        self::assertAdminPage($page, 403);
        self::assertMenuLacks($page, 'Readers');
        $page->assertSee('You may not see the keys.');
    }

    /**
     * The keys the list answers: two readers, one in a demonstration and overdue, and a key that checks
     * no access and a reader past its end, which the page leaves out.
     *
     * @return list<array<string, mixed>>
     */
    private function keys(): array
    {
        return [
            ['lastCalledAt' => $this->at('-5 minutes'), 'clientName' => 'makerhome-reader', 'clientVersion' => '1.4.0', 'screen' => ['layout' => 'welcome', 'values' => new \stdClass]] + $this->reader('front', 'Front door reader'),
            A::integrationKey('office', 'Office script', ['system.job.view']),
            ['quiet' => true, 'expectedEverySeconds' => 60, 'demonstration' => ['name' => 'laserFree', 'endsAt' => $this->at('+1 hour')]] + $this->reader('laser', 'Laser reader'),
            ['state' => 'ended'] + $this->reader('ended', 'Ended reader'),
        ];
    }

    /**
     * A working key given the access check.
     *
     * @return array<string, mixed>
     */
    private function reader(string $word, string $name): array
    {
        return ['kind' => 'general'] + A::integrationKey($word, $name, ['access.check.start']);
    }

    /**
     * A moment as the API writes it, relative to the test's own.
     *
     * @param  string  $change  How far from it, as `+1 hour`.
     */
    private function at(string $change): string
    {
        return $this->now->modify($change)->format('Y-m-d\TH:i:s\Z');
    }
}

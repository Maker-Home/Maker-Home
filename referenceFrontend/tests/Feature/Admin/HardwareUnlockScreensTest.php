<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Http\Controllers\Admin\Hardware\ShowHardware;
use App\Services\Admin\AdminFeedback;
use App\Support\Admin\Lists\ListUrl;
use Carbon\CarbonImmutable;
use Dom\HTMLDocument;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * Unlocking hardware by hand on the screens (docs/design.md HW-16, ADM-16, QUE-1): the admin home's
 * shortcut Unlock opens the form, which offers each piece by the name of the door or tool it is at, the
 * piece's name beside it where a place has more than one, and one that cannot be unlocked drawn disabled
 * with the server's few words; the form sends the hours and minutes as seconds with the piece's tag, through
 * the confirm-it-is-you dialog; a piece's page offers Unlock in More and Lock while an admin's unlock holds,
 * and says until when and by whom or for which session, and its hooks; both keep where the piece's page was
 * opened from; each control is drawn disabled for a person without the permission, and Unlock where there
 * is no door or tool to unlock.
 */
final class HardwareUnlockScreensTest extends AdminScreenTestCase
{
    private const array MANAGER = ['access.hardware.view', 'access.hardwareRelease.view', 'access.hardware.unlock'];

    private CarbonImmutable $now;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->now = CarbonImmutable::now('UTC')->startOfMinute();
        $this->travelTo($this->now);
        $this->api->fallback('GET', '/api/v1/hardwareReleases', 200, A::list([]));
    }

    public function test_the_form_offers_each_piece_by_its_place_and_draws_one_that_cannot_be_unlocked_disabled(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->respond('GET', '/api/v1/hardware', 200, A::list([
            $this->piece('front', 'Front reader', ['type' => 'area', 'id' => A::id('door'), 'etag' => '"r1"', 'name' => 'Front door']),
            $this->piece('laserA', 'Left reader', ['type' => 'tool', 'id' => A::id('laser'), 'etag' => '"r1"', 'name' => 'Laser engraver']),
            $this->piece('laserB', 'Right reader', ['type' => 'tool', 'id' => A::id('laser'), 'etag' => '"r1"', 'name' => 'Laser engraver']),
            ['cannotUnlockReason' => 'noLocation'] + $this->piece('spare', 'Spare reader', null),
        ]));

        $form = $this->get('/admin/hardware/unlock')->assertOk();

        $form->assertSeeInOrder(['Front door', 'Laser engraver (Left reader)', 'Laser engraver (Right reader)', 'Spare reader', 'No location', 'Hours', 'Minutes']);
        $form->assertSee('Up to 8 hours. Anyone can use it until then, and nobody is recorded.');
        $spare = HTMLDocument::createFromString((string) $form->getContent(), LIBXML_NOERROR)->querySelector('[data-testid="unlockChoice-'.A::id('spare').'"]');
        $this->assertNotNull($spare);
        $this->assertTrue($spare->hasAttribute('disabled'));
    }

    public function test_with_no_door_or_tool_to_unlock_the_form_says_so_and_unlock_is_drawn_disabled(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->respond('GET', '/api/v1/hardware', 200, A::list([]));

        $form = $this->get('/admin/hardware/unlock')->assertOk();

        $form->assertSee('data-testid="unlockNothing"', false);
        $this->assertDisabledWith($form, 'modalSave', 'There is no door or tool to unlock.');
    }

    public function test_unlock_sends_the_time_in_seconds_with_the_pieces_tag_through_the_dialog_and_leads_to_its_page(): void
    {
        $this->signInHolding(self::MANAGER);
        $id = A::id('front');
        $piece = $this->piece('front', 'Front reader', ['type' => 'area', 'id' => A::id('door'), 'etag' => '"r1"', 'name' => 'Front door']);
        $this->api->fallback('GET', '/api/v1/hardware/'.$id, 200, $piece);
        $done = ['unlock' => ['endsAt' => $this->at('+90 minutes'), 'startedAt' => $this->at('+0 minutes'), 'startedBy' => null, 'startedByIntegrationKey' => null], 'unlockedUntil' => $this->at('+90 minutes')] + $piece;

        $response = $this->sendThroughReauthentication('POST', '/api/v1/hardware/'.$id.'/unlock', 200, $done, '/admin/hardware/unlock?hardwareId='.$id, 'POST', '/admin/hardware/unlock', ['hardwareId' => $id, 'fixed' => $id, 'hours' => '1', 'minutes' => '30', 'etag' => [$id => $piece['etag']]], 'unlockHardware', ['hardwareId' => $id]);

        $response->assertRedirect('/admin/hardware/'.$id);
        $this->assertNull(session(AdminFeedback::DONE), 'The card drawn again shows it unlocked: nothing more is said.');
        $sent = $this->api->callsTo('POST', '/api/v1/hardware/'.$id.'/unlock');
        $this->assertSame(['seconds' => 5400], $sent[1]['body']);
        $this->assertSame($piece['etag'], $sent[1]['headers']['If-Match'] ?? null);
    }

    public function test_a_pieces_page_offers_unlock_and_lock_and_says_until_when_and_by_whom_and_its_hooks(): void
    {
        $this->signInHolding(self::MANAGER);
        $piece = [
            'etag' => '"r8334916245132121a4925fce716e11e1"',
            'unlock' => ['endsAt' => $this->at('+1 hour'), 'startedAt' => $this->at('-5 minutes'), 'startedBy' => ['id' => A::id('sam'), 'etag' => '"r1"', 'name' => 'Sam Rivera'], 'startedByIntegrationKey' => null],
            'unlockedUntil' => $this->at('+1 hour'),
            'settings' => new \stdClass, 'webhookSubscription' => ['id' => A::id('hook'), 'etag' => '"r1"', 'url' => 'http://198.51.100.5:8437/hook', 'lastDeliveredAt' => null],
        ] + $this->piece('front', 'Front reader', ['type' => 'area', 'id' => A::id('door'), 'etag' => '"r1"', 'name' => 'Front door']);

        $page = $this->pageOf($piece);

        $page->assertSee('by Sam Rivera')->assertSee('http://198.51.100.5:8437/hook')->assertSee('Nothing delivered yet');
        $page->assertSee('href="http://localhost/admin/hardware/unlock?hardwareId='.A::id('front').'"', false);
        $page->assertSee('data-testid="lockHardware"', false);
        $this->api->respond('POST', '/api/v1/hardware/'.A::id('front').'/lock', 200, ['unlockedFor' => ['id' => A::id('class'), 'etag' => '"r1"', 'name' => 'Laser basics'], 'unlockedUntil' => $this->at('+20 minutes')] + $this->piece('front', 'Front reader'));
        $this->from('/admin/hardware/'.A::id('front'))->delete('/admin/hardware/'.A::id('front').'/unlock', ['etag' => '"r20fcd0d208b55b94bdcadd531e3c3dc7"'])
            ->assertRedirect('/admin/hardware/'.A::id('front'))->assertSessionMissing(AdminFeedback::DONE);
    }

    public function test_unlock_and_lock_keep_where_the_pieces_page_was_opened_from(): void
    {
        $this->signInHolding(self::MANAGER);
        $id = A::id('front');
        $kept = '?'.ListUrl::FIELD.'='.rawurlencode('/admin/places/'.A::id('door'));
        $piece = ['unlock' => ['endsAt' => $this->at('+1 hour'), 'startedAt' => $this->at('-5 minutes'), 'startedBy' => null, 'startedByIntegrationKey' => null], 'unlockedUntil' => $this->at('+1 hour'), 'settings' => new \stdClass]
            + $this->piece('front', 'Front reader', ['type' => 'area', 'id' => A::id('door'), 'etag' => '"r1"', 'name' => 'Front door']);
        $this->api->fallback('GET', '/api/v1/hardware/'.$id, 200, $piece);
        $this->api->fallback('GET', '/api/v1/tools', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/areas', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/settings/'.ShowHardware::BUILDING_NETWORK, 200, ['key' => ShowHardware::BUILDING_NETWORK, 'etag' => '"r1"', 'secret' => false, 'isSet' => true, 'type' => 'structured', 'group' => 'sysSettings', 'pluginCapability' => null, 'transportSetting' => null, 'itemType' => null, 'keyed' => false, 'value' => ['192.0.2.0/24'], 'updatedAt' => null, 'default' => []]);
        $this->api->respond('POST', '/api/v1/hardware/'.$id.'/unlock', 200, $piece);
        $this->api->respond('POST', '/api/v1/hardware/'.$id.'/lock', 200, ['unlockedFor' => null, 'unlockedUntil' => null] + $this->piece('front', 'Front reader'));

        $page = (string) $this->get('/admin/hardware/'.$id.$kept)->assertOk()->getContent();
        $dialog = '/admin/hardware/unlock?'.http_build_query(['hardwareId' => $id, ListUrl::FIELD => '/admin/places/'.A::id('door')]);
        $this->assertStringContainsString('href="http://localhost'.e($dialog).'"', $page, 'Unlock opens its form carrying where the page was opened from.');
        $this->assertStringContainsString('action="http://localhost/admin/hardware/'.$id.'/unlock'.e($kept).'"', $page, 'Lock carries it.');
        $this->assertStringContainsString('action="http://localhost/admin/hardware/unlock'.e($kept).'"', (string) $this->get($dialog)->assertOk()->getContent(), 'The form passes it on.');

        $this->post('/admin/hardware/unlock'.$kept, ['hardwareId' => $id, 'fixed' => $id, 'hours' => '1', 'minutes' => '0', 'etag' => [$id => $piece['etag']]])->assertRedirect('/admin/hardware/'.$id.$kept);
        $this->delete('/admin/hardware/'.$id.'/unlock'.$kept, ['etag' => $piece['etag']])->assertRedirect('/admin/hardware/'.$id.$kept);
    }

    public function test_without_the_permissions_unlock_and_lock_are_drawn_disabled(): void
    {
        $this->signInHolding(['access.hardware.view', 'access.hardwareRelease.view']);
        $piece = ['unlock' => ['endsAt' => $this->at('+1 hour'), 'startedAt' => $this->at('-5 minutes'), 'startedBy' => null, 'startedByIntegrationKey' => null], 'unlockedUntil' => $this->at('+1 hour')]
            + $this->piece('front', 'Front reader', ['type' => 'area', 'id' => A::id('door'), 'etag' => '"r1"', 'name' => 'Front door']);

        $page = $this->pageOf($piece);

        $this->assertDisabledWith($page, 'unlockHardware', ShowHardware::UNLOCK_NOT_HELD);
        PlaceScreensTest::assertDrawnDisabled($page, 'lockHardware');
    }

    public function test_a_piece_that_cannot_be_unlocked_draws_unlock_disabled_with_why(): void
    {
        $this->signInHolding(self::MANAGER);

        $page = $this->pageOf(['cannotUnlockReason' => 'offline'] + $this->piece('front', 'Front reader', ['type' => 'area', 'id' => A::id('door'), 'etag' => '"r1"', 'name' => 'Front door']));

        $this->assertDisabledWith($page, 'unlockHardware', 'Offline');
        $page->assertDontSee('data-testid="lockHardware"', false);
    }

    /**
     * A piece's page, the piece as readHardware answers it.
     *
     * @param  array<string, mixed>  $piece  The piece.
     * @return TestResponse<Response>
     */
    private function pageOf(array $piece): TestResponse
    {
        $this->api->respond('GET', '/api/v1/hardware/'.$piece['id'], 200, $piece);
        $this->api->fallback('GET', '/api/v1/tools', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/areas', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/settings/'.ShowHardware::BUILDING_NETWORK, 200, ['key' => ShowHardware::BUILDING_NETWORK, 'etag' => '"r1"', 'secret' => false, 'isSet' => true, 'type' => 'structured', 'group' => 'sysSettings', 'pluginCapability' => null, 'transportSetting' => null, 'itemType' => null, 'keyed' => false, 'value' => ['192.0.2.0/24'], 'updatedAt' => null, 'default' => []]);

        return $this->from('http://localhost/admin/hardware/'.$piece['id'])->get('/admin/hardware/'.$piece['id'])->assertOk();
    }

    /**
     * Assert that a control is drawn disabled, with its words as its title.
     *
     * @param  TestResponse<Response>  $page  The page.
     * @param  string  $testid  The control.
     * @param  string  $words  What it says.
     */
    private function assertDisabledWith(TestResponse $page, string $testid, string $words): void
    {
        $control = HTMLDocument::createFromString((string) $page->getContent(), LIBXML_NOERROR)->querySelector('[data-testid="'.$testid.'"]');
        $this->assertNotNull($control, $testid.' is drawn.');
        $this->assertTrue($control->hasAttribute('disabled'), $testid.' is disabled.');
        $this->assertSame($words, $control->getAttribute('title'));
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

    /**
     * A reader as the API answers it, at a place or nowhere.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $name  Its name.
     * @param  ?array<string, string>  $location  Where it is; null for nowhere.
     * @return array<string, mixed>
     */
    private function piece(string $word, string $name, ?array $location = null): array
    {
        return [
            'id' => A::id($word),
            'etag' => '"r20fcd0d208b55b94bdcadd531e3c3dc7"', 'name' => $name, 'createdAt' => $this->at('-1 day'), 'type' => 'reader', 'credentialTypes' => ['badge', 'sessionPass'], 'location' => $location, 'area' => null, 'inService' => true, 'outOfServiceReason' => null, 'state' => 'online',
            'lastSeenAt' => null, 'software' => null, 'release' => null, 'releaseNotTaken' => null, 'faults' => [], 'showing' => null, 'faultsReportedAt' => null,
            'screen' => ['layout' => '', 'values' => new \stdClass, 'url' => null], 'pointedAt' => null, 'session' => null, 'unlockedUntil' => null, 'unlock' => null, 'unlockedFor' => null, 'cannotUnlockReason' => null, 'settings' => new \stdClass, 'webhookSubscription' => null, 'key' => null, 'addedBy' => null,
        ];
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Http\Controllers\Admin\Hardware\HardwareActivity;
use App\Services\Admin\Reauthentications;
use App\Support\Kit\NoPermission;
use Carbon\CarbonImmutable;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * The card Recent activity of a piece of hardware's page (docs/design.md ADM-16, HW-7, ACC-13), with the
 * client faked: for a reader, the last hooks sent to its own subscription and the last entries of the access
 * record from it, five each, each list with its way to the whole list filtered to the piece; each empty; the
 * access record for a person who may not read it and for one who must confirm it is them first; and no card
 * and no reads for a type that does not ask the access check.
 */
final class HardwareActivityCardTest extends AdminScreenTestCase
{
    /** The piece's page. */
    private const string PAGE = 'http://localhost/admin/hardware/frontxxxxxxxxxxxxxxxxx';

    /** The piece's own subscription. */
    private const string SUBSCRIPTION = 'subsxxxxxxxxxxxxxxxxxx';

    /** Everything a person who reads the card holds. */
    private const array READER = ['access.hardware.view', 'access.accessRecord.view', 'system.webhookDelivery.view'];

    public function test_both_lists_are_drawn_newest_first_five_each_with_their_way_to_the_whole_list(): void
    {
        $this->signInHolding(self::READER);
        $this->api->respond('GET', '/api/v1/hardware/'.A::id('front'), 200, self::piece());
        $this->api->respond('GET', '/api/v1/webhookDeliveries', 200, A::list([self::delivery('one', 'delivered', 200), self::delivery('two', 'failed', 500)]));
        $this->api->respond('GET', '/api/v1/accessRecords', 200, A::list([self::record('one', true, null), self::record('two', false, 'certificationMissing')]));

        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();

        $this->assertSame(['webhookSubscriptionId' => self::SUBSCRIPTION, 'limit' => (string) HardwareActivity::LINES], $this->api->callsTo('GET', '/api/v1/webhookDeliveries')[0]['query']);
        $this->assertSame(['hardwareId' => A::id('front'), 'limit' => (string) HardwareActivity::LINES], $this->api->callsTo('GET', '/api/v1/accessRecords')[0]['query']);
        $this->assertSame(2, substr_count($html, 'data-testid="hooksLine"'));
        $this->assertSame(1, substr_count($html, 'data-testid="hooksLineStatus"'), 'Only the delivery not delivered says its status.');
        $this->assertStringContainsString('Server error (500)', $html);
        $this->assertSame(2, substr_count($html, 'data-testid="recordsLine"'));
        $this->assertStringContainsString('Certification missing', $html);
        $this->assertStringContainsString('Sample Member', $html);
        $this->assertStringContainsString('href="http://localhost/admin/webhookDeliveries?webhookSubscriptionId='.self::SUBSCRIPTION.'"', $html);
        $this->assertStringContainsString('href="http://localhost/admin/accessRecords?hardwareId='.A::id('front').'"', $html);
    }

    public function test_the_at_a_glance_column_leads_with_whether_it_is_in_service_and_when_it_was_seen_each_line_a_link_to_its_tab(): void
    {
        $piece = [
            'state' => 'offline', 'inService' => false, 'outOfServiceReason' => 'Latch replaced', 'lastSeenAt' => self::at('-3 hours'),
            'location' => ['type' => 'area', 'id' => A::id('wood'), 'etag' => '"r11f6443dd60a5f9d39b4101c1013c907"', 'name' => 'Wood shop'],
            'software' => ['name' => 'reader', 'version' => '0.4.0'], 'releaseNotTaken' => ['version' => '0.5.0', 'orderedAt' => self::at('-2 days'), 'fault' => null],
            'faults' => [['code' => 'latchStuck', 'part' => 'latch', 'text' => 'Latch stuck']], 'showing' => null, 'faultsReportedAt' => self::at('-1 hour'),
            'addedBy' => ['id' => A::id('admin'), 'etag' => '"r059a5252f6c78a5eaf10c09f9f11ab7f"', 'name' => 'Sample Admin'],
        ] + self::piece();
        $this->api->fallback('GET', '/api/v1/hardware/'.A::id('front'), 200, $piece);
        $this->api->fallback('GET', '/api/v1/webhookDeliveries', 200, A::list([]));
        $this->signInHolding(self::READER);
        $this->api->respond('GET', '/api/v1/accessRecords', 200, A::list([self::record('one', true, null), self::record('two', false, 'certificationMissing')]));

        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();

        $this->assertStringContainsString('data-testid="recordAsideLead"', $html, 'Both cards stand in the lead, above the section on a phone.');
        $this->assertMatchesRegularExpression('#data-testid="glanceStatus">Out of service</span>\s*<p class="text-danger[^"]*" data-testid="glanceOutOfService">Latch replaced</p>\s*<p class="mh-record-aside__figure text-warning" data-testid="glanceFigure">Seen 3 hours ago</p>\s*<p class="text-secondary mb-0" data-testid="glanceUnder">Wood shop</p>#', InPlace::part($html, 'hardwareGlance'), 'Seen long ago is drawn in the warning tone while the server counts it offline.');
        $summary = InPlace::part($html, 'hardwareGlanceSummary');
        preg_match_all('#<dt>([^<]+)</dt>#', $summary, $terms);
        $this->assertSame(['Type', 'Reads', 'Release', 'Faults', 'Unlocked', 'Last scan', 'Added'], $terms[1]);
        foreach (['glanceType' => 'Reader', 'glanceReads' => 'Badge', 'glanceRelease' => 'reader 0.4.0', 'glanceFaults' => '1 fault', 'glanceUnlocked' => 'No'] as $testid => $words) {
            $this->assertStringContainsString('data-testid="'.$testid.'"><a href="#hardwareDetailsSection">'.$words.'</a>', $summary, $testid.' links to the Details tab.');
        }
        $this->assertStringContainsString('data-testid="glanceReleaseNotTaken">0.5.0 not taken</span>', $summary);
        $this->assertMatchesRegularExpression('#data-testid="glanceLastScan">.*?</a> ·\s*<span class="badge[^"]*">Allowed</span>#s', $summary, 'The last scan is the newest line the access record read.');
        $this->assertStringContainsString('Sample Admin', $summary);
    }

    public function test_each_list_empty_says_so(): void
    {
        $this->signInHolding(self::READER);
        $this->api->respond('GET', '/api/v1/hardware/'.A::id('front'), 200, self::piece());
        $this->api->respond('GET', '/api/v1/webhookDeliveries', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/accessRecords', 200, A::list([]));

        $this->get(self::PAGE)->assertOk()->assertSee('No hooks sent yet.')->assertSee('No scans yet.');
    }

    public function test_the_access_record_for_a_person_who_may_not_read_it_says_so_reads_nothing_and_its_button_is_disabled(): void
    {
        $this->signInHolding(['access.hardware.view', 'system.webhookDelivery.view']);
        $this->api->respond('GET', '/api/v1/hardware/'.A::id('front'), 200, self::piece());
        $this->api->respond('GET', '/api/v1/webhookDeliveries', 200, A::list([]));

        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();

        $this->assertStringContainsString('data-testid="recordsNoPermission"', $html);
        $this->assertStringContainsString(NoPermission::WORDS, $html);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/accessRecords'), 'Nothing is read.');
        $this->assertStringNotContainsString('Last scan', InPlace::part($html, 'hardwareGlanceSummary'), 'The At a glance column leaves out the last scan.');
        $this->assertMatchesRegularExpression('#data-testid="recordsAll"[^>]*disabled|disabled[^>]*data-testid="recordsAll"#', $html);
    }

    public function test_the_access_record_waits_for_the_person_to_confirm_it_is_them_and_asks_only_when_they_press(): void
    {
        $this->signInHolding(self::READER);
        $this->api->fallback('GET', '/api/v1/hardware/'.A::id('front'), 200, self::piece());
        $this->api->fallback('GET', '/api/v1/webhookDeliveries', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/accessRecords', 403, A::refusal('reauthenticationNeeded', 'Prove it is you first.'));
        $this->api->respond('POST', '/api/v1/frontendReauthentications', 200, A::begunReauthentication());

        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();

        $this->assertStringContainsString('data-testid="recordsConfirmFirst"', $html);
        $this->assertStringContainsString('These are shown once you confirm it is you.', $html);
        $this->assertCount(0, $this->api->callsTo('POST', '/api/v1/frontendReauthentications'), 'Opening the page asks no dialog.');

        $this->get(self::PAGE.'?'.HardwareActivity::CONFIRM.'=1')->assertOk()->assertSee('data-testid="confirmDialog"', false);
        $begun = $this->api->callsTo('POST', '/api/v1/frontendReauthentications');
        $this->assertCount(1, $begun);
        $this->assertSame(['operationId' => HardwareActivity::ACCESS_RECORD, 'pathParameters' => []], $begun[0]['body']);
        $this->assertIsArray(session(Reauthentications::DIALOG_KEY));
    }

    public function test_a_type_that_does_not_ask_the_access_check_draws_no_card_and_reads_nothing(): void
    {
        $this->signInHolding(self::READER);
        $this->api->respond('GET', '/api/v1/hardware/'.A::id('front'), 200, ['type' => 'wallDisplay', 'credentialTypes' => [], 'screen' => ['layout' => '', 'values' => new \stdClass, 'url' => null]] + self::piece());

        $this->get(self::PAGE)->assertOk()->assertDontSee('data-testid="hardwareActivity"', false);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/accessRecords'));
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/webhookDeliveries'));
    }

    /**
     * A reader with its own subscription, as readHardware answers it.
     *
     * @return array<string, mixed>
     */
    private static function piece(): array
    {
        return [
            'id' => A::id('front'), 'etag' => '"r20fcd0d208b55b94bdcadd531e3c3dc7"', 'name' => 'Front door', 'createdAt' => self::at('-1 day'), 'type' => 'reader', 'credentialTypes' => ['badge'],
            'location' => null, 'area' => null, 'inService' => true, 'outOfServiceReason' => null, 'state' => 'online', 'lastSeenAt' => null, 'software' => null, 'release' => null, 'releaseNotTaken' => null, 'faults' => [], 'showing' => null, 'faultsReportedAt' => null,
            'screen' => ['layout' => '', 'values' => new \stdClass, 'url' => null], 'pointedAt' => null, 'session' => null, 'unlockedUntil' => null, 'unlock' => null, 'unlockedFor' => null, 'cannotUnlockReason' => null, 'settings' => new \stdClass,
            'webhookSubscription' => ['id' => self::SUBSCRIPTION, 'etag' => '"r0a1b2c3d4e5f60718293a4b5c6d7e8f9"', 'address' => 'http://192.0.2.20:8437/hook', 'lastDeliveredAt' => null], 'key' => null, 'addedBy' => null,
        ];
    }

    /**
     * A delivery to the piece's subscription, as listWebhookDeliveries answers it.
     *
     * @param  string  $word  What its id is made from.
     * @param  string  $state  Where it stands.
     * @param  int  $status  The status the piece last answered with.
     * @return array<string, mixed>
     */
    private static function delivery(string $word, string $state, int $status): array
    {
        return [
            'id' => A::id($word), 'etag' => '"r90017b3c3ad9c5dac932109d7826de51"', 'webhookSubscriptionId' => self::SUBSCRIPTION, 'hookId' => A::id('hook'.$word), 'hookName' => 'hardware.changed',
            'state' => $state, 'attempts' => 1, 'lastAttemptAt' => self::at('-1 hour'), 'nextAttemptAt' => null, 'lastStatus' => $status,
        ];
    }

    /**
     * An entry of the access record from the piece, as listAccessRecords answers it.
     *
     * @param  string  $word  What its id is made from.
     * @param  bool  $allowed  Whether the check allowed.
     * @param  ?string  $reason  Why it refused.
     * @return array<string, mixed>
     */
    private static function record(string $word, bool $allowed, ?string $reason): array
    {
        return [
            'id' => A::id($word), 'etag' => '"r0bd6f71fd676b9ac112fd94eaade2c60"', 'checkedAt' => self::at('-2 hours'), 'action' => 'start', 'allowed' => $allowed, 'reason' => $reason, 'agreementsNotAsked' => false, 'credentialType' => 'badge',
            'person' => ['id' => A::id('member'), 'etag' => '"r059a5252f6c78a5eaf10c09f9f11ab7f"', 'name' => 'Sample Member'], 'tool' => null, 'area' => null,
            'hardware' => ['id' => A::id('front'), 'etag' => '"r370221b508d4146b22ae1f75d8ec773b"', 'name' => 'Front door'],
            'eventRegistrationId' => null, 'ruleRefusal' => null, 'event' => null, 'unlockedUntil' => null, 'unlockedBy' => null, 'unlockedByIntegrationKey' => null,
        ];
    }

    /**
     * A moment as the API writes it, some time from now.
     *
     * @param  string  $relative  How far from now, as PHP reads it (`-2 hours`).
     */
    private static function at(string $relative): string
    {
        return CarbonImmutable::now('UTC')->modify($relative)->format('Y-m-d\\TH:i:s\\Z');
    }
}

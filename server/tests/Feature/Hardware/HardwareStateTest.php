<?php

declare(strict_types=1);

namespace Tests\Feature\Hardware;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\HardwareType;
use App\Enums\Catalogue\Level;
use App\Services\IntegrationKeys\KeyHealth;
use Carbon\CarbonImmutable;

/**
 * Where a piece of hardware stands, and when it was last seen (docs/design.md D38, HW-3, R589): each of
 * the five states under a held clock, offline once its key's own pace and ten seconds pass unseen, in its
 * read and in the list's filter alike, never offline where its key has no pace, hardware that reads itself
 * read online however long it was silent, and a key's calls stamped at most once every ten seconds.
 */
final class HardwareStateTest extends HardwareTestCase
{
    public function test_each_of_the_five_states_under_a_held_clock(): void
    {
        $this->travelTo(CarbonImmutable::now()->startOfSecond());
        $admin = $this->admin([Area::System->value => Level::Manage, Area::Access->value => Level::Manage]);
        $notSetUp = $this->addReader($admin['headers']);
        $reader = $this->reader($admin['headers']);
        $revoked = $this->addReader($admin['headers']);
        $revokedKey = (string) $this->setUpWithKey($admin['headers'], $revoked['id'])->assertStatus(201)->json('integrationKey.id');
        $retired = $this->reader($admin['headers']);
        $this->callOperationFromRead('DELETE', '/api/v1/integrationKeys/'.$revokedKey, headers: $admin['headers'])->assertStatus(200);
        $this->callOperationFromRead('DELETE', '/api/v1/hardware/'.$retired['id'], headers: $admin['headers'])->assertStatus(200);
        $state = fn (string $id): string => (string) $this->callOperation('GET', '/api/v1/hardware/'.$id, headers: $admin['headers'])->assertStatus(200)->json('state');

        $this->assertSame('notSetUp', $state($notSetUp['id']));
        $this->assertSame('revoked', $state($revoked['id']));
        $this->assertSame('retired', $state($retired['id']));
        $this->assertSame('online', $state($reader['id']), 'Made and never seen, within its pace.');
        $this->travel(30 + KeyHealth::STAMP_EVERY_SECONDS)->seconds();
        $this->assertSame('online', $state($reader['id']), 'Its pace and ten seconds, and not longer.');
        $this->travel(1)->seconds();
        $this->assertSame('offline', $state($reader['id']));
        $this->assertSame('notSetUp', $state($notSetUp['id']), 'Only a piece with a working key goes offline.');
        $this->assertSame('revoked', $state($revoked['id']));
        $this->assertSame('retired', $state($retired['id']));
        $this->current($reader['key'])->assertStatus(200);
        $this->assertSame('online', $state($reader['id']), 'Seen again, it is online.');
    }

    public function test_a_piece_is_offline_by_its_keys_own_pace_and_never_where_its_key_has_none(): void
    {
        $this->travelTo(CarbonImmutable::now()->startOfSecond());
        $admin = $this->admin([Area::System->value => Level::Manage, Area::Access->value => Level::Manage]);
        $quick = $this->addReader($admin['headers']);
        $this->setUpWithKey($admin['headers'], $quick['id'], HardwareType::Reader, ['heartbeatIntervalSeconds' => 60])->assertStatus(201)->assertJsonPath('integrationKey.heartbeatIntervalSeconds', 60);
        $unpaced = $this->addReader($admin['headers']);
        $this->setUpWithKey($admin['headers'], $unpaced['id'], HardwareType::Reader, ['heartbeatIntervalSeconds' => null])->assertStatus(201);
        $state = fn (string $id): string => (string) $this->callOperation('GET', '/api/v1/hardware/'.$id, headers: $admin['headers'])->assertStatus(200)->json('state');
        $offline = function () use ($admin): array {
            $ids = [];
            $cursor = null;
            do {
                $page = $this->callOperation('GET', '/api/v1/hardware?state=offline&limit=100'.($cursor === null ? '' : '&cursor='.urlencode($cursor)), headers: $admin['headers'])->assertStatus(200);
                foreach ((array) $page->json('items') as $item) {
                    $ids[] = (string) $item['id'];
                }
                $cursor = $page->json('nextCursor');
            } while (is_string($cursor));

            return $ids;
        };

        $this->travel(60 + KeyHealth::STAMP_EVERY_SECONDS)->seconds();
        $this->assertSame(['online', 'online'], [$state($quick['id']), $state($unpaced['id'])], 'Its own pace and ten seconds, and not longer.');
        $this->travel(1)->seconds();
        $this->assertSame('offline', $state($quick['id']));
        $this->travel(1)->hours();
        $this->assertSame('online', $state($unpaced['id']), 'A key with no pace is never offline.');
        $listed = $offline();
        $this->assertContains($quick['id'], $listed, 'The list\'s filter reads the key\'s own pace.');
        $this->assertNotContains($unpaced['id'], $listed);
    }

    public function test_hardware_silent_for_an_hour_reads_itself_online(): void
    {
        $admin = $this->manager();
        $reader = $this->reader($admin['headers']);
        $this->current($reader['key'])->assertStatus(200);
        $this->travel(1)->hours();
        $this->callOperation('GET', '/api/v1/hardware/'.$reader['id'], headers: $this->manager()['headers'])->assertJsonPath('state', 'offline');

        $read = $this->current($reader['key'])->assertStatus(200);

        $read->assertJsonPath('hardware.state', 'online')->assertJsonPath('heartbeatIntervalSeconds', 30);
        $this->assertSame(CarbonImmutable::now()->getTimestamp(), CarbonImmutable::parse((string) $read->json('hardware.lastSeenAt'))->getTimestamp(), 'Its call is stamped first.');
    }

    public function test_calls_nine_seconds_apart_make_one_stamp_and_ten_apart_two(): void
    {
        $this->travelTo(CarbonImmutable::now()->startOfSecond());
        $admin = $this->manager();
        $reader = $this->reader($admin['headers']);
        $first = (string) $this->current($reader['key'])->assertStatus(200)->json('hardware.lastSeenAt');

        $this->travel(9)->seconds();
        $nine = (string) $this->current($reader['key'])->assertStatus(200)->json('hardware.lastSeenAt');
        $this->travel(1)->seconds();
        $ten = (string) $this->current($reader['key'])->assertStatus(200)->json('hardware.lastSeenAt');

        $this->assertSame($first, $nine, 'Nine seconds on, the first stamp stands.');
        $this->assertNotSame($first, $ten);
        $this->assertSame(10, CarbonImmutable::parse($ten)->getTimestamp() - CarbonImmutable::parse($first)->getTimestamp(), 'Ten seconds on, a second stamp.');
    }
}

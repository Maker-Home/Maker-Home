<?php

declare(strict_types=1);

namespace Tests\Feature\Announcements;

use App\Enums\Catalogue\Permission;
use Illuminate\Support\Facades\DB;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * The announcements' five operations (docs/design.md MSG-12, API-26, SEC-10): what a visitor, a person signed
 * in and a blast reader are each given by the read and the list, the permission, the reauthentication and the
 * version tag the writes ask, a holder limited to one list refused, and a key posting as an admin does.
 */
final class AnnouncementOperationsTest extends AnnouncementsTestCase
{
    public function test_a_post_is_answered_as_declared_and_a_change_and_a_retire_take_its_tag_and_answer_the_new_one(): void
    {
        [$admin, $as] = $this->signedIn(self::ADMIN);

        $posted = $this->announce($as, ['body' => "# Notice\n\n- *one* [link](https://example.org)", 'onWebsite' => true])->assertStatus(201);

        $this->assertSame(['id', 'etag', 'title', 'body', 'status', 'onWebsite', 'postedAt', 'postedBy', 'blastId', 'retiredAt'], array_keys((array) $posted->json()));
        $posted->assertJsonPath('body', "# Notice\n\n- *one* [link](https://example.org)")->assertJsonPath('status', 'current')->assertJsonPath('onWebsite', true)
            ->assertJsonPath('postedBy.id', $admin->public_id)->assertJsonPath('blastId', null)->assertJsonPath('retiredAt', null);
        $this->assertSame('no-store', $posted->headers->get('Cache-Control'));
        $path = '/api/v1/announcements/'.$posted->json('id');

        $this->callOperation('PATCH', $path, ['title' => 'Notice changed'], $as)->assertStatus(428);
        $this->callOperation('PATCH', $path, ['title' => 'Notice changed'], [...$as, 'If-Match' => (string) $posted->json('etag')])->assertStatus(200)
            ->assertJsonPath('title', 'Notice changed')->assertJsonPath('body', "# Notice\n\n- *one* [link](https://example.org)");
        $this->callOperation('PATCH', $path, ['body' => 'Older words.'], [...$as, 'If-Match' => (string) $posted->json('etag')])->assertStatus(412)->assertJsonPath('error.code', 'changedSinceRead');
        $this->callOperationFromRead('PATCH', $path, ['onWebsite' => false], $as)->assertStatus(400);
        $retired = $this->callOperationFromRead('DELETE', $path, headers: $as)->assertStatus(200)->assertJsonPath('title', 'Notice changed');
        $this->assertNotNull($retired->json('retiredAt'));
        $retired->assertJsonPath('status', 'retired');
        $this->assertNotNull($this->announcement((string) $posted->json('id'))->retired_at, 'Retired, it stays on record.');
    }

    public function test_a_visitor_reads_the_current_ones_on_the_website_a_person_signed_in_every_current_one_and_a_blast_reader_every_one(): void
    {
        [, $admin] = $this->signedIn(self::ADMIN);
        [, $member] = $this->signedIn();
        $website = (string) $this->announce($admin, ['onWebsite' => true])->assertStatus(201)->json('id');
        $homes = (string) $this->announce($admin)->assertStatus(201)->json('id');
        $retired = (string) $this->announce($admin, ['onWebsite' => true])->assertStatus(201)->json('id');
        $this->callOperationFromRead('DELETE', '/api/v1/announcements/'.$retired, headers: $admin)->assertStatus(200);

        $this->callOperation('GET', '/api/v1/announcements/'.$website)->assertStatus(200)->assertJsonMissingPath('postedBy')->assertJsonMissingPath('blastId')->assertJsonMissingPath('retiredAt');
        $this->callOperation('GET', '/api/v1/announcements/'.$homes)->assertStatus(404);
        $this->callOperation('GET', '/api/v1/announcements/'.$retired)->assertStatus(404);
        $this->callOperation('GET', '/api/v1/announcements/'.$homes, headers: $member)->assertStatus(200)->assertJsonMissingPath('postedBy');
        $this->callOperation('GET', '/api/v1/announcements/'.$retired, headers: $member)->assertStatus(404);
        $this->callOperation('GET', '/api/v1/announcements/'.$retired, headers: $admin)->assertStatus(200)->assertJsonPath('blastId', null);
        $this->callOperation('GET', '/api/v1/announcements/'.$this->unknownId()->value, headers: $admin)->assertStatus(404);

        $listed = fn (array $headers, string $query = ''): array => array_column((array) $this->callOperation('GET', '/api/v1/announcements?limit=200'.$query, headers: $headers)->assertStatus(200)->json('items'), 'id');
        $visitor = $listed([]);
        $this->assertContains($website, $visitor);
        $this->assertNotContains($homes, $visitor);
        $this->assertNotContains($retired, $visitor);
        $this->assertLessThan(array_search($website, $listed($member), true), array_search($homes, $listed($member), true), 'The newest first.');
        $this->assertNotContains($retired, $listed($member));
        $this->assertContains($retired, $listed($admin));
        $this->assertSame([$retired], array_values(array_intersect($listed($admin, '&status=retired'), [$website, $homes, $retired])));
        $this->callOperation('GET', '/api/v1/announcements?status=retired', headers: $member)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $current = $listed($member, '&status=current');
        $this->assertContains($homes, $current, 'The current ones are anyone\'s to ask for.');
        $this->assertNotContains($retired, $listed($admin, '&status=current'));
    }

    public function test_each_write_needs_the_permission_to_send_to_every_list_and_posting_a_recent_reauthentication(): void
    {
        [, $admin] = $this->signedIn(self::ADMIN);
        [, $viewer] = $this->signedIn([Permission::MessagesBlastView]);
        [, $limited] = $this->limitedSender($this->lists->subscribed());
        $before = DB::table('announcements')->count();
        $path = '/api/v1/announcements/'.$this->announce($admin)->assertStatus(201)->json('id');

        $this->announce([])->assertStatus(401);
        $this->announce($viewer)->assertStatus(403)->assertJsonPath('error.permission', 'messages.blast.send');
        $this->announce($limited)->assertStatus(403)->assertJsonPath('error.permission', 'messages.blast.send');
        $this->callOperationFromRead('PATCH', $path, ['title' => 'Notice changed'], $viewer)->assertStatus(403);
        $this->callOperationFromRead('DELETE', $path, headers: $limited)->assertStatus(404);
        $this->reauthentications->given = false;
        $this->announce($admin)->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->reauthentications->given = true;
        $this->assertSame($before + 1, DB::table('announcements')->count(), 'Only the admin\'s first post was made.');
        $this->assertNull($this->announcement(basename($path))->retired_at);
    }

    public function test_a_key_posts_as_an_admin_does_and_the_announcement_and_its_blast_name_the_key(): void
    {
        $made = KeysAlone::make($this->app, $this->people, self::ADMIN);
        $this->listing('sample-news');

        $posted = $this->announce(KeysAlone::headers($made), ['sharedPlaces' => [$this->placeAt('sample-news')]])->assertStatus(201);

        $announcement = $this->announcement((string) $posted->json('id'));
        $this->assertSame([null, $made->key->id], [$announcement->posted_by_person_id, $announcement->posted_by_integration_key_id]);
        $blast = $this->blastOf($announcement->public_id);
        $this->assertSame([null, $made->key->id], [$blast->made_by_person_id, $blast->made_by_integration_key_id]);
        $this->assertSame([null, $made->key->id], [$blast->ordered_by_person_id, $blast->ordered_by_integration_key_id]);
        [, $seeing] = $this->signedIn([...self::ADMIN, Permission::SystemIntegrationKeyView]);
        $this->callOperation('GET', '/api/v1/announcements/'.$announcement->public_id, headers: $seeing)->assertStatus(200)
            ->assertJsonPath('postedByIntegrationKeyId', $made->key->public_id)->assertJsonPath('postedBy', null)->assertJsonPath('blastId', $blast->public_id);
    }
}

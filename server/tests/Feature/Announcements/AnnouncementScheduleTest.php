<?php

declare(strict_types=1);

namespace Tests\Feature\Announcements;

use App\Contracts\PermissionAnswer;
use App\Enums\Blasts\BlastStatus;
use App\Models\Blasts\Blast;
use App\Support\Announcements\AnnouncementText;
use App\Support\System\SystemSettings;
use Illuminate\Support\Facades\DB;
use Tests\Support\Announcements\LapsingPermissionAnswer;

/**
 * An announcement's blast is sent at its start, and a change while it is scheduled is carried into the blast
 * not yet sent (docs/design.md MSG-12, MSG-4): a start to come orders the blast at it, and the send waits for
 * it; a change of title, body or start writes the blast again and orders it again at the start, by the
 * changer, who must still be allowed it; a refusal of any step leaves the announcement and the blast as they
 * were; a start that passed, or of one already current, is not changed; an ended one is changed no more; a
 * retire before the send started, even past the start, sets the blast back to a draft, and an edit then goes
 * out with the new words; a send that comes due after its announcement ended, by its end, is not started,
 * and a retire then cancels it; and a blast whose send started is never canceled by a change or a retire.
 */
final class AnnouncementScheduleTest extends AnnouncementsTestCase
{
    public function test_a_post_with_a_start_to_come_orders_its_blast_at_the_start_and_it_is_sent_then(): void
    {
        $this->knownMember();
        [, $as] = $this->signedIn(self::ADMIN);
        $startsAt = $this->now()->addDays(2);

        $posted = $this->announce($as, ['channels' => ['email'], 'startsAt' => $this->moment($startsAt)])->assertStatus(201)->assertJsonPath('status', 'scheduled');

        $blast = $this->blastOf((string) $posted->json('id'));
        $this->assertSame(BlastStatus::Scheduled, $blast->status());
        $this->assertSame($startsAt->format('Uu'), $blast->send_at?->format('Uu'), 'The send is ordered at the start.');
        $this->tick();
        $this->assertNull($blast->refresh()->started_at, 'Nothing is sent before the start.');
        $this->travelTo($startsAt->subSecond());
        $this->tick();
        $this->assertNull($blast->refresh()->started_at, 'Nothing is sent a second before it.');
        $this->travelTo($startsAt);
        $this->tick();
        $this->assertNotNull($blast->refresh()->started_at, 'It is sent at the start.');
        $this->assertTrue(DB::table('blast_recipients')->where('blast_id', $blast->id)->exists());
    }

    public function test_a_change_while_scheduled_writes_the_blast_again_and_orders_it_at_the_new_start_by_the_changer(): void
    {
        [, $poster] = $this->signedIn(self::ADMIN);
        [$changer, $as] = $this->signedIn(self::ADMIN);
        $id = (string) $this->announce($poster, ['channels' => ['email', 'text'], 'startsAt' => $this->moment($this->now()->addDays(2))])->assertStatus(201)->json('id');
        $startsAt = $this->now()->addDays(3);

        $this->callOperationFromRead('PATCH', '/api/v1/announcements/'.$id, ['title' => 'Notice moved', 'body' => 'Open later.', 'startsAt' => $this->moment($startsAt)], $as)
            ->assertStatus(200)->assertJsonPath('status', 'scheduled')->assertJsonPath('title', 'Notice moved');

        $blast = $this->blastOf($id);
        $this->assertSame(BlastStatus::Scheduled, $blast->status());
        $this->assertSame($startsAt->format('Uu'), $blast->send_at?->format('Uu'), 'The send is ordered at the new start.');
        $this->assertSame(['Notice moved', 'Notice moved', 'Open later.', "Notice moved\n\nOpen later."], [$blast->name, $blast->subject, $blast->body, $blast->short_body]);
        $this->assertSame([$changer->id, null], [$blast->ordered_by_person_id, $blast->ordered_by_integration_key_id], 'The changer ordered it.');
        $this->assertSame($startsAt->format('Uu'), $this->announcement($id)->starts_at->format('Uu'));
    }

    public function test_a_changer_no_longer_allowed_to_send_to_every_list_is_refused_and_nothing_changes(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);
        [, $limited] = $this->limitedSender($this->lists->subscribed());
        $id = (string) $this->announce($as, ['channels' => ['email'], 'startsAt' => $this->moment($this->now()->addDays(2))])->assertStatus(201)->json('id');
        $path = '/api/v1/announcements/'.$id;
        $this->callOperationFromRead('PATCH', $path, ['title' => 'Notice changed'], $limited)->assertStatus(404);
        $permissions = new LapsingPermissionAnswer($this->app->make(PermissionAnswer::class));
        $this->app->instance(PermissionAnswer::class, $permissions);
        // A change that leaves the blast alone is asked the permission by the layer alone: count how often.
        $this->callOperationFromRead('PATCH', $path, ['websiteVisibility' => 'everyone'], $as)->assertStatus(200);
        $byTheLayer = $permissions->asked;
        $before = $this->state($id);

        // The permission lapses between the layer's asking and the change's own asking of the blast locked.
        $permissions->asked = 0;
        $permissions->lapsesAfter = $byTheLayer;
        $this->callOperationFromRead('PATCH', $path, ['title' => 'Notice changed', 'startsAt' => $this->moment($this->now()->addDays(3))], $as)
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');

        $this->assertSame($before, $this->state($id), 'The announcement and its blast are as they were.');
    }

    public function test_a_retire_after_the_start_before_the_send_ran_sends_nothing(): void
    {
        $this->knownMember();
        [, $as] = $this->signedIn(self::ADMIN);
        $startsAt = $this->now()->addMinutes(10);
        $id = (string) $this->announce($as, ['channels' => ['email'], 'startsAt' => $this->moment($startsAt)])->assertStatus(201)->json('id');
        $this->travelTo($startsAt->addSeconds(5));

        $this->callOperationFromRead('DELETE', '/api/v1/announcements/'.$id, headers: $as)->assertStatus(200)->assertJsonPath('status', 'ended');

        $blast = $this->blastOf($id);
        $this->assertSame(BlastStatus::Draft, $blast->status(), 'The send that had not started is canceled.');
        $this->tick();
        $this->assertNull($blast->refresh()->started_at, 'Nothing is sent.');
    }

    public function test_a_send_due_after_its_announcement_ended_is_not_started_and_one_due_before_its_end_is(): void
    {
        $this->knownMember();
        [, $as] = $this->signedIn(self::ADMIN);
        $startsAt = $this->now()->addMinutes(10);
        $ended = (string) $this->announce($as, ['channels' => ['email'], 'startsAt' => $this->moment($startsAt), 'endsAt' => $this->moment($startsAt->addMinutes(5))])->assertStatus(201)->json('id');
        $current = (string) $this->announce($as, ['channels' => ['email'], 'startsAt' => $this->moment($startsAt)])->assertStatus(201)->json('id');
        $this->travelTo($startsAt->addMinutes(6));

        $this->tick();

        $blast = $this->blastOf($ended);
        $this->assertSame(BlastStatus::Draft, $blast->status(), 'The send of the ended one is set back to a draft.');
        $this->assertFalse(DB::table('blast_recipients')->where('blast_id', $blast->id)->exists(), 'Nothing of it is sent.');
        $this->assertSame(BlastStatus::Sending, $this->blastOf($current)->status(), 'The one not ended is sent in the same run.');
    }

    public function test_a_retire_of_one_ended_by_its_end_cancels_its_waiting_send(): void
    {
        $this->knownMember();
        [, $as] = $this->signedIn(self::ADMIN);
        $startsAt = $this->now()->addMinutes(10);
        $id = (string) $this->announce($as, ['channels' => ['email'], 'startsAt' => $this->moment($startsAt), 'endsAt' => $this->moment($startsAt->addMinutes(5))])->assertStatus(201)->json('id');
        $this->travelTo($startsAt->addMinutes(6));

        $this->callOperationFromRead('DELETE', '/api/v1/announcements/'.$id, headers: $as)->assertStatus(200)->assertJsonPath('status', 'ended');

        $this->assertSame(BlastStatus::Draft, $this->blastOf($id)->status(), 'The send that had not started is canceled.');
        $this->assertNull($this->announcement($id)->retired_at, 'It ended by its end, and is answered as it is.');
    }

    public function test_an_edit_after_the_start_before_the_send_ran_goes_out_with_the_new_words(): void
    {
        $this->knownMember();
        [, $as] = $this->signedIn(self::ADMIN);
        $startsAt = $this->now()->addMinutes(10);
        $id = (string) $this->announce($as, ['title' => 'Notice first', 'channels' => ['email'], 'startsAt' => $this->moment($startsAt)])->assertStatus(201)->json('id');
        $this->travelTo($startsAt->addSeconds(5));

        $this->callOperationFromRead('PATCH', '/api/v1/announcements/'.$id, ['title' => 'Notice changed'], $as)->assertStatus(200)->assertJsonPath('status', 'current');

        $blast = $this->blastOf($id);
        $this->assertSame([BlastStatus::Scheduled, 'Notice changed', $this->now()->format('Uu')], [$blast->status(), $blast->subject, $blast->send_at?->format('Uu')], 'Ordered again now, the start having come.');
        $this->tick();
        $this->assertNotNull($blast->refresh()->started_at);
        $this->assertSame('Notice changed', $blast->subject);
    }

    public function test_an_end_moved_into_the_past_a_start_moved_past_the_end_and_a_body_too_long_for_a_text_are_refused(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);
        $id = (string) $this->announce($as, ['channels' => ['text'], 'startsAt' => $this->moment($this->now()->addDays(2))])->assertStatus(201)->json('id');
        $path = '/api/v1/announcements/'.$id;
        $before = $this->state($id);

        $this->callOperationFromRead('PATCH', $path, ['endsAt' => $this->moment($this->now()->subMinute())], $as)
            ->assertStatus(400)->assertJsonPath('error.fields.endsAt', 'The end must be in the future.');
        // Its end is ten days on.
        $this->callOperationFromRead('PATCH', $path, ['startsAt' => $this->moment($this->now()->addDays(11))], $as)
            ->assertStatus(400)->assertJsonPath('error.fields.startsAt', 'The start must come before the end.');
        $this->callOperationFromRead('PATCH', $path, ['body' => str_repeat('a', 1600)], $as)
            ->assertStatus(400)->assertJsonPath('error.fields.body', AnnouncementText::SHORT_TOO_LONG);

        $this->assertSame($before, $this->state($id));
    }

    public function test_a_refusal_of_the_blasts_part_leaves_the_announcement_and_the_blast_as_they_were(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);
        $id = (string) $this->announce($as, ['channels' => ['email'], 'startsAt' => $this->moment($this->now()->addDays(2))])->assertStatus(201)->json('id');
        $before = $this->state($id);
        $this->settings->set(SystemSettings::ORGANIZATION_POSTAL_ADDRESS, '');

        $this->callOperationFromRead('PATCH', '/api/v1/announcements/'.$id, ['title' => 'Notice changed', 'startsAt' => $this->moment($this->now()->addDays(3))], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'settingsNeeded');

        $this->settings->set(SystemSettings::ORGANIZATION_POSTAL_ADDRESS, self::POSTAL);
        $this->assertSame($before, $this->state($id));
    }

    public function test_the_start_of_a_current_one_and_a_start_that_passed_are_refused(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);
        $current = (string) $this->announce($as, ['channels' => ['email']])->assertStatus(201)->json('id');
        $scheduled = (string) $this->announce($as, ['channels' => ['email'], 'startsAt' => $this->moment($this->now()->addDays(2))])->assertStatus(201)->json('id');
        $before = $this->state($scheduled);

        $this->callOperationFromRead('PATCH', '/api/v1/announcements/'.$current, ['startsAt' => $this->moment($this->now()->addDay())], $as)
            ->assertStatus(400)->assertJsonPath('error.fields.startsAt', 'The start has passed, so it can\'t be changed.');
        $this->callOperationFromRead('PATCH', '/api/v1/announcements/'.$scheduled, ['startsAt' => $this->moment($this->now()->subMinute())], $as)
            ->assertStatus(400)->assertJsonPath('error.fields.startsAt', 'The start has passed.');
        $this->announce($as, ['startsAt' => $this->moment($this->now()->subMinute())])->assertStatus(400)->assertJsonPath('error.fields.startsAt', 'The start has passed.');

        $this->assertSame($before, $this->state($scheduled));
    }

    public function test_an_ended_one_is_refused_and_nothing_is_written(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);
        $id = (string) $this->announce($as)->assertStatus(201)->json('id');
        $this->callOperationFromRead('DELETE', '/api/v1/announcements/'.$id, headers: $as)->assertStatus(200);
        $before = $this->state($id);

        $this->callOperationFromRead('PATCH', '/api/v1/announcements/'.$id, ['title' => 'Notice changed'], $as)
            ->assertStatus(409)->assertJsonPath('error.code', 'announcementEnded')->assertJsonPath('error.message', 'This announcement has ended, so it can\'t be changed.');

        $this->assertSame($before, $this->state($id));
    }

    public function test_a_retire_while_scheduled_sets_the_blast_back_to_a_draft_and_nothing_is_sent_at_the_old_start(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);
        $startsAt = $this->now()->addDays(2);
        $id = (string) $this->announce($as, ['channels' => ['email'], 'startsAt' => $this->moment($startsAt)])->assertStatus(201)->json('id');

        $this->callOperationFromRead('DELETE', '/api/v1/announcements/'.$id, headers: $as)->assertStatus(200)->assertJsonPath('status', 'ended');

        $blast = $this->blastOf($id);
        $this->assertSame(BlastStatus::Draft, $blast->status());
        $this->travelTo($startsAt);
        $this->tick();
        $this->assertNull($blast->refresh()->started_at, 'Nothing is sent at the old start.');
        $this->assertFalse(DB::table('blast_recipients')->where('blast_id', $blast->id)->exists());
    }

    public function test_a_change_and_a_retire_of_one_whose_blast_started_never_cancel_the_send(): void
    {
        $this->knownMember();
        [, $as] = $this->signedIn(self::ADMIN);
        $startsAt = $this->now()->addHour();
        $id = (string) $this->announce($as, ['title' => 'Notice first', 'channels' => ['email'], 'startsAt' => $this->moment($startsAt)])->assertStatus(201)->json('id');
        $this->travelTo($startsAt);
        $this->tick();
        $blast = $this->blastOf($id);
        $this->assertSame(BlastStatus::Sending, $blast->status());

        $this->callOperationFromRead('PATCH', '/api/v1/announcements/'.$id, ['title' => 'Notice changed'], $as)->assertStatus(200)->assertJsonPath('title', 'Notice changed');
        $this->callOperationFromRead('PATCH', '/api/v1/announcements/'.$id, ['startsAt' => $this->moment($startsAt->addHour())], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['startsAt']]]);
        $blast->refresh();
        $this->assertSame([null, 'Notice first'], [$blast->canceled_at, $blast->subject], 'What is being sent stays as it was.');
        $this->callOperationFromRead('DELETE', '/api/v1/announcements/'.$id, headers: $as)->assertStatus(200)->assertJsonPath('status', 'ended');

        $this->assertNull($blast->refresh()->canceled_at, 'The send goes on whole.');
        $this->assertNotSame(BlastStatus::Draft, $blast->status());
    }

    /**
     * What a test compares of an announcement and its blast before and after a refused change.
     *
     * @param  string  $id  The announcement's id.
     * @return array<string, mixed>
     */
    private function state(string $id): array
    {
        $announcement = $this->announcement($id);
        $blast = $announcement->blast_id === null ? null : (new Blast)->newQuery()->whereKey($announcement->blast_id)->firstOrFail();

        return [
            'announcement' => [$announcement->title, $announcement->body, $announcement->starts_at->format('Uu'), $announcement->ends_at->format('Uu'), $announcement->website_visibility, $announcement->retired_at?->format('Uu'), $announcement->updated_at->format('Uu')],
            'blast' => $blast === null ? null : [$blast->name, $blast->subject, $blast->body, $blast->short_body, $blast->send_at?->format('Uu'), $blast->ordered_by_person_id, $blast->started_at?->format('Uu'), $blast->updated_at->format('Uu')],
        ];
    }
}

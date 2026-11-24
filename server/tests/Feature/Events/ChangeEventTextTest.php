<?php

declare(strict_types=1);

namespace Tests\Feature\Events;

use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Models\Events\Event;
use App\Services\Events\EventBook;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;

/**
 * Changing the text about an event (docs/design.md EVT-11, EVT-13): its description alone, recorded in the
 * audit trail with who made it and announced as a change of the event, which each place it is posted
 * takes. Any other field is refused and nothing changes; a class's text is its course's; a canceled
 * event changes no more.
 */
final class ChangeEventTextTest extends InstructorClassActsTestCase
{
    public function test_the_text_is_changed_audited_with_its_maker_and_announced_to_the_listings(): void
    {
        [$event, $teacher] = $this->taughtEvent();
        [, $as] = $this->signedIn(person: $teacher);
        $announced = static fn (): array => array_map(static fn (object $row): array => (array) json_decode((string) $row->changed_fields, true), DB::table('hook_outbox')->where('name', HookName::EventChanged->value)->whereRaw("ids->>'eventId' = ?", [$event->public_id])->orderBy('id')->get()->all());
        $before = $announced();

        $this->changeText($event, ['description' => 'Bring closed-toe shoes.'], $as)->assertStatus(200)
            ->assertJsonPath('id', $event->public_id)->assertJsonPath('description', 'Bring closed-toe shoes.');

        $this->assertSame('Bring closed-toe shoes.', $this->stored(Event::class)->whereKey($event->id)->sole()->description);
        $entry = DB::table('audit_entries')->where('record_public_id', $event->public_id)->orderByDesc('sequence')->first();
        $this->assertNotNull($entry);
        $this->assertSame(['person', $teacher->public_id], [$entry->actor_type, $entry->actor_person_id], 'The trail names who changed it.');
        $this->assertSame([...$before, ['description']], $announced(), 'A change of the description goes out as any change does.');
    }

    public function test_any_field_but_the_description_is_refused_and_nothing_changes(): void
    {
        [$event, $teacher] = $this->taughtEvent();
        [, $as] = $this->signedIn(person: $teacher);
        $before = $this->stored(Event::class)->whereKey($event->id)->sole()->getAttributes();

        foreach ([['seats' => 2], ['cancelHoursBefore' => 1], ['private' => true], ['listingChoices' => []], ['prices' => ['member' => ['amount' => 1, 'currency' => 'USD']]], ['title' => 'Another']] as $body) {
            $this->changeText($event, ['description' => 'New words.', ...$body], $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        }
        $this->changeText($event, [], $as)->assertStatus(400);

        $this->assertSame($before, $this->stored(Event::class)->whereKey($event->id)->sole()->getAttributes(), 'Nothing of the event changed.');
    }

    public function test_a_class_takes_its_text_from_its_course_and_a_canceled_event_changes_no_more(): void
    {
        [$class, $teacher] = $this->taughtClass();
        [, $as] = $this->signedIn(person: $teacher);
        $this->changeText($class, ['description' => 'New words.'], $as)->assertStatus(422)->assertJsonPath('error.code', 'setOnTheCourse')
            ->assertJsonPath('error.message', "A class's description is its course's. Change it on the course.")->assertJsonPath('error.fields.description', "A class's description is its course's. Change it on the course.");
        [, $admin] = $this->signedIn([Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventMarkPosted, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit, Permission::EventsEventView, Permission::EventsEventPublisherView]);
        $this->changeText($class, ['description' => 'New words.'], $admin)->assertStatus(422)->assertJsonPath('error.code', 'setOnTheCourse');

        $event = $this->eventWithAgeLines([], $this->at(10));
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(EventBook::class)->cancel($event, 'The room flooded.'));
        $this->changeText($event, ['description' => 'New words.'], $admin)->assertStatus(409)->assertJsonPath('error.code', 'eventCanceled');
    }
}

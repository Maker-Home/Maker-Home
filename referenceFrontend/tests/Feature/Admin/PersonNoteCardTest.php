<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Support\Kit\NoPermission;
use Tests\Support\InPlace;

/**
 * The Notes card of a person's page (docs/design.md ADM-2): the note admins keep on the person, read only for a
 * caller who may read it and drawn in one box of the Details form, disabled with the kit's sentence for a caller
 * who may not set it, and empty for one who may not read it. Save sends it last, with the note's own version
 * tag, only where it was typed otherwise, an emptied one as none.
 */
final class PersonNoteCardTest extends AdminTestCase
{
    private const string PERSON = '/api/v1/people/'.self::OTHER;

    private const string PAGE = '/admin/people/'.self::OTHER;

    private const string NOTE_TAG = '"r5d41402abc4b2a76b9719d911017c592"';

    public function test_a_caller_who_may_read_and_set_the_note_finds_it_in_the_box_with_its_own_tag(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonEdit, PermissionKey::MembersPersonNoteView, PermissionKey::MembersPersonNoteEdit);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->respond('GET', self::PERSON.'/note', 200, self::note("Prefers texts.\nAsked about storage."));

        $card = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), 'personDetails');

        $this->assertMatchesRegularExpression('#data-testid="personNote".*<textarea[^>]*name="note"[^>]*>Prefers texts.\nAsked about storage.</textarea>#s', $card);
        $this->assertStringContainsString('name="noteEtag" value="'.e(self::NOTE_TAG).'"', $card);
        $this->assertStringContainsString('name="drawn[note]" value="Prefers texts.', $card);
    }

    public function test_a_caller_who_may_not_set_it_finds_the_box_disabled_with_the_note(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonNoteView);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->respond('GET', self::PERSON.'/note', 200, self::note('Owes a tool back.'));
        $reader = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), 'personDetails');

        $this->assertMatchesRegularExpression('#<textarea[^>]*name="note"[^>]*disabled[^>]*>Owes a tool back.</textarea>#s', $reader);
        $this->assertStringContainsString(NoPermission::WORDS, $reader);
    }

    public function test_a_caller_who_may_not_read_it_finds_the_box_disabled_and_empty_and_nothing_read(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonEdit);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER));
        $other = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), 'personDetails');

        $this->assertMatchesRegularExpression('#<textarea[^>]*name="note"[^>]*disabled[^>]*></textarea>#s', $other);
        $this->assertStringContainsString(NoPermission::WORDS, $other);
        $this->assertSame([], $this->api->callsTo('GET', self::PERSON.'/note'), 'The note is read only for a caller who may read it.');
    }

    public function test_save_sends_the_note_last_with_its_own_tag_only_where_it_changed(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonEdit, PermissionKey::MembersPersonNoteView, PermissionKey::MembersPersonNoteEdit);
        $this->api->respond('PATCH', self::PERSON, 200, self::person(self::OTHER));
        $this->api->respond('PUT', self::PERSON.'/note', 200, self::note(null));

        $this->patch(self::PAGE, [
            'displayName' => 'Sample Renamed', 'note' => '  ', 'drawn' => ['displayName' => 'Sample Person', 'note' => 'Owes a tool back.'],
            'etag' => self::PERSON_TAG, 'noteEtag' => self::NOTE_TAG,
        ])->assertRedirect('http://localhost'.self::PAGE)->assertSessionHas('admin.done', 'Person saved');
        $this->patch(self::PAGE, ['note' => "Line one.\r\nLine two.", 'drawn' => ['note' => "Line one.\nLine two."], 'etag' => self::PERSON_TAG, 'noteEtag' => self::NOTE_TAG])
            ->assertSessionHas('admin.done', 'Nothing changed');

        $this->assertSame(['PATCH '.self::PERSON, 'PUT '.self::PERSON.'/note'], array_values(array_filter(array_map(static fn (array $call): string => $call['method'].' '.$call['path'], $this->api->calls), static fn (string $call): bool => ! str_starts_with($call, 'GET '))));
        $put = $this->api->callsTo('PUT', self::PERSON.'/note');
        $this->assertSame([['text' => null]], array_column($put, 'body'));
        $this->assertSame(self::NOTE_TAG, $put[0]['headers']['If-Match'] ?? null);
    }

    /**
     * A person's note as readPersonNote answers it.
     *
     * @param  ?string  $text  The note; null for none.
     * @return array<string, mixed>
     */
    private static function note(?string $text): array
    {
        return ['personId' => self::OTHER, 'etag' => self::NOTE_TAG, 'text' => $text, 'updatedAt' => $text === null ? null : self::at('-2 days')];
    }
}

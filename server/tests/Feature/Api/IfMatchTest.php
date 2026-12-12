<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Models\Documents\Document;
use App\Support\RateLimits\RateLimitSettings;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Documents\SignedDocumentsTestCase;

/**
 * A save is made from the version it was drawn from (docs/design.md API-26), the clock stopped, driven on a
 * document's changes as every caller drives them. A write that takes its record's tag is refused
 * `ifMatchNeeded` without `If-Match`, before anything is done and with no failure counted, and `invalidArgument`
 * for a header that is no one tag as a record carries it. With the tag the read gave it is made, and answers
 * the record with its new tag, which saves again with no read between; with a tag another caller's save has
 * moved past it is refused `changedSinceRead` in the server's words, and nothing is written, the audit trail
 * included. A list's row tag is taken as a read's is. A personal token and an integration key are held to it
 * exactly as a person's browser, and a repeat with a kept idempotency key is answered with its kept answer
 * though its tag has gone stale since.
 */
final class IfMatchTest extends SignedDocumentsTestCase
{
    public function test_a_write_without_if_match_is_refused_before_anything_is_done_and_counts_no_failure(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate]);
        $document = $this->documents->document();
        $this->settings->set(RateLimitSettings::failuresPerMinute(RateLimitClass::Admin), 1);

        foreach ([1, 2] as $sent) {
            $refused = $this->callOperation('PATCH', self::pathOf($document), ['inMenu' => false], $as)->assertStatus(428);
            $refused->assertJsonPath('error.code', 'ifMatchNeeded')->assertJsonPath('error.message', 'Open it first, then save.')
                ->assertJsonPath('error.fields.If-Match', 'The operation takes the record\'s etag.');
        }

        $this->assertTrue($this->stored(Document::class)->whereKey($document->id)->sole()->in_menu, 'Nothing is written.');
        $this->callOperation('PATCH', self::pathOf($document), ['inMenu' => false], $this->withTagOf(self::pathOf($document), $as))->assertStatus(200);
    }

    public function test_a_header_that_is_any_tag_two_tags_a_weak_tag_or_of_another_form_is_malformed(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate]);
        $document = $this->documents->document();
        $tag = (string) $this->withTagOf(self::pathOf($document), $as)['If-Match'];

        foreach (['*', $tag.', '.$tag, 'W/'.$tag, trim($tag, '"'), '"x'.substr($tag, 2)] as $sent) {
            $this->callOperation('PATCH', self::pathOf($document), ['inMenu' => false], [...$as, 'If-Match' => $sent])->assertStatus(400)
                ->assertJsonPath('error.code', 'invalidArgument')->assertJsonPath('error.fields.If-Match', 'Send one etag, exactly as the record carries it.');
        }
        $this->assertTrue($this->stored(Document::class)->whereKey($document->id)->sole()->in_menu);
    }

    public function test_the_tag_the_read_gave_saves_and_the_answer_carries_the_new_tag_which_saves_again_with_no_read_between(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate]);
        $document = $this->documents->document();
        $read = $this->withTagOf(self::pathOf($document), $as);

        $saved = $this->callOperation('PATCH', self::pathOf($document), ['inMenu' => false], $read)->assertStatus(200)->assertJsonPath('inMenu', false);

        $this->assertNotSame($read['If-Match'], $saved->json('etag'), 'The record changed, so its tag did.');
        $this->assertSame($saved->json('etag'), $saved->headers->get('ETag'));
        $this->assertSame($saved->json('etag'), $this->callOperation('GET', self::pathOf($document), headers: $as)->json('etag'), 'The write answers the tag the read gives.');
        $this->callOperation('PATCH', self::pathOf($document), ['inMenu' => true], [...$as, 'If-Match' => (string) $saved->json('etag')])->assertStatus(200)->assertJsonPath('inMenu', true);
    }

    public function test_a_tag_another_callers_save_moved_past_is_refused_in_the_servers_words_and_writes_nothing(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate]);
        [, $other] = $this->signedIn([Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate]);
        $document = $this->documents->document();
        $read = $this->withTagOf(self::pathOf($document), $as);
        $this->callOperation('PATCH', self::pathOf($document), ['inMenu' => false], $this->withTagOf(self::pathOf($document), $other))->assertStatus(200);
        $entries = DB::table('audit_entries')->where('record_public_id', $document->public_id)->count();

        $refused = $this->callOperation('PATCH', self::pathOf($document), ['inMenu' => true, 'audience' => null], $read)->assertStatus(412);

        $refused->assertJsonPath('error.code', 'changedSinceRead')->assertJsonPath('error.message', 'Someone changed this since you opened it. Open it again and make your change there.');
        $this->assertFalse($this->stored(Document::class)->whereKey($document->id)->sole()->in_menu, 'The other caller\'s save stands.');
        $this->assertSame($entries, DB::table('audit_entries')->where('record_public_id', $document->public_id)->count(), 'Nothing is in the audit trail.');
    }

    public function test_a_lists_row_tag_is_taken_as_a_row_and_a_reads_tag_as_a_read(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate]);
        $document = $this->documents->document();
        $rows = (array) $this->callOperation('GET', '/api/v1/documents?limit=100', headers: $as)->assertStatus(200)->json('items');
        $row = array_values(array_filter($rows, static fn (mixed $row): bool => is_array($row) && ($row['id'] ?? null) === $document->public_id))[0];
        $read = $this->withTagOf(self::pathOf($document), $as);

        $this->assertStringStartsWith('"l', (string) $row['etag']);
        $this->assertStringStartsWith('"r', (string) $read['If-Match']);
        $saved = $this->callOperation('PATCH', self::pathOf($document), ['inMenu' => false], [...$as, 'If-Match' => (string) $row['etag']])->assertStatus(200);
        $this->callOperation('PATCH', self::pathOf($document), ['inMenu' => true], $read)->assertStatus(412)->assertJsonPath('error.code', 'changedSinceRead');
        $this->callOperation('PATCH', self::pathOf($document), ['inMenu' => true], [...$as, 'If-Match' => (string) $saved->json('etag')])->assertStatus(200);
    }

    public function test_a_personal_token_and_an_integration_key_are_refused_and_taken_exactly_as_a_persons_browser(): void
    {
        [, $token] = $this->signedInWithPersonalToken([Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate], $this->withFactor());
        $key = $this->key([Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate, Permission::MessagesDocumentView]);

        foreach (['token' => $token, 'key' => $key] as $name => $headers) {
            $document = $this->documents->document();
            $read = $this->withTagOf(self::pathOf($document), $headers);
            $this->callOperation('PATCH', self::pathOf($document), ['inMenu' => false], $headers)->assertStatus(428)->assertJsonPath('error.code', 'ifMatchNeeded');
            $this->callOperation('PATCH', self::pathOf($document), ['inMenu' => false], $read)->assertStatus(200);
            $this->callOperation('PATCH', self::pathOf($document), ['inMenu' => true], $read)->assertStatus(412)->assertJsonPath('error.code', 'changedSinceRead');
            $this->assertFalse($this->stored(Document::class)->whereKey($document->id)->sole()->in_menu, $name);
        }
    }

    public function test_a_repeat_with_a_kept_answer_is_answered_with_it_though_its_tag_has_gone_stale_since(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate]);
        $document = $this->documents->document();
        $headers = [...$this->withTagOf(self::pathOf($document), $as), 'Idempotency-Key' => 'version-'.$this->unknownId()->value];
        $text = ['title' => 'Rules', 'body' => "Kept once.\n"];
        $first = $this->callOperation('POST', self::pathOf($document).'/versions', $text, $headers)->assertStatus(201);
        $this->callOperation('PATCH', self::pathOf($document), ['inMenu' => false], [...$as, 'If-Match' => (string) $first->json('etag')])->assertStatus(200);

        $again = $this->callOperation('POST', self::pathOf($document).'/versions', $text, $headers)->assertStatus(201);

        $this->assertSame($first->json(), $again->json(), 'The kept answer, the change it made being made already.');
        $this->assertSame($first->json('etag'), $again->headers->get('ETag'));
        $this->assertSame(2, $this->rowsOf('document_versions', $document->id), 'The version is written once.');
    }
}

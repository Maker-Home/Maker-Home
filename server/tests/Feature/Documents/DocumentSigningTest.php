<?php

declare(strict_types=1);

namespace Tests\Feature\Documents;

use App\Enums\Catalogue\Permission;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\Documents\Document;
use App\Models\Documents\DocumentVersion;
use App\Support\PeopleSets\PeopleSetChoice;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;

/**
 * Whether a document must be signed (docs/design.md CNT-7, AGR-1, AGR-3, MEM-6): an admin who manages agreements
 * turns it on with its terms and clears it; holding memberships follows an agreement's rule in the organization's
 * days; only a document for everyone that holds no file can be one; while it is on, who may read it is not
 * changed and it takes no file; a version of it may require everyone to sign again by a day after today, which
 * the version keeps; and every caller is told whether a document must be signed, and may list those that must or
 * need not. A manager of agreements is asked a document's tag only where they may read it (API-26).
 * Signatures and who is current are not here: no signature names a document yet.
 */
final class DocumentSigningTest extends SignedDocumentsTestCase
{
    public function test_signing_is_turned_on_with_each_term_and_holding_memberships_starts_tomorrow_in_the_organizations_days(): void
    {
        $today = $this->dayAhead(0);
        // Eight in the evening there is the next UTC day, so a tomorrow worked out in UTC would be a day late.
        $this->travelTo($this->edgeOf($this->dayAhead(1))['first']->subHours(4));
        $this->assertSame($today, $this->dayAhead(0));
        [, $as] = $this->signedIn([Permission::MessagesDocumentSigningDelete, Permission::MessagesDocumentSigningEdit]);
        $holding = $this->documents->document();
        $lasting = $this->documents->document();

        $this->setSigning($holding, ['holdsMemberships' => true, 'signatureLifetimeDays' => null], $as)->assertStatus(200)->assertHeader('Cache-Control', 'no-store')
            ->assertJsonPath('id', $holding->public_id)->assertJsonPath('signing', ['holdsMembershipsFrom' => $this->dayAhead(1), 'signatureLifetimeDays' => null]);
        $this->setSigning($lasting, ['holdsMemberships' => false, 'signatureLifetimeDays' => 365], $as)->assertStatus(200)
            ->assertJsonPath('signing', ['holdsMembershipsFrom' => null, 'signatureLifetimeDays' => 365]);

        $stored = $this->stored(Document::class)->whereKey($holding->id)->sole();
        $this->assertSame([true, $this->dayAhead(1), null], [$stored->signing, $stored->signing_holds_memberships_from, $stored->signing_lifetime_days]);
        $this->assertSame([true, null, 365], array_values((array) DB::table('documents')->where('id', $lasting->id)->first(['signing', 'signing_holds_memberships_from', 'signing_lifetime_days'])));
    }

    public function test_holding_memberships_set_again_while_on_keeps_its_day_and_turned_off_is_cleared(): void
    {
        $document = $this->documents->agreement(holdsMemberships: true);
        $from = $this->dayAhead(1);
        $this->travelTo(now()->addDays(3));
        [, $as] = $this->signedIn([Permission::MessagesDocumentSigningDelete, Permission::MessagesDocumentSigningEdit]);

        $this->setSigning($document, ['holdsMemberships' => true, 'signatureLifetimeDays' => 30], $as)->assertStatus(200)
            ->assertJsonPath('signing', ['holdsMembershipsFrom' => $from, 'signatureLifetimeDays' => 30]);
        $this->setSigning($document, ['holdsMemberships' => false, 'signatureLifetimeDays' => 30], $as)->assertStatus(200)
            ->assertJsonPath('signing', ['holdsMembershipsFrom' => null, 'signatureLifetimeDays' => 30]);
        $this->setSigning($document, ['holdsMemberships' => true, 'signatureLifetimeDays' => null], $as)->assertStatus(200)
            ->assertJsonPath('signing', ['holdsMembershipsFrom' => $this->dayAhead(1), 'signatureLifetimeDays' => null]);
    }

    public function test_a_lifetime_out_of_bounds_or_not_a_whole_number_and_a_missing_term_are_refused_naming_the_field(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesDocumentSigningDelete, Permission::MessagesDocumentSigningEdit]);
        $document = $this->documents->document();

        foreach ([0, 36526, '365', 1.5] as $days) {
            $this->setSigning($document, ['holdsMemberships' => false, 'signatureLifetimeDays' => $days], $as)->assertStatus(400)
                ->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => ['signatureLifetimeDays']]]);
        }
        $this->setSigning($document, ['holdsMemberships' => false], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['signatureLifetimeDays']]]);
        $this->setSigning($document, ['signatureLifetimeDays' => null], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['holdsMemberships']]]);
        $this->setSigning($document, ['holdsMemberships' => false, 'signatureLifetimeDays' => 36525], $as)->assertStatus(200)->assertJsonPath('signing.signatureLifetimeDays', 36525);
        $this->assertFalse($this->stored(Document::class)->whereKey($this->documents->document()->id)->sole()->signing);
    }

    public function test_a_document_for_a_set_of_people_or_with_a_file_cannot_be_signed_and_a_retired_one_is_changed_no_more(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesDocumentSigningDelete, Permission::MessagesDocumentSigningEdit]);
        $forMembers = $this->documents->document(new PeopleSetChoice(PeopleSetKey::GoodStanding));
        $withFile = $this->documents->document();
        $this->documents->file($withFile);
        $retired = $this->documents->document();
        [, $manager] = $this->signedIn([Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate]);
        $this->callOperation('DELETE', self::pathOf($retired), headers: $this->withTagOf(self::pathOf($retired), $manager))->assertStatus(200);
        $terms = ['holdsMemberships' => true, 'signatureLifetimeDays' => null];

        $this->setSigning($forMembers, $terms, $as)->assertStatus(409)->assertJsonPath('error.code', 'documentNotSignable')
            ->assertJsonPath('error.message', 'Only a document that everyone can read can be signed. Change who can read it to everyone first.');
        $this->setSigning($withFile, $terms, $as)->assertStatus(409)->assertJsonPath('error.code', 'documentNotSignable')
            ->assertJsonPath('error.message', 'A document with files can\'t be signed. Remove its files first.');
        $this->setSigning($retired, $terms, $as)->assertStatus(409)->assertJsonPath('error.code', 'documentRetired');
        $this->callOperation('DELETE', self::pathOf($retired).'/signing', headers: $this->withTagOf(self::pathOf($retired), $as))->assertStatus(409)->assertJsonPath('error.code', 'documentRetired');

        $this->assertSame([false, false, false], $this->stored(Document::class)->whereKey([$forMembers->id, $withFile->id, $retired->id])->orderBy('id')->pluck('signing')->all());
    }

    public function test_an_agreement_manager_is_asked_no_tag_of_a_document_they_cannot_read_and_is_of_one_they_can(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesDocumentSigningDelete, Permission::MessagesDocumentSigningEdit]);
        [, $manager] = $this->signedIn([Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate]);
        $forMembers = $this->documents->document(new PeopleSetChoice(PeopleSetKey::GoodStanding));
        $retired = $this->documents->document();
        $this->callOperation('DELETE', self::pathOf($retired), headers: $this->withTagOf(self::pathOf($retired), $manager))->assertStatus(200);
        $readable = $this->documents->agreement();
        $otherTag = (string) $this->withTagOf(self::pathOf($this->documents->document()), $as)['If-Match'];
        $terms = ['holdsMemberships' => true, 'signatureLifetimeDays' => null];

        foreach ([$otherTag, '*'] as $wrong) {
            $this->setSigning($forMembers, $terms, [...$as, 'If-Match' => $wrong])->assertStatus(409)->assertJsonPath('error.code', 'documentNotSignable');
            $this->setSigning($retired, $terms, [...$as, 'If-Match' => $wrong])->assertStatus(409)->assertJsonPath('error.code', 'documentRetired');
            $this->callOperation('DELETE', self::pathOf($retired).'/signing', headers: [...$as, 'If-Match' => $wrong])->assertStatus(409)->assertJsonPath('error.code', 'documentRetired');
        }
        $stale = $this->withTagOf(self::pathOf($readable), $as);
        $this->setSigning($readable, ['holdsMemberships' => false, 'signatureLifetimeDays' => 30], $as)->assertStatus(200);
        $this->callOperation('DELETE', self::pathOf($readable).'/signing', headers: $as)->assertStatus(428)->assertJsonPath('error.code', 'ifMatchNeeded');
        $this->callOperation('DELETE', self::pathOf($readable).'/signing', headers: $stale)->assertStatus(412)->assertJsonPath('error.code', 'changedSinceRead');

        $this->assertTrue($this->stored(Document::class)->whereKey($readable->id)->sole()->signing, 'Signing was never cleared.');
    }

    public function test_a_document_once_for_fewer_people_or_once_with_a_file_is_never_made_one_that_must_be_signed(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesDocumentSigningDelete, Permission::MessagesDocumentSigningEdit]);
        [, $manager] = $this->signedIn([Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate]);
        $once = $this->documents->document(new PeopleSetChoice(PeopleSetKey::GoodStanding));
        $this->callOperation('PATCH', self::pathOf($once), ['audience' => null], $this->withTagOf(self::pathOf($once), $manager))->assertStatus(200)->assertJsonPath('audience', null);
        $hadFile = $this->documents->document();
        [$file] = $this->documents->file($hadFile);
        $this->callOperation('DELETE', self::pathOf($hadFile).'/files/'.$file->public_id, headers: $manager)->assertStatus(204);
        $terms = ['holdsMemberships' => false, 'signatureLifetimeDays' => null];
        $words = 'This document was once for fewer people or held files, and every version of an agreement can be read by anyone. Make a new document for the agreement.';

        foreach ([$once, $hadFile] as $document) {
            $this->setSigning($document, $terms, $as)->assertStatus(409)->assertJsonPath('error.code', 'documentNotSignable')->assertJsonPath('error.message', $words);
        }

        $this->assertSame([false, false], $this->stored(Document::class)->whereKey([$once->id, $hadFile->id])->orderBy('id')->pluck('signing')->all());
    }

    public function test_the_same_terms_twice_leave_one_state_and_one_audit_entry_for_the_change(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesDocumentSigningDelete, Permission::MessagesDocumentSigningEdit]);
        $document = $this->documents->document();
        $before = $this->entriesOf($document);
        $terms = ['holdsMemberships' => true, 'signatureLifetimeDays' => 90];

        $first = $this->setSigning($document, $terms, $as)->assertStatus(200);
        $second = $this->setSigning($document, $terms, $as)->assertStatus(200);

        $this->assertSame($first->json('signing'), $second->json('signing'));
        $this->assertSame($before + 1, $this->entriesOf($document), 'One change, one entry.');
        $this->assertSame(1, $this->rowsOf('document_versions', $document->id), 'Signing writes no version.');
    }

    public function test_clearing_signing_clears_both_terms_and_a_document_not_signed_is_answered_as_it_stands(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesDocumentSigningDelete, Permission::MessagesDocumentSigningEdit]);
        $document = $this->documents->agreement(holdsMemberships: true, signatureLifetimeDays: 365);
        $plain = $this->documents->document();
        $before = $this->entriesOf($plain);

        $this->callOperation('DELETE', self::pathOf($document).'/signing', headers: $this->withTagOf(self::pathOf($document), $as))->assertStatus(200)->assertJsonPath('id', $document->public_id)->assertJsonPath('signing', null);
        $this->callOperation('DELETE', self::pathOf($plain).'/signing', headers: $this->withTagOf(self::pathOf($plain), $as))->assertStatus(200)->assertJsonPath('id', $plain->public_id)->assertJsonPath('signing', null);

        $this->assertSame([false, null, null], array_values((array) DB::table('documents')->where('id', $document->id)->first(['signing', 'signing_holds_memberships_from', 'signing_lifetime_days'])));
        $this->assertSame($before, $this->entriesOf($plain), 'Nothing is written for a document not signed.');
    }

    public function test_an_agreements_audience_is_not_changed_and_it_takes_no_file_while_its_place_in_the_menu_is(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesDocumentSigningDelete, Permission::MessagesDocumentSigningEdit]);
        $document = $this->documents->agreement();

        $this->callOperation('PATCH', self::pathOf($document), ['audience' => ['set' => 'goodStanding']], $this->withTagOf(self::pathOf($document), $as))->assertStatus(409)
            ->assertJsonPath('error.code', 'documentSigned')->assertJsonPath('error.message', 'You can\'t change who can read an agreement. Everyone reads it.');
        $this->callOperation('PATCH', self::pathOf($document), ['audience' => null, 'inMenu' => false], $this->withTagOf(self::pathOf($document), $as))->assertStatus(409)->assertJsonPath('error.code', 'documentSigned');
        $this->putFile(self::pathOf($document).'/fileNames/rules.png', $this->picture(), $as)->assertStatus(409)
            ->assertJsonPath('error.code', 'documentSigned')->assertJsonPath('error.message', 'You can\'t add a file to an agreement.');
        $this->callOperation('PATCH', self::pathOf($document), ['inMenu' => false], $this->withTagOf(self::pathOf($document), $as))->assertStatus(200)->assertJsonPath('inMenu', false)->assertJsonPath('audience', null);

        $stored = $this->stored(Document::class)->whereKey($document->id)->sole();
        $this->assertSame([null, false], [$stored->audience_set, $stored->in_menu]);
        $this->assertSame(0, $this->rowsOf('document_files', $document->id));
    }

    public function test_a_version_of_an_agreement_keeps_its_day_to_sign_again_by_from_the_last_moment_of_a_day(): void
    {
        $document = $this->documents->agreement();
        $day = $this->dayAhead(2);
        ['lastBefore' => $lastBefore, 'first' => $first] = $this->edgeOf($day);
        $this->travelTo($lastBefore);
        [, $as] = $this->signedIn([Permission::MessagesDocumentSigningDelete, Permission::MessagesDocumentSigningEdit]);

        $this->publish(self::pathOf($document), ['title' => 'Release', 'body' => "Sign again.\n", 'signAgainBy' => $day], $as)->assertStatus(201)->assertJsonPath('version', 2);
        $this->publish(self::pathOf($document), ['title' => 'Release', 'body' => "Not again.\n"], $as)->assertStatus(201)->assertJsonPath('version', 3);
        $this->travelTo($first);
        $refused = $this->publish(self::pathOf($document), ['title' => 'Release', 'body' => "Too late.\n", 'signAgainBy' => $day], $as)->assertStatus(400);

        $this->assertSame('Choose a day after today, so that people have time to sign.', $refused->json('error.fields.signAgainBy'));
        [, $viewer] = $this->signedIn([Permission::MessagesDocumentView]);
        $this->callOperation('GET', self::pathOf($document).'/versions/2', headers: $viewer)->assertStatus(200)->assertJsonPath('signAgainBy', $day);
        $this->callOperation('GET', self::pathOf($document).'/versions/3', headers: $viewer)->assertStatus(200)->assertJsonPath('signAgainBy', null);
        $this->assertSame([null, $day, null], $this->stored(DocumentVersion::class)->where('document_id', $document->id)->orderBy('number')->pluck('sign_again_by')->all());
    }

    public function test_a_day_of_today_a_day_past_and_a_malformed_day_are_refused_and_a_document_not_signed_takes_none(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesDocumentSigningDelete, Permission::MessagesDocumentSigningEdit, Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate]);
        $document = $this->documents->agreement();
        $plain = $this->documents->document();

        foreach ([$this->dayAhead(0), $this->dayAhead(-1)] as $day) {
            $this->assertSame('Choose a day after today, so that people have time to sign.', $this->publish(self::pathOf($document), ['title' => 'Release', 'body' => "Again.\n", 'signAgainBy' => $day], $as)->assertStatus(400)->json('error.fields.signAgainBy'));
        }
        foreach (['tomorrow', '2-1-1', 7] as $day) {
            $this->publish(self::pathOf($document), ['title' => 'Release', 'body' => "Again.\n", 'signAgainBy' => $day], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['signAgainBy']]]);
        }
        $this->assertSame('Only an agreement asks people to sign again.', $this->publish(self::pathOf($plain), ['title' => 'Rules', 'body' => "Again.\n", 'signAgainBy' => $this->dayAhead(3)], $as)->assertStatus(400)->json('error.fields.signAgainBy'));
        $this->publish(self::pathOf($plain), ['title' => 'Rules', 'body' => "No day.\n", 'signAgainBy' => null], $as)->assertStatus(201)->assertJsonPath('version', 2);

        $this->assertSame(1, $this->rowsOf('document_versions', $document->id), 'Nothing refused is written.');
    }

    public function test_every_caller_is_told_whether_a_document_must_be_signed_and_the_list_keeps_either(): void
    {
        $agreement = $this->documents->agreement(signatureLifetimeDays: 30);
        $plain = $this->documents->document();
        [, $member] = $this->signedIn();
        $key = $this->key([Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate]);
        $ours = [$agreement->public_id, $plain->public_id];

        foreach ([[], $member, $key] as $headers) {
            $this->callOperation('GET', self::pathOf($agreement), headers: $headers)->assertStatus(200)->assertJsonPath('signing', ['holdsMembershipsFrom' => null, 'signatureLifetimeDays' => 30]);
            $this->callOperation('GET', self::pathOf($plain), headers: $headers)->assertStatus(200)->assertJsonPath('signing', null);
            $this->assertSame([$agreement->public_id], $this->ofOurs('/api/v1/documents?signing=true&limit=200', $headers, $ours));
            $this->assertSame([$plain->public_id], $this->ofOurs('/api/v1/documents?signing=false&limit=200', $headers, $ours));
        }
        $listed = $this->rowsOfOurs('/api/v1/documents?limit=200', $member, $ours);
        $this->assertSame(['holdsMembershipsFrom' => null, 'signatureLifetimeDays' => 30], ApiTestCase::withoutTags($listed[$agreement->public_id]['signing']));
        $this->assertNull($listed[$plain->public_id]['signing']);
    }

    /**
     * How many audit entries a document has.
     *
     * @param  Document  $document  The document.
     */
    private function entriesOf(Document $document): int
    {
        return DB::table('audit_entries')->where('record_public_id', $document->public_id)->count();
    }

    /**
     * The ids of some documents a list gives, in its order.
     *
     * @param  string  $uri  The list's path and query.
     * @param  array<string, string>  $headers  Headers to send.
     * @param  list<string>  $ours  The ids looked for.
     * @return list<string>
     */
    private function ofOurs(string $uri, array $headers, array $ours): array
    {
        return array_keys($this->rowsOfOurs($uri, $headers, $ours));
    }

    /**
     * The rows of some documents a list gives, by id in its order, every page read, so that what other tests of
     * the run left in the list does not matter.
     *
     * @param  string  $uri  The list's path and query.
     * @param  array<string, string>  $headers  Headers to send.
     * @param  list<string>  $ours  The ids looked for.
     * @return array<string, array<string, mixed>>
     */
    private function rowsOfOurs(string $uri, array $headers, array $ours): array
    {
        $rows = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', $uri.($cursor === null ? '' : '&cursor='.urlencode((string) $cursor)), headers: $headers)->assertStatus(200);
            foreach ((array) $page->json('items') as $row) {
                if (is_array($row) && in_array($row['id'] ?? null, $ours, true)) {
                    $rows[(string) $row['id']] = $row;
                }
            }
            $cursor = $page->json('nextCursor');
        } while ($cursor !== null);

        return $rows;
    }
}

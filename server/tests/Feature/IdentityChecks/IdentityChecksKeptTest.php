<?php

declare(strict_types=1);

namespace Tests\Feature\IdentityChecks;

use App\Contracts\People\PersonMerger;
use App\Contracts\People\PersonRecords;
use App\Enums\Catalogue\Level;
use App\Enums\IdentityChecks\IdentityDocumentType;
use App\Models\IdentityChecks\IdentityCheck;
use App\Models\People\Person;
use App\Services\IdentityChecks\IdentityChecks;
use App\Support\Audit\AuditPathViolation;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;

/**
 * A check is kept as it was written (docs/design.md MEM-18, MEM-14, P7): it is never changed and never
 * removed, and a merge alone moves the people it names, as the person checked and as the one who checked,
 * through the audit path, so the person kept is shown as checked; a check a merge leaves as the person's
 * own is no ID check (CERT-15). The person's read gives the first page
 * of their checks as the include `identityChecks`, which the list goes on from.
 */
final class IdentityChecksKeptTest extends IdentityChecksTestCase
{
    public function test_a_check_is_neither_changed_nor_removed(): void
    {
        $check = $this->checkOf($this->person(), $this->staff(Level::Edit));

        $this->asSomeone(function () use ($check): void {
            DB::transaction(function () use ($check): void {
                $check->document_type = IdentityDocumentType::Passport;
                try {
                    $check->save();
                    $this->fail('A check was changed.');
                } catch (AuditPathViolation) {
                }
                try {
                    $check->delete();
                    $this->fail('A check was removed.');
                } catch (AuditPathViolation) {
                }
            });
        });

        $this->assertSame(IdentityDocumentType::DrivingLicense, $this->stored(IdentityCheck::class)->whereKey($check->id)->sole()->document_type);
    }

    public function test_a_merge_moves_the_checks_of_the_person_merged_and_those_they_made_to_the_person_kept(): void
    {
        $kept = $this->staff(Level::Edit);
        $merged = $this->staff(Level::Edit);
        $other = $this->person();
        $ofMerged = $this->checkOf($merged, $other);
        $byMerged = $this->checkOf($other, $merged);

        // A merge never chooses between two legal names where the merged one is locked, so the two share one.
        $this->assertInstanceOf(Person::class, $this->asSomeone(fn (): Person|Refusal => $this->app->make(PersonRecords::class)->setLegalName($kept, $merged->legal_name)));
        $this->assertInstanceOf(Person::class, $this->asSomeone(fn (): Person|Refusal => DB::transaction(fn (): Person|Refusal => $this->app->make(PersonMerger::class)->merge($kept, $merged))));

        $this->assertSame($kept->id, $this->stored(IdentityCheck::class)->whereKey($ofMerged->id)->sole()->person_id);
        $this->assertSame($kept->id, $this->stored(IdentityCheck::class)->whereKey($byMerged->id)->sole()->checked_by_person_id);
        $this->assertSame(1, DB::table('audit_entries')->where('record_type', 'identityCheck')->where('record_public_id', $ofMerged->public_id)->where('action', 'updated')->count());
        $this->callOperation('GET', $this->checksOf($kept), headers: $this->signedIn($kept))
            ->assertStatus(200)->assertJsonPath('items.0.id', $ofMerged->public_id)->assertJsonPath('items.0.personId', $kept->public_id);
    }

    public function test_a_check_a_merge_leaves_as_the_persons_own_is_no_id_check(): void
    {
        $kept = $this->staff(Level::Edit);
        $merged = $this->person();
        $this->checkOf($merged, $kept);
        $checks = $this->app->make(IdentityChecks::class);
        $this->assertArrayHasKey($merged->id, $checks->latestOf([$merged->id]), 'Before the merge it is a check by somebody else.');

        // A merge never chooses between two legal names where the merged one is locked, so the two share one.
        $this->assertInstanceOf(Person::class, $this->asSomeone(fn (): Person|Refusal => $this->app->make(PersonRecords::class)->setLegalName($kept, $merged->legal_name)));
        $this->assertInstanceOf(Person::class, $this->asSomeone(fn (): Person|Refusal => DB::transaction(fn (): Person|Refusal => $this->app->make(PersonMerger::class)->merge($kept, $merged))));

        $this->assertSame($kept->id, $this->stored(IdentityCheck::class)->where('person_id', $kept->id)->sole()->checked_by_person_id, 'The check is now the person\'s own.');
        $this->assertSame([], $checks->latestOf([$kept->id]), 'Nobody checks their own ID.');
        $this->checkOf($kept, $this->staff(Level::Edit));
        $this->assertArrayHasKey($kept->id, $checks->latestOf([$kept->id]));
    }

    public function test_the_persons_read_gives_the_first_page_of_their_checks_which_the_list_goes_on_from(): void
    {
        $person = $this->person();
        $checker = $this->staff(Level::Edit);
        for ($made = 0; $made < 52; $made++) {
            $this->checkOf($person, $checker);
        }
        $admin = $this->signedIn($this->staff(Level::View));

        $read = $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'?include=identityChecks', headers: $admin)->assertStatus(200);
        $list = $this->callOperation('GET', $this->checksOf($person), headers: $admin)->assertStatus(200);
        $next = $this->callOperation('GET', $this->checksOf($person).'?cursor='.urlencode((string) $read->json('included.identityChecks.nextCursor')), headers: $admin)->assertStatus(200);

        $this->assertSame(['identityChecks'], array_keys((array) $read->json('included')));
        $this->assertSame($list->json('items'), $read->json('included.identityChecks.items'));
        $this->assertCount(50, (array) $read->json('included.identityChecks.items'));
        $this->assertCount(2, (array) $next->json('items'));
        $this->assertNull($next->json('nextCursor'));
    }
}

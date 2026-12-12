<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Contracts\Access\CredentialResolver;
use App\Contracts\People\PersonMerger;
use App\Contracts\People\PersonRepository;
use App\Enums\Access\AccessCredentialType;
use App\Enums\Access\AccessNotice;
use App\Enums\Access\AccessReason;
use App\Models\People\Person;
use App\Services\Access\CredentialResolvers;
use App\Services\Access\CredentialScan;
use App\Support\Access\ScannedCredential;
use App\Support\PublicId;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Badges\BadgesTestCase;
use Tests\Support\Access\FakeCredentialResolver;

/**
 * The scan of a credential by itself, with no decider and no record (docs/design.md ACC-4, ACC-5,
 * SEC-10): a text that is nobody's, a text of the shape a printed code had and a credential of a person
 * merged away each answer nobody; a badge's code too old answers its reason and is not used; a code that works is used
 * once and answers its person, its type and what using it told, whatever the person's standing; the
 * second use of one code answers that it was used. Each answer takes the same reads, whatever the text.
 * The scan writes no access record and logs nothing.
 */
final class CredentialScanTest extends BadgesTestCase
{
    public function test_a_text_that_is_nobodys_answers_nobody(): void
    {
        $scan = $this->app->make(CredentialScan::class);

        $this->assertEquals(ScannedCredential::nobody(), $scan->scan($this->newCode(), $this->at()));
        $this->assertEquals(ScannedCredential::nobody(), $scan->scan($this->formerPrintedCode(), $this->at()), 'A text of the shape a printed code had is nobody\'s.');
        $this->assertEquals(ScannedCredential::nobody(), $scan->scan('not a credential at all', $this->at()));
    }

    public function test_a_credential_of_a_person_merged_away_answers_nobody(): void
    {
        $merged = $this->people->person(name: 'Sample Merged Member');
        $fake = new FakeCredentialResolver;
        $fake->holds('code_held', $this->idOf($merged));
        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($this->people->person(name: 'Sample Kept Member'), $merged));

        $this->assertEquals(ScannedCredential::nobody(), $this->scanWith($fake)->scan('code_held', $this->at()));
        $this->assertSame(0, $fake->timesUsed(), 'Nobody\'s credential is not used.');
    }

    public function test_a_code_that_works_is_used_once_and_answers_its_person_and_type_whatever_their_standing(): void
    {
        $person = $this->states->suspended('Sample Member One');
        $code = $this->codeOf($person);
        $before = $this->lastRecord();
        $logged = count($this->log->entries());

        $scanned = DB::transaction(fn (): ScannedCredential => $this->app->make(CredentialScan::class)->scan($code, $this->at()));

        $this->assertSame([$person->id, AccessCredentialType::Badge, null, null], [$scanned->person?->id, $scanned->type, $scanned->refusal, $scanned->notice], 'The scan decides nothing: a suspended person\'s code is theirs.');
        $this->assertSame([], $this->recordsAfter($before), 'No access record is written.');
        $this->assertCount($logged, $this->log->entries(), 'Nothing is logged.');
    }

    public function test_a_badges_code_is_used_once_and_the_second_use_answers_that_it_was_used(): void
    {
        $person = $this->states->inGoodStanding('Sample Member One');
        $phone = $this->phoneOf($person);
        $code = $this->codeOfPhone($phone, $person, 1);
        $scan = $this->app->make(CredentialScan::class);

        $first = DB::transaction(fn (): ScannedCredential => $scan->scan($code, $this->at()));
        $second = DB::transaction(fn (): ScannedCredential => $scan->scan($code, $this->at()));

        $this->assertSame([$person->id, AccessCredentialType::Badge, null, AccessNotice::NewPhoneEnrolled], [$first->person?->id, $first->type, $first->refusal, $first->notice]);
        $this->assertSame([$person->id, AccessCredentialType::Badge, AccessReason::BadgeReplayed, null], [$second->person?->id, $second->type, $second->refusal, $second->notice]);
        $this->assertSame(1, DB::table('badge_enrollment_uses')->where('badge_enrollment_id', $phone['enrollment']->id)->count());
    }

    public function test_a_scan_that_tells_no_notice_keeps_a_new_phone_owed_to_the_next_scan_that_tells_it(): void
    {
        $person = $this->states->inGoodStanding('Sample Member One');
        $phone = $this->phoneOf($person);
        $scan = $this->app->make(CredentialScan::class);

        $quiet = DB::transaction(fn (): ScannedCredential => $scan->scan($this->codeOfPhone($phone, $person, 3), $this->at(), false));
        $told = DB::transaction(fn (): ScannedCredential => $scan->scan($this->codeOfPhone($phone, $person, 2), $this->at()));
        $after = DB::transaction(fn (): ScannedCredential => $scan->scan($this->codeOfPhone($phone, $person, 1), $this->at()));

        $this->assertSame([AccessCredentialType::Badge, null, null], [$quiet->type, $quiet->refusal, $quiet->notice], 'The first code is taken, and tells nothing.');
        $this->assertSame([null, AccessNotice::NewPhoneEnrolled], [$told->refusal, $told->notice], 'The next scan that tells is told of the new phone.');
        $this->assertSame([null, null], [$after->refusal, $after->notice], 'It is told once.');
    }

    public function test_a_badges_code_too_old_answers_its_reason_and_is_not_used(): void
    {
        $person = $this->states->inGoodStanding('Sample Member One');
        $phone = $this->phoneOf($person);

        $scanned = DB::transaction(fn (): ScannedCredential => $this->app->make(CredentialScan::class)->scan($this->codeOfPhone($phone, $person, 16), $this->at()));

        $this->assertSame([$person->id, AccessCredentialType::Badge, AccessReason::BadgeExpired, null], [$scanned->person?->id, $scanned->type, $scanned->refusal, $scanned->notice]);
        $this->assertSame(0, DB::table('badge_enrollment_uses')->where('badge_enrollment_id', $phone['enrollment']->id)->count(), 'A code that does not work is not used.');
    }

    public function test_each_answer_takes_the_same_reads_whatever_the_text(): void
    {
        $standing = $this->people->person(name: 'Sample Member One');
        $merged = $this->people->person(name: 'Sample Merged Member');
        $fake = new FakeCredentialResolver;
        $fake->holds('code_standing', $this->idOf($standing));
        $fake->holds('code_merged', $this->idOf($merged));
        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($this->people->person(name: 'Sample Kept Member'), $merged));
        $scan = $this->scanWith($fake);
        $queries = [];
        DB::listen(static function (QueryExecuted $query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        $reads = [];
        foreach (['code_nobody', 'code_merged', 'code_standing'] as $text) {
            $queries = [];
            $scan->scan($text, $this->at());
            $reads[$text] = $queries;
        }

        $this->assertNotSame([], $reads['code_nobody'], 'A text that is nobody\'s is still looked up.');
        $this->assertSame($reads['code_standing'], $reads['code_nobody'], 'Nobody\'s text takes the reads a person\'s takes.');
        $this->assertSame($reads['code_standing'], $reads['code_merged'], 'A merged person\'s credential takes the reads a person\'s takes.');
        $this->assertSame(3, $fake->timesAsked(), 'The resolver is asked for every text.');
        $this->assertSame(1, $fake->timesUsed(), 'Only the credential of a person who stands is used.');
    }

    public function test_no_text_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->app->make(CredentialScan::class)->scan('', $this->at());
    }

    /**
     * The scan with one fake resolver in place of the parts' own, and the real people part.
     *
     * @param  FakeCredentialResolver  $fake  The resolver.
     */
    private function scanWith(FakeCredentialResolver $fake): CredentialScan
    {
        $registry = new CredentialResolvers;
        $registry->add(AccessCredentialType::Badge, static fn (): CredentialResolver => $fake);

        return new CredentialScan($registry, $this->app->make(PersonRepository::class), $this->ids);
    }

    /**
     * A person's public id.
     *
     * @param  Person  $person  The person.
     */
    private function idOf(Person $person): PublicId
    {
        $id = PublicId::fromText($person->public_id);
        $this->assertInstanceOf(PublicId::class, $id);

        return $id;
    }

    /**
     * The moment of a scan: now, from the clock the application is given.
     */
    private function at(): \DateTimeImmutable
    {
        return now()->toDateTimeImmutable();
    }
}

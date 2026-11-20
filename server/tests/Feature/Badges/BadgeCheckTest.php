<?php

declare(strict_types=1);

namespace Tests\Feature\Badges;

use App\Contracts\People\PersonMerger;
use App\Enums\Access\AccessCredentialType;
use App\Enums\Access\AccessReason;
use App\Models\Access\AccessRecord;
use App\Models\Badges\BadgeEnrollment;
use App\Models\People\Person;
use App\Services\Badges\BadgeEnrollments;
use App\Support\Badges\BadgeCode;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;
use Tests\Support\Badges\PhoneKey;
use Tests\Support\TableText;

/**
 * The access check of a badge's code, end to end (docs/design.md ACC-5, ACC-2, ACC-3, ACC-13, ACC-26,
 * ACC-28, SEC-10, LOG-3, P5): the request and the answer are the ones of every credential. The signature
 * is verified first, so a code no enrollment signed, signed by another key, or naming another person is a
 * code not known, recorded with nobody; then a revoked enrollment; then the moment's window, from 15
 * seconds old to 5 ahead; then a code used once; then the one decider, which reads standing at that
 * moment. The first accepted code of a phone says so on the second line. A record says badge and the
 * person wherever the signature verified, and nothing of a code is kept or logged.
 */
final class BadgeCheckTest extends BadgesTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
    }

    public function test_a_fresh_code_is_allowed_and_the_phones_first_accepted_code_says_it_is_new(): void
    {
        $reader = $this->reader();
        $person = $this->states->inGrace('Sample Member One');
        $phone = $this->phoneOf($person);
        $before = $this->lastRecord();

        $first = $this->check($this->codeOfPhone($phone, $person, 3), $reader);
        $second = $this->check($this->codeOfPhone($phone, $person, 1), $reader);

        $this->assertSame(['allowed' => true, 'reason' => '', 'line1' => 'Sample Member One', 'line2' => 'New phone enrolled', 'sessionId' => '', 'seconds' => 0], ApiTestCase::withoutTags($first->assertStatus(200)->json()));
        $this->assertSame(['allowed' => true, 'reason' => '', 'line1' => 'Sample Member One', 'line2' => 'Payment overdue', 'sessionId' => '', 'seconds' => 0], ApiTestCase::withoutTags($second->assertStatus(200)->json()));
        $records = $this->recordsAfter($before);
        $this->assertCount(2, $records);
        foreach ($records as $record) {
            $this->assertSame([$person->id, AccessCredentialType::Badge, true, null], [$record->person_id, $record->credential_type, $record->allowed, $record->reason]);
        }
    }

    public function test_a_code_thirteen_seconds_old_is_accepted_and_one_sixteen_seconds_old_is_too_old(): void
    {
        $reader = $this->reader();
        $person = $this->states->inGoodStanding('Sample Member One');
        $phone = $this->phoneOf($person);

        $this->check($this->codeOfPhone($phone, $person, 16), $reader)->assertStatus(200)->assertJson(['allowed' => false, 'reason' => 'badgeExpired', 'line1' => 'Code too old', 'line2' => 'Show the badge again']);
        $this->check($this->codeOfPhone($phone, $person, 13), $reader)->assertStatus(200)->assertJson(['allowed' => true, 'line2' => 'New phone enrolled']);
        $this->check($this->codeOfPhone($phone, $person, 15), $reader)->assertJson(['allowed' => false, 'reason' => 'badgeReplayed']);
    }

    public function test_a_code_up_to_five_seconds_ahead_is_accepted_and_six_ahead_is_too_old(): void
    {
        $reader = $this->reader();
        $person = $this->states->inGoodStanding();
        $phone = $this->phoneOf($person);

        $this->check($this->codeOfPhone($phone, $person, -6), $reader)->assertJson(['allowed' => false, 'reason' => 'badgeExpired']);
        $this->check($this->codeOfPhone($phone, $person, -5), $reader)->assertJson(['allowed' => true]);
        $last = $this->recordsAfter($this->lastRecord() - 2);
        $this->assertSame([AccessReason::BadgeExpired, null], [$last[0]->reason, $last[1]->reason]);
        $this->assertSame([$person->id, $person->id], [$last[0]->person_id, $last[1]->person_id], 'A code whose signature verified names its person, refused or not.');
    }

    public function test_a_code_sent_again_is_refused_as_used_and_so_is_an_older_one_after_a_newer(): void
    {
        $reader = $this->reader();
        $person = $this->states->inGoodStanding();
        $phone = $this->phoneOf($person);
        $older = $this->codeOfPhone($phone, $person, 5);
        $newer = $this->codeOfPhone($phone, $person, 2);

        $this->check($newer, $reader)->assertJson(['allowed' => true]);
        $this->check($newer, $reader)->assertJson(['allowed' => false, 'reason' => 'badgeReplayed', 'line1' => 'Code already used', 'line2' => 'Wait for a new code']);
        $this->check($older, $reader)->assertJson(['allowed' => false, 'reason' => 'badgeReplayed']);
        $this->check($this->codeOfPhone($phone, $person, 0), $reader)->assertJson(['allowed' => true, 'line2' => 'Go ahead']);
    }

    public function test_two_phones_of_one_person_with_clocks_apart_do_not_refuse_each_other(): void
    {
        $reader = $this->reader();
        $person = $this->states->inGoodStanding();
        $ahead = $this->phoneOf($person);
        $behind = $this->phoneOf($person);

        $this->check($this->codeOfPhone($ahead, $person, -4), $reader)->assertJson(['allowed' => true]);
        $this->check($this->codeOfPhone($behind, $person, 10), $reader)->assertJson(['allowed' => true]);
    }

    public function test_a_code_no_enrollment_signed_signed_by_another_key_or_naming_another_person_is_not_known_and_names_nobody(): void
    {
        $reader = $this->reader();
        $person = $this->states->inGoodStanding();
        $other = $this->states->inGoodStanding();
        $phone = $this->phoneOf($person);
        $stranger = PhoneKey::make();
        $now = now()->getTimestamp();
        // The signature's last two characters changed, to AA unless they are AA already, as about one in a thousand are.
        $signed = $this->codeOfPhone($phone, $person);
        $texts = [
            'no enrollment' => $stranger->code($person->public_id, $this->ids->next()->value, $now),
            'another key' => $stranger->code($person->public_id, $phone['enrollment']->public_id, $now),
            'another person' => $phone['key']->code($other->public_id, $phone['enrollment']->public_id, $now),
            'a broken signature' => substr($signed, 0, -2).(str_ends_with($signed, 'AA') ? 'BA' : 'AA'),
            'no code at all' => 'mb.v1.'.str_repeat('A', 75).'.'.str_repeat('A', 86),
        ];
        $before = $this->lastRecord();

        foreach ($texts as $text) {
            $this->check($text, $reader)->assertStatus(200)->assertExactJson(['allowed' => false, 'reason' => 'credentialUnknown', 'line1' => 'Code not known', 'line2' => 'Ask for a new one', 'sessionId' => '', 'seconds' => 0]);
        }

        foreach ($this->recordsAfter($before) as $record) {
            $this->assertSame([null, null, AccessReason::CredentialUnknown], [$record->person_id, $record->credential_type, $record->reason]);
        }
        $this->check($this->codeOfPhone($phone, $person), $reader)->assertJson(['allowed' => true]);
    }

    public function test_every_text_costs_one_read_of_an_enrollment_whatever_its_shape(): void
    {
        $reader = $this->reader();
        $person = $this->states->inGoodStanding();
        $phone = $this->phoneOf($person);
        $texts = [$this->codeOfPhone($phone, $person), PhoneKey::make()->code($person->public_id, $this->ids->next()->value, now()->getTimestamp()), 'not a code', $this->codeOf($person)];

        $reads = 0;
        DB::listen(static function (QueryExecuted $query) use (&$reads): void {
            if (str_starts_with(strtolower(ltrim($query->sql)), 'select') && str_contains($query->sql, 'from "badge_enrollments"')) {
                $reads++;
            }
        });

        foreach ($texts as $index => $text) {
            $reads = 0;
            $this->check($text, $reader)->assertStatus(200);
            $this->assertSame(1, $reads, "Text {$index} reads the enrollments once.");
        }
    }

    public function test_a_revoked_phones_code_is_refused_as_not_enrolled_and_names_its_person(): void
    {
        $reader = $this->reader();
        $person = $this->states->inGoodStanding();
        $phone = $this->phoneOf($person);
        $this->app->make(BadgeEnrollments::class)->revoke($phone['enrollment']);
        $before = $this->lastRecord();

        $this->check($this->codeOfPhone($phone, $person), $reader)->assertJson(['allowed' => false, 'reason' => 'enrollmentRevoked', 'line1' => 'Phone not enrolled', 'line2' => 'Set up phone again']);
        $this->check($this->codeOfPhone($phone, $person, 30), $reader)->assertJson(['reason' => 'enrollmentRevoked']);

        $records = $this->recordsAfter($before);
        $this->assertSame([$person->id, AccessCredentialType::Badge], [$records[0]->person_id, $records[0]->credential_type]);
        $this->assertSame(0, DB::table('badge_enrollment_uses')->where('badge_enrollment_id', $phone['enrollment']->id)->count(), 'Nothing was claimed.');
    }

    public function test_the_decider_answers_for_the_person_a_suspended_one_keeps_the_phone_and_a_refused_code_is_still_used(): void
    {
        $reader = $this->reader();
        $suspended = $this->states->suspended();
        $lapsed = $this->states->lapsed();
        $suspendedPhone = $this->phoneOf($suspended);
        $lapsedPhone = $this->phoneOf($lapsed);
        $code = $this->codeOfPhone($lapsedPhone, $lapsed);

        $this->check($this->codeOfPhone($suspendedPhone, $suspended), $reader)->assertJson(['allowed' => false, 'reason' => 'suspended']);
        $this->check($code, $reader)->assertJson(['allowed' => false, 'reason' => 'membershipLapsed']);
        $this->check($code, $reader)->assertJson(['allowed' => false, 'reason' => 'badgeReplayed']);

        $this->assertNull($this->stored(BadgeEnrollment::class)->whereKey($suspendedPhone['enrollment']->id)->value('revoked_at'), 'A suspension revokes nothing.');
    }

    public function test_a_printed_code_still_checks_beside_badges(): void
    {
        $reader = $this->reader();
        $person = $this->states->inGoodStanding('Sample Member One');
        $this->phoneOf($person);
        $code = $this->codeOf($person);

        $this->check($code, $reader)->assertJson(['allowed' => true, 'line2' => 'Go ahead']);
        $this->check($code, $reader)->assertJson(['allowed' => true, 'line2' => 'Go ahead']);
        $this->assertSame(AccessCredentialType::PrintedCode, $this->recordsAfter($this->lastRecord() - 1)[0]->credential_type);
    }

    public function test_nothing_of_a_code_is_in_any_table_or_log_line_after_its_checks(): void
    {
        $reader = $this->reader();
        $person = $this->states->inGoodStanding();
        $phone = $this->phoneOf($person);
        $allowed = $this->codeOfPhone($phone, $person);
        $old = $this->codeOfPhone($phone, $person, 40);

        $this->check($allowed, $reader)->assertJson(['allowed' => true]);
        $this->check($allowed, $reader)->assertJson(['reason' => 'badgeReplayed']);
        $this->check($old, $reader)->assertJson(['reason' => 'badgeExpired']);

        $this->assertTrue($this->log->has('info', 'Access checked'));
        $logged = json_encode($this->log->entries(), JSON_THROW_ON_ERROR);
        $tables = array_values(DB::table('information_schema.tables')->whereRaw('table_schema = current_schema()')->where('table_type', 'BASE TABLE')->orderBy('table_name')
            ->pluck('table_name')->map(static fn (mixed $name): string => (string) $name)->all());
        $this->assertContains('access_records', $tables);
        $this->assertTrue(TableText::anyHolds(['badge_enrollments'], $phone['key']->publicKey()), 'The search reads the enrollments, where the key is.');
        foreach ([$allowed, $old] as $code) {
            $parts = explode('.', substr($code, strlen(BadgeCode::PREFIX)));
            foreach ([$code, $parts[0], $parts[1]] as $part) {
                $this->assertStringNotContainsString($part, $logged);
                $this->assertFalse(TableText::anyHolds($tables, $part), 'No column of any table holds the code, its payload or its signature.');
            }
        }
    }

    public function test_a_merge_revokes_the_merged_persons_phones_and_moves_them_to_the_person_kept(): void
    {
        $reader = $this->reader();
        $kept = $this->states->inGoodStanding();
        $merged = $this->states->inGoodStanding();
        $phone = $this->phoneOf($merged);

        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged));

        $moved = $this->stored(BadgeEnrollment::class)->whereKey($phone['enrollment']->id)->sole();
        $this->assertSame($kept->id, $moved->person_id);
        $this->assertNotNull($moved->revoked_at);
        $this->check($this->codeOfPhone($phone, $merged), $reader)->assertJson(['allowed' => false, 'reason' => 'credentialUnknown']);
        $this->check($this->codeOfPhone($phone, $kept), $reader)->assertJson(['allowed' => false, 'reason' => 'enrollmentRevoked']);
        $this->assertSame(2, DB::table('audit_entries')->where('record_type', 'badgeEnrollment')->where('record_public_id', $moved->public_id)->count(), 'Made, then moved and revoked, through the audit path.');
        $this->assertSame([], array_filter($this->recordsAfter($this->lastRecord() - 2), static fn (AccessRecord $record): bool => $record->allowed));
    }
}

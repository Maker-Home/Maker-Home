<?php

declare(strict_types=1);

namespace Tests\Feature\Claims;

use App\Contracts\People\PersonMerger;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\WordingVersion;
use App\Models\Claims\ClaimInvitation;
use App\Models\People\Person;
use App\Services\Claims\ClaimInvitations;
use App\Services\Claims\ClaimNotices;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\Wording;
use Tests\Support\Audit\AuditedModelCensus;

/**
 * The claims part's record passes the audit census (docs/design.md AUD-9, R51), a merge moves its
 * invitations to the person kept (MEM-14), and its notice of a claimed record goes on every channel the
 * person has but text, in a long and a short version (NTF-9).
 */
final class ClaimsCensusTest extends ClaimsTestCase
{
    public function test_the_invitation_declares_every_column_and_reference_and_its_table_acts_on_nothing(): void
    {
        $this->assertContains(ClaimInvitation::class, AuditedModelCensus::applicationModels());
        $this->assertSame([], AuditedModelCensus::findings([ClaimInvitation::class]));
        $this->assertContains('claim_invitations', AuditedModelCensus::recordTables());
        $this->assertSame([], AuditedModelCensus::tableFindings(['claim_invitations']));
    }

    public function test_a_merge_moves_a_persons_invitations_to_the_person_kept(): void
    {
        $merged = $this->brought($this->stored(Person::class)->whereKey($this->fixture->inGoodStanding()->person_id)->sole());
        $this->assertInstanceOf(ClaimInvitation::class, $this->app->make(ClaimInvitations::class)->invite($merged));
        $kept = $this->people->person();

        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged, $merged));

        $this->assertSame(1, $this->stored(ClaimInvitation::class)->where('person_id', $kept->id)->count());
        $this->assertSame(0, $this->stored(ClaimInvitation::class)->where('person_id', $merged->id)->count());
    }

    public function test_a_claimed_record_is_told_everywhere_but_by_text_in_both_versions(): void
    {
        $entry = $this->app->make(NotificationCatalogue::class)->find(ClaimNotices::CLAIMED);

        $this->assertNotNull($entry);
        $this->assertTrue($entry->everywhere);
        $this->assertFalse($entry->canBeTurnedOff);
        $this->assertNotContains(Channel::Text, $entry->channels);
        $this->assertSame([WordingVersion::Long, WordingVersion::Short], array_map(static fn (Wording $wording): WordingVersion => $wording->version, $entry->defaults));
        $this->assertNotNull($entry->reason, 'It asks, as it goes, that the record is still claimed.');
    }
}

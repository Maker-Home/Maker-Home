<?php

declare(strict_types=1);

namespace Tests\Feature\Documents;

use App\Enums\Catalogue\HoldingLimitType;

/**
 * A steward reads what they write (docs/design.md CNT-2, CNT-7, API-26): a document their certification carries,
 * for a set of people they are not in, is read whole by them with its tag, and its versions too, and every write of
 * theirs takes the document's tag as anyone's does: taken with the tag of what they read, refused without one and
 * refused with a tag of a version since replaced. A steward of another area reads it no more than any member.
 */
final class StewardReadsTest extends AttachedDocumentsTestCase
{
    public function test_a_steward_reads_a_document_they_write_for_a_set_they_are_not_in_and_its_versions(): void
    {
        $area = $this->newArea();
        $certification = $this->certificationIn($area);
        $document = $this->procedure(self::holdersOf($certification));
        $this->carriedBy($certification, [$document]);
        [, $steward] = $this->stewardOf(HoldingLimitType::Area, $area->public_id);
        [, $elsewhere] = $this->stewardOf(HoldingLimitType::Area, $this->newArea()->public_id);
        $path = self::pathOf($document);

        $read = $this->callOperation('GET', $path, headers: $steward)->assertStatus(200)->assertJsonPath('yours.mayChange', true)->assertJsonPath('body', "Check the guard.\n");
        $this->callOperation('GET', $path.'/versions', headers: $steward)->assertStatus(200)->assertJsonCount(1, 'items');
        $this->callOperation('GET', $path.'/versions/1', headers: $steward)->assertStatus(200);

        $this->assertNotNull($read->headers->get('ETag'));
        $this->callOperation('GET', $path, headers: $elsewhere)->assertStatus(403)->assertJsonPath('error.code', 'audienceExcludes');
        $this->callOperation('GET', $path.'/versions', headers: $elsewhere)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
    }

    public function test_a_steward_s_write_takes_the_document_s_tag_and_is_refused_without_it_or_with_a_stale_one(): void
    {
        $area = $this->newArea();
        $certification = $this->certificationIn($area);
        $document = $this->procedure(self::holdersOf($certification));
        $this->carriedBy($certification, [$document]);
        [, $steward] = $this->stewardOf(HoldingLimitType::Area, $area->public_id);
        $path = self::pathOf($document);
        $stale = $this->withTagOf($path, $steward);

        $this->publish($path, ['title' => 'Procedure', 'body' => "Check the guard twice.\n"], $this->withTagOf($path, $steward))->assertStatus(201);
        $without = $this->callOperation('POST', $path.'/versions', ['title' => 'Procedure', 'body' => "Without a tag.\n"], [...$steward, 'Idempotency-Key' => 'version-'.$this->ids->next()->value]);
        $old = $this->callOperation('PATCH', $path, ['audience' => ['set' => 'goodStanding']], $stale);

        $without->assertStatus(428);
        $old->assertStatus(412);
        $this->assertSame(2, $this->current($document)->number);
    }
}

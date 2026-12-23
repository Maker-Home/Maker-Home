<?php

declare(strict_types=1);

namespace Tests\Feature\Documents;

use App\Enums\Catalogue\HoldingLimitType;

/**
 * A steward reads what they write, whole and with its tag, and every write of theirs takes the document's tag as
 * anyone's does (CNT-2, CNT-7, API-26).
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
        $this->callOperation('GET', $path.'/versions', headers: $elsewhere)->assertStatus(403)->assertJsonPath('error.code', 'audienceExcludes');
    }
}

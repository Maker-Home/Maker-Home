<?php

declare(strict_types=1);

namespace Tests\Feature\Documents;

use App\Enums\PeopleSets\PeopleSetKey;
use App\Support\Api\PathRecords;
use App\Support\Documents\DocumentFileForAudience;
use App\Support\Documents\MissingDocumentFile;
use App\Support\PeopleSets\PeopleSetChoice;

/**
 * A document's file is a part of its document (docs/design.md SEC-10, CNT-3): a file of another document is
 * answered as an id of none, so a caller who reached one document learns nothing of another's files.
 */
final class DocumentFilePartTest extends DocumentsTestCase
{
    public function test_a_file_of_one_document_is_none_under_another_and_the_operation_answers_it(): void
    {
        $owner = $this->documents->document();
        [$file] = $this->documents->file($owner);

        $this->assertNotNull($this->partUnder('documentId', $owner->public_id, 'documentFileId', $file->public_id));
        $this->assertInstanceOf(MissingDocumentFile::class, $this->partUnder('documentId', $this->documents->document()->public_id, 'documentFileId', $file->public_id));
    }

    public function test_a_file_of_another_document_under_a_document_shown_to_a_set_holds_no_file_as_an_id_of_none_does(): void
    {
        [$file] = $this->documents->file($this->documents->document());
        $shown = $this->documents->document(new PeopleSetChoice(PeopleSetKey::GoodStanding));

        $anothers = $this->partUnder('documentId', $shown->public_id, 'documentFileId', $file->public_id);
        $none = $this->partUnder('documentId', $shown->public_id, 'documentFileId', $this->ids->next()->value);

        // The public read judges its document in its own code, after the path: the file is looked for only then.
        $this->assertInstanceOf(DocumentFileForAudience::class, $anothers);
        $this->assertInstanceOf(DocumentFileForAudience::class, $none);
        $this->assertSame([null, $shown->id], [$anothers->file, $anothers->document?->id]);
        $this->assertSame([null, $shown->id], [$none->file, $none->document?->id]);
    }

    /**
     * A part resolved under a parent, each as the path resolves it.
     *
     * @param  string  $parent  The parent's parameter.
     * @param  string  $parentId  The parent's id.
     * @param  string  $part  The part's parameter.
     * @param  string  $partId  The part's id.
     */
    private function partUnder(string $parent, string $parentId, string $part, string $partId): ?object
    {
        $resolvers = $this->app->make(PathRecords::class);
        $resolved = $resolvers->resolverFor($parent)->resolve($parentId, []) ?? throw new \LogicException("No record for {$parent}.");

        return $resolvers->resolverFor($part)->resolve($partId, [$parent => $resolved]);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature\Documents;

use App\Services\Documents\AttachedDocuments;
use App\Services\Documents\DocumentFiles;
use App\Support\ActedBy;
use App\Support\Documents\DocumentFileName;
use App\Support\Refusal;

/** A document holds at most as many files as a thing carries documents, and a file put at a name it has still replaces that one (CNT-3). */
final class DocumentFilesMostTest extends DocumentsTestCase
{
    public function test_a_file_at_a_new_name_past_the_most_is_refused_and_one_at_a_name_it_has_replaces_it(): void
    {
        $document = $this->documents->document();
        for ($made = 0; $made < AttachedDocuments::MOST; $made++) {
            $this->documents->file($document, "page-{$made}.png");
        }
        $files = $this->app->make(DocumentFiles::class);

        $refused = $files->put($document, new DocumentFileName('one-more.png'), $this->content(), ActedBy::system(), null);
        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame('A document can hold at most 20 files. Remove one before you add another.', $refused->message);
        $this->assertIsArray($files->put($document, new DocumentFileName('page-0.png'), $this->content(), ActedBy::system(), null));
        $this->assertCount(AttachedDocuments::MOST, $files->of($document));
    }

    /** A picture to put, as a stream. */
    private function content(): \SplTempFileObject
    {
        $content = new \SplTempFileObject;
        $content->fwrite($this->picture());
        $content->rewind();

        return $content;
    }
}

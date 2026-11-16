<?php

declare(strict_types=1);

namespace Tests\Feature\Pages;

use App\Contracts\People\PersonMerger;
use App\Models\Pages\Page;
use App\Models\Pages\PageFile;
use App\Models\Pages\PageVersion;
use App\Models\Pages\PageVersionFile;
use App\Models\People\Person;
use App\Services\Files\StoredFiles;
use App\Services\Pages\PageFiles;
use App\Support\Audit\AuditPathViolation;
use Illuminate\Support\Facades\DB;
use Tests\Support\Audit\AuditedModelCensus;

/**
 * The pages part's records pass the audit census (docs/design.md AUD-9, R51); a version of a page, and
 * what files it held, is kept as it was written (CNT-4), never changed and never removed, but for a merge moving the person who made
 * it, through the audit path (MEM-14); and a page that holds a file is never deleted around its files
 * (decision 51 of the plan).
 */
final class PagesCensusTest extends PagesTestCase
{
    /** The part's records. */
    private const array MODELS = [Page::class, PageVersion::class, PageFile::class, PageVersionFile::class];

    /** The part's record tables. */
    private const array TABLES = ['pages', 'page_versions', 'page_files', 'page_version_files'];

    public function test_every_pages_model_declares_every_column_and_reference(): void
    {
        foreach (self::MODELS as $model) {
            $this->assertContains($model, AuditedModelCensus::applicationModels());
        }
        $this->assertSame([], AuditedModelCensus::findings(self::MODELS));
    }

    public function test_no_pages_table_has_a_default_or_a_foreign_key_that_acts(): void
    {
        foreach (self::TABLES as $table) {
            $this->assertContains($table, AuditedModelCensus::recordTables());
        }
        $this->assertSame([], AuditedModelCensus::tableFindings(self::TABLES));
    }

    public function test_a_version_is_never_changed_or_removed(): void
    {
        $page = $this->pages->page(null, 'The words as written.');
        $version = $this->stored(PageVersion::class)->where('page_id', $page->id)->firstOrFail();

        $version->setAttribute('body', 'Other words.');
        $this->assertThrows(static fn (): bool => DB::transaction(static fn (): bool => $version->save()), AuditPathViolation::class);
        $this->assertThrows(static fn (): ?bool => DB::transaction(static fn (): ?bool => $version->delete()), AuditPathViolation::class);

        $this->assertSame('The words as written.', $this->stored(PageVersion::class)->whereKey($version->id)->value('body'));
    }

    public function test_what_a_version_held_is_never_changed_or_removed(): void
    {
        $page = $this->pages->page();
        $this->pages->file($page, 'kept.png');
        $held = $this->stored(PageVersionFile::class)->where('name', 'kept.png')->whereIn('page_version_id', $this->stored(PageVersion::class)->where('page_id', $page->id)->select('id'))->firstOrFail();

        $held->setAttribute('name', 'other.png');
        $this->assertThrows(static fn (): bool => DB::transaction(static fn (): bool => $held->save()), AuditPathViolation::class);
        $this->assertThrows(static fn (): ?bool => DB::transaction(static fn (): ?bool => $held->delete()), AuditPathViolation::class);

        $this->assertSame('kept.png', $this->stored(PageVersionFile::class)->whereKey($held->id)->value('name'));
    }

    public function test_a_page_that_holds_a_file_is_not_deleted_around_it(): void
    {
        $page = $this->pages->page();
        $this->pages->file($page);

        $this->assertThrows(static fn (): ?bool => DB::transaction(static fn (): ?bool => $page->delete()), \LogicException::class);

        $this->assertSame(1, $this->stored(Page::class)->whereKey($page->id)->count());
        $this->assertCount(1, $this->app->make(StoredFiles::class)->of(PageFiles::PURPOSE, $page));
    }

    public function test_a_merge_moves_the_person_who_made_a_version_and_nothing_else(): void
    {
        $maker = $this->people->person();
        $kept = $this->people->person();
        $page = $this->pages->page(null, 'Made by hand.', $maker);
        $version = $this->stored(PageVersion::class)->where('page_id', $page->id)->firstOrFail();

        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $maker));

        $stored = $this->stored(PageVersion::class)->whereKey($version->id)->firstOrFail();
        $this->assertSame([$kept->id, 'Made by hand.'], [$stored->made_by_person_id, $stored->body]);
        $this->assertSame(1, DB::table('audit_entries')->where('record_type', 'pageVersion')->where('record_public_id', $version->public_id)->where('action', 'updated')->count());
    }
}

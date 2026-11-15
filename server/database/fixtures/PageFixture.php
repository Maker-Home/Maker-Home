<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Contracts\RandomSource;
use App\Models\Files\StoredFile;
use App\Models\Pages\Page;
use App\Models\Pages\PageFile;
use App\Models\People\Person;
use App\Services\Pages\PageBook;
use App\Services\Pages\PageFiles;
use App\Support\Files\FileRefused;
use App\Support\Pages\PageFileName;
use App\Support\Pages\PageWriting;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\Refusal;

/**
 * Pages and their files for tests (docs/codingStandards.md, Tests), built through the pages part's
 * services as an operation would build them, never by writing rows.
 *
 * Every page's title carries a random tail, so what one test makes never meets what another made. The
 * caller sets who is acting, and for a file, the storage plugin in use.
 */
final readonly class PageFixture
{
    /** A PNG's first bytes, which a picture begins with. */
    public const string PNG = "\x89PNG\r\n\x1A\n\0\0\0\rIHDR";

    /**
     * @param  PageBook  $book  The pages.
     * @param  PageFiles  $files  Their files.
     * @param  RandomSource  $random  The tail of every title.
     */
    public function __construct(
        private PageBook $book,
        private PageFiles $files,
        private RandomSource $random,
    ) {}

    /**
     * A page for a set of people, or for everyone.
     *
     * @param  ?PeopleSetChoice  $audience  Who it is for; null for everyone.
     * @param  string  $body  What it says.
     * @param  ?Person  $by  Who made it; null for a key.
     *
     * @throws \LogicException When the audience names nothing on record.
     */
    public function page(?PeopleSetChoice $audience = null, string $body = "# Sample\n\nA sample page.", ?Person $by = null): Page
    {
        $page = $this->book->create(new PageWriting('Sample page '.bin2hex($this->random->bytes(4)), $body, $audience), $by);
        if ($page instanceof Refusal) {
            throw new \LogicException("The sample page was refused: {$page->devMessage}");
        }

        return $page;
    }

    /**
     * A picture put on a page at a name.
     *
     * @param  Page  $page  The page.
     * @param  string  $name  The name.
     * @param  ?string  $bytes  What it holds; a small PNG when null.
     * @return array{0: PageFile, 1: StoredFile}
     *
     * @throws \LogicException When the file is refused.
     */
    public function file(Page $page, string $name = 'picture.png', ?string $bytes = null): array
    {
        $content = new \SplTempFileObject;
        $content->fwrite($bytes ?? self::PNG.$this->random->bytes(500));
        $content->rewind();
        $put = $this->files->put($page, new PageFileName($name), $content, null);
        if ($put instanceof FileRefused || $put instanceof Refusal) {
            throw new \LogicException('The sample file was refused.');
        }

        return $put;
    }
}

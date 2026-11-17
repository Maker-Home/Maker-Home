<?php

declare(strict_types=1);

namespace Tests\Unit\Samples;

use Database\Fixtures\AccessBenchFixture;
use Database\Fixtures\Samples\SampleSetWords;
use PHPUnit\Framework\TestCase;

/**
 * The organization's words stay in one place ({@see SampleSetWords}): its name, the name of each area
 * events are held in that the access bench does not make, and each course's and event's title, stand in no file of the server's code, its tests outside the sample set's own
 * folders, its fixtures outside the sample set's folder, the reference frontend or the browser tests.
 */
final class SampleWordsTest extends TestCase
{
    /** The folders searched, from the repository's root. */
    private const array SEARCHED = ['server/app', 'server/tests', 'server/database/fixtures', 'server/routes', 'server/resources', 'referenceFrontend', 'tests/e2e'];

    /** The folders left out, from the repository's root: the sample set's own, and what is installed or left by a run. */
    private const array LEFT_OUT = [
        'server/database/fixtures/Samples/', 'server/tests/Unit/Samples/', 'server/tests/Feature/Samples/',
        'referenceFrontend/vendor/', 'referenceFrontend/storage/', 'referenceFrontend/bootstrap/cache/', 'referenceFrontend/tests/coverage/', 'referenceFrontend/tests/testLog',
        'server/tests/coverage/', 'server/tests/testLog', 'tests/e2e/node_modules/', 'tests/e2e/runs/', 'tests/e2e/report/', 'tests/e2e/serverLog', 'tests/e2e/frontendLog',
    ];

    public function test_the_organizations_words_stand_in_no_other_file(): void
    {
        $root = dirname(__DIR__, 4);
        $words = [SampleSetWords::ORGANIZATION['name'], SampleSetWords::RETIRED_AREA, ...array_values(array_diff(SampleSetWords::EVENT_AREAS, [SampleSetWords::BUILDING, ...array_keys(AccessBenchFixture::PLACES)])), ...array_column(SampleSetWords::COURSES, 0), ...array_column(SampleSetWords::EVENTS, 'title')];
        $home = (string) file_get_contents($root.'/server/database/fixtures/Samples/SampleSetWords.php');
        foreach ($words as $word) {
            $this->assertStringContainsString($word, $home, 'The search looks for the words as the data class writes them.');
        }

        $found = [];
        foreach (self::SEARCHED as $folder) {
            foreach ($this->files($root, $folder) as $relative) {
                $text = (string) file_get_contents($root.'/'.$relative);
                foreach ($words as $word) {
                    if (str_contains($text, $word)) {
                        $found[] = "{$relative}: {$word}";
                    }
                }
            }
        }

        $this->assertSame([], $found);
    }

    /**
     * Every text file under a folder, from the repository's root, but those left out.
     *
     * @param  string  $root  The repository's root.
     * @param  string  $folder  The folder, from the root.
     * @return list<string>
     */
    private function files(string $root, string $folder): array
    {
        if (! is_dir($root.'/'.$folder)) {
            return [];
        }
        $files = [];
        $walk = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root.'/'.$folder, \FilesystemIterator::SKIP_DOTS));
        foreach ($walk as $file) {
            if (! $file instanceof \SplFileInfo || ! $file->isFile() || ! preg_match('/\.(php|js|ts|json|css|html|md)$/', $file->getFilename())) {
                continue;
            }
            $relative = substr($file->getPathname(), strlen($root) + 1);
            foreach (self::LEFT_OUT as $out) {
                if (str_starts_with($relative, $out)) {
                    continue 2;
                }
            }
            $files[] = $relative;
        }

        return $files;
    }
}

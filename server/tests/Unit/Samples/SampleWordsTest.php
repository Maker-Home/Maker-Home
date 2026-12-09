<?php

declare(strict_types=1);

namespace Tests\Unit\Samples;

use Database\Fixtures\AccessBenchFixture;
use Database\Fixtures\Samples\CertificationSamples;
use Database\Fixtures\Samples\SampleSetWords;
use PHPUnit\Framework\TestCase;

/**
 * The organization's words stay in one place ({@see SampleSetWords}): its name, the name of each area
 * events are held in that the access bench does not make, and each course's and event's title, stand in no file of the server's code, its tests outside the sample set's own
 * folders, its fixtures outside the sample set's folder, the reference frontend or the browser tests. Every
 * name the sample set finds its records by ({@see self::names()}) stands in none of them but the browser tests,
 * so a test takes the name from the sample set's constant and never makes a record a later load of the set refuses.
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

    /** The folder of the browser tests, from the repository's root. */
    private const string BROWSER_TESTS = 'tests/e2e/';

    /** The access bench's file, which names its tools: a sample certification is named for the tool it is for. */
    private const string BENCH = 'server/database/fixtures/AccessBenchFixture.php';

    public function test_the_organizations_words_stand_in_no_other_file(): void
    {
        $root = dirname(__DIR__, 4);
        $words = [SampleSetWords::ORGANIZATION['name'], SampleSetWords::RETIRED_AREA, ...array_values(array_diff(SampleSetWords::EVENT_AREAS, [SampleSetWords::BUILDING, ...array_keys(AccessBenchFixture::PLACES)])), ...array_column(SampleSetWords::COURSES, 0), ...array_column(SampleSetWords::EVENTS, 'title')];
        $names = self::names();
        $home = (string) file_get_contents($root.'/server/database/fixtures/Samples/SampleSetWords.php').(string) file_get_contents($root.'/server/database/fixtures/Samples/CertificationSamples.php');
        foreach ([...$words, ...$names] as $word) {
            $this->assertStringContainsString($word, $home, 'The search looks for the words as the data classes write them.');
        }

        $tools = [...array_merge(...array_values(array_merge(...array_values(AccessBenchFixture::PLACES)))), AccessBenchFixture::LASER];
        $found = [];
        foreach (self::SEARCHED as $folder) {
            foreach ($this->files($root, $folder) as $relative) {
                $text = (string) file_get_contents($root.'/'.$relative);
                // The browser tests run on the sample set, and find its records by their names.
                foreach (str_starts_with($relative, self::BROWSER_TESTS) ? $words : [...$words, ...$names] as $word) {
                    if (str_contains($text, $word) && ! ($relative === self::BENCH && in_array($word, $tools, true))) {
                        $found[] = "{$relative}: {$word}";
                    }
                }
            }
        }

        $this->assertSame([], $found);
    }

    /**
     * Every name the sample set finds its records by: its items', donations', plans', certifications' and
     * door readers'. The orientation's certification is left out, since Orientation is also the system's own
     * word on its screens: the onboarding's step and the joining funnel's row.
     *
     * @return list<string>
     */
    private static function names(): array
    {
        $certifications = array_column(array_diff_key(CertificationSamples::CERTIFICATIONS, ['orientation' => true]), 0);

        return [
            ...array_column(SampleSetWords::ITEMS, 0), ...array_column(SampleSetWords::SOLD_ONCE, 0), ...array_column(SampleSetWords::DONATIONS, 0),
            ...array_column(SampleSetWords::PLANS, 0), ...$certifications, SampleSetWords::MACHINE_SHOP_ACCESS[0],
            ...array_values(SampleSetWords::DOORS), ...array_values(SampleSetWords::LEGACY_DOORS),
        ];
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

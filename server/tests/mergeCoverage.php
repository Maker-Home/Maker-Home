<?php

/*
 * The one coverage report of a whole run whose integration suite ran as several runs beside each other
 * (docs/codingStandards.md, How tests are run): every `.cov` file under the given folder, at any depth, so
 * that a folder holding the runs of several slices merges as one, merged by PHPUnit's own code coverage
 * library, and written to the report's folder as HTML and as Cobertura XML, `cobertura.xml`, which the
 * README's coverage badge is read from. It runs where the code the coverage names
 * stands at the same paths: `mh test phpunit` where the runs ran, and the checks in a checkout of the same
 * commit.
 *
 * php tests/mergeCoverage.php <folder of .cov files> <report's folder>
 */

declare(strict_types=1);

use SebastianBergmann\CodeCoverage\Report\Facade;
use SebastianBergmann\CodeCoverage\Serialization\Merger;

require __DIR__.'/../vendor/autoload.php';

// The report reads every file of the code it covers, as PHPUnit's own run does under the configuration's limit.
ini_set('memory_limit', '-1');

$folder = $argv[1] ?? '';
$report = $argv[2] ?? '';
$files = [];
if ($folder !== '' && is_dir($folder)) {
    $found = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS));
    foreach ($found as $file) {
        if ($file instanceof SplFileInfo && $file->isFile() && $file->getExtension() === 'cov') {
            $files[] = $file->getPathname();
        }
    }
}
if ($report === '' || $files === []) {
    fwrite(STDERR, "mergeCoverage: no coverage files in '{$folder}', or no report folder given.\n");
    exit(1);
}
sort($files);
$merged = (new Merger)->merge(array_values(array_filter($files, static fn (string $file): bool => $file !== '')), false);
$coverage = Facade::fromSerializedData($merged);
$coverage->renderHtml($report);
$coverage->renderCobertura(rtrim($report, '/').'/cobertura.xml');

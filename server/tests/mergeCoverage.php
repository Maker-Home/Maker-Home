<?php

/*
 * The one coverage report of a whole run whose integration suite ran as several runs beside each other
 * (docs/codingStandards.md, How tests are run): every `.cov` file the runs wrote in the given folder,
 * merged by PHPUnit's own code coverage library, and written to the report's folder as HTML and as Cobertura XML,
 * `cobertura.xml`, the one format GitHub's code coverage reads. `mh test phpunit`
 * runs it where the runs ran, so the paths the coverage names are the paths of the code there.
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
$files = glob(rtrim($folder, '/').'/*.cov') ?: [];
if ($report === '' || $files === []) {
    fwrite(STDERR, "mergeCoverage: no coverage files in '{$folder}', or no report folder given.\n");
    exit(1);
}
sort($files);
$merged = (new Merger)->merge(array_values(array_filter($files, static fn (string $file): bool => $file !== '')), false);
$coverage = Facade::fromSerializedData($merged);
$coverage->renderHtml($report);
$coverage->renderCobertura(rtrim($report, '/').'/cobertura.xml');

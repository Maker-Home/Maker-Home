<?php

declare(strict_types=1);

namespace App\Console\Commands\Dev;

use App\Services\Contract\ContractFiles;
use App\Support\Database\RuntimeEnvironment;
use App\Support\Dev\TestResponseTags;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * `mh dev tag-test-responses`: gives every record a test scripts or reads its version tag, `etag`
 * (docs/design.md API-26), in the tests of both applications, `referenceFrontend/tests/` and
 * `server/tests/`, as {@see TestResponseTags} says, writing only what it adds. Every package that joins
 * the main line runs it over its own tests, and a second run changes nothing.
 *
 * With `--check` it writes nothing, and fails, naming each file, where a run would change one. It is
 * refused outside a developer's machine and the tests.
 *
 *     mh dev tag-test-responses
 *     mh dev tag-test-responses --check
 */
#[Signature('mh:dev:tag-test-responses
    {--check : Write nothing, and fail naming each file a run would change}')]
#[Description('Give every record the tests of both applications script or read its version tag. Refused in production')]
final class TagTestResponsesCommand extends Command
{
    /** The tests of each application, under the repository, and which rules they take. */
    private const array FOLDERS = ['referenceFrontend/tests' => 'frontend', 'server/tests' => 'server'];

    /**
     * Tag the tests' answers, or say which files a run would change.
     *
     * @param  RuntimeEnvironment  $environment  Where this runs: a developer's machine or a test run only.
     * @param  ContractFiles  $files  Where the contract and the repository are.
     */
    public function handle(RuntimeEnvironment $environment, ContractFiles $files): int
    {
        if (! $environment->isDevelopment()) {
            $this->error("mh dev tag-test-responses is refused outside a developer's machine and the tests ({$environment->name->value}). Nothing was changed.");

            return self::FAILURE;
        }
        $root = dirname($files->contractPath(), 2);
        $tags = new TestResponseTags(ContractFiles::read($files->contractPath()));
        $check = (bool) $this->option('check');
        $changed = [];
        foreach (self::FOLDERS as $folder => $rules) {
            $sources = [];
            foreach (self::phpFiles($root.'/'.$folder) as $path) {
                $sources[substr($path, strlen($root) + 1)] = (string) file_get_contents($path);
            }
            $written = $rules === 'frontend' ? $tags->frontend($sources) : $tags->server($sources);
            $records = 0;
            foreach ($written as $relative => [$source, $places]) {
                if ($source === $sources[$relative]) {
                    continue;
                }
                $changed[] = $relative;
                $records += $places;
                if (! $check) {
                    file_put_contents($root.'/'.$relative, $source);
                }
            }
            if (! $check) {
                $count = count(array_filter(array_keys($written), static fn (string $relative): bool => $written[$relative][0] !== $sources[$relative]));
                $this->line("{$folder}: {$count} file".($count === 1 ? '' : 's')." changed, {$records} place".($records === 1 ? '' : 's').' given a tag.');
            }
        }
        if ($check && $changed !== []) {
            $this->error('A run would change '.count($changed).' file'.(count($changed) === 1 ? '' : 's').': '.implode(', ', $changed).'. Run mh dev tag-test-responses.');

            return self::FAILURE;
        }
        if ($check) {
            $this->info('Every record the tests script or read carries its tag.');
        }

        return self::SUCCESS;
    }

    /**
     * The PHP files under a folder, in a fixed order.
     *
     * @param  string  $folder  The folder.
     * @return list<string>
     */
    private static function phpFiles(string $folder): array
    {
        if (! is_dir($folder)) {
            return [];
        }
        $found = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile() && $file->getExtension() === 'php') {
                $found[] = $file->getPathname();
            }
        }
        sort($found);

        return $found;
    }
}

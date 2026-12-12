<?php

declare(strict_types=1);

namespace Tests\Unit\Documents;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * A record kept as written is removed by its own rule from one place alone (docs/design.md AGR-1): the delete of a
 * version of a document, `DocumentRepository::deleteVersion()`, which checks under the document's lock that nobody has
 * signed the version and that it is not current. A call of `removeUnderRule()` anywhere else in the server's code
 * fails here, so no later change removes a version, or any other record kept as written, without that check.
 */
#[Group('rules')]
final class RemovedUnderRuleCallersTest extends TestCase
{
    /** The one method that may call it. */
    private const string CALLER = 'app/Services/Documents/DocumentRepository.php::deleteVersion';

    public function test_only_the_delete_of_a_version_removes_a_record_kept_as_written(): void
    {
        $root = dirname(__DIR__, 3);
        $calls = [];
        foreach (['app', 'plugins', 'database', 'routes'] as $folder) {
            if (! is_dir($root.'/'.$folder)) {
                continue;
            }
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root.'/'.$folder, \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                /** @var \SplFileInfo $file */
                if ($file->getExtension() !== 'php') {
                    continue;
                }
                $path = substr($file->getPathname(), strlen($root) + 1);
                $text = (string) file_get_contents($file->getPathname());
                if (preg_match_all('/->removeUnderRule\(/', $text, $found, PREG_OFFSET_CAPTURE) === 0) {
                    continue;
                }
                foreach ($found[0] as [, $at]) {
                    $calls[] = $path.'::'.self::methodAt($text, $at);
                }
            }
        }

        $this->assertSame([self::CALLER], $calls, 'removeUnderRule() is called from DocumentRepository::deleteVersion() alone.');
    }

    /**
     * The name of the method a place in a file's text falls in: the last one declared before it.
     *
     * @param  string  $text  The file's text.
     * @param  int  $at  The place, in bytes.
     */
    private static function methodAt(string $text, int $at): string
    {
        preg_match_all('/function\s+(\w+)\s*\(/', substr($text, 0, $at), $methods);

        return (string) (end($methods[1]) ?: '?');
    }
}

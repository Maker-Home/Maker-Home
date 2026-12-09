<?php

declare(strict_types=1);

namespace Tests\Unit\Production;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Production's preloading script (production/preload.php), run in a PHP of its own with the code cache on
 * and pointed at a small folder of the test's own, written just now, so the cache is told not to wait for
 * its files to age: it compiles every PHP file under the folders it is given, and a file it cannot read or
 * compile, or a folder that is not there, is skipped and counted without stopping it.
 */
final class PreloadTest extends TestCase
{
    /** The folder the test makes, removed after it. */
    private string $folder = '';

    #[\Override]
    protected function tearDown(): void
    {
        if ($this->folder !== '') {
            (new Process(['chmod', '-R', 'u+rwx', $this->folder]))->run();
            (new Process(['rm', '-rf', $this->folder]))->run();
        }
        parent::tearDown();
    }

    public function test_the_script_compiles_the_php_files_of_its_folders_and_skips_one_it_cannot_read_or_compile(): void
    {
        $this->folder = sys_get_temp_dir().'/preload-'.bin2hex(random_bytes(6));
        mkdir($this->folder.'/nested', 0o700, true);
        file_put_contents($this->folder.'/First.php', "<?php\n\nfinal class PreloadTestFirst {}\n");
        file_put_contents($this->folder.'/nested/Second.php', "<?php\n\nfinal class PreloadTestSecond {}\n");
        file_put_contents($this->folder.'/notes.txt', 'Not PHP.');
        file_put_contents($this->folder.'/Broken.php', "<?php\n\nfinal class {\n");
        // Unreadable, and broken besides, so an account that may read it anyway still cannot compile it.
        file_put_contents($this->folder.'/Unreadable.php', "<?php\n\nfinal class {\n");
        chmod($this->folder.'/Unreadable.php', 0o000);
        $log = $this->folder.'/error.log';

        $code = sprintf(
            'define("MAKERHOME_PRELOAD_FOLDERS", %s); require %s; echo json_encode(array_map("opcache_is_script_cached", %s));',
            var_export([$this->folder, $this->folder.'/missing'], true),
            var_export(dirname(__DIR__, 4).'/production/preload.php', true),
            var_export([$this->folder.'/First.php', $this->folder.'/nested/Second.php', $this->folder.'/Broken.php'], true),
        );
        $run = new Process([PHP_BINARY, '-d', 'opcache.enable=1', '-d', 'opcache.enable_cli=1', '-d', 'opcache.file_update_protection=0', '-d', 'log_errors=1', '-d', 'error_log='.$log, '-r', $code]);
        $run->run();

        $this->assertSame(0, $run->getExitCode(), $run->getErrorOutput());
        $this->assertSame('[true,true,false]', $run->getOutput(), 'The two PHP files are in the code cache and the broken one is not.');
        $this->assertStringContainsString("Preloaded the server's classes: 2 files compiled, 3 skipped.", (string) file_get_contents($log));
    }
}

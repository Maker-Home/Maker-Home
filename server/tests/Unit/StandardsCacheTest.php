<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tests\Support\Standards\Finding;
use Tests\Support\Standards\StandardsCache;
use Tests\Support\Standards\StandardsChecker;

/**
 * The standards test reads again only what changed: a file's entry stands while the file, every file a rule
 * read for it and the checker's rules are as they were, and a second run finds what the first found.
 */
final class StandardsCacheTest extends TestCase
{
    private string $root;

    #[\Override]
    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/standardsCache'.bin2hex(random_bytes(6));
        mkdir($this->root.'/server/app', 0775, true);
    }

    #[\Override]
    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->root));
    }

    public function test_a_second_run_finds_what_the_first_found_and_a_changed_file_is_read_again(): void
    {
        file_put_contents($this->root.'/server/app/Total.php', "<?php\n\ndeclare(strict_types=1);\n\nfinal class Total\n{\n    public function sum(\$value) { return \$value; }\n}\n");
        file_put_contents($this->root.'/server/app/Clean.php', "<?php\n\ndeclare(strict_types=1);\n");
        $checker = new StandardsChecker($this->root);

        $first = $this->lines($checker->check());
        $second = $this->lines($checker->check());
        file_put_contents($this->root.'/server/app/Clean.php', "<?php\n\nfinal class Clean {}\n");
        $third = $this->lines($checker->check());

        $this->assertNotSame([], $first);
        $this->assertFileExists($this->root.'/server/storage/framework/cache/standards/standards.cache');
        $this->assertSame($first, $second);
        $this->assertSame($this->sorted([...$first, 'server/app/Clean.php  -  strictTypes: the file does not declare strict_types=1']), $third);
    }

    public function test_an_entry_stands_only_while_its_file_what_it_rests_on_and_the_rules_are_as_they_were(): void
    {
        file_put_contents($this->root.'/server/app/Base.php', 'class Base {}');
        $folder = $this->root.'/cache';
        $hashes = ['server/app/Child.php' => 'child', 'server/app/Base.php' => 'base'];
        $details = ['findings' => [new Finding('server/app/Child.php', '-', 'propertyType', '$table has no type')], 'traits' => [], 'traitUsers' => [], 'clocks' => []];
        $cache = StandardsCache::open($folder, 'rules', $this->root);
        $cache->keepPhp('server/app/Child.php', 'child', $hashes, $details, ['files' => ['server/app/Base.php'], 'absent' => ['Tests\Unit\NoSuchClassAnywhere']]);
        $cache->save();

        $kept = StandardsCache::open($folder, 'rules', $this->root)->php('server/app/Child.php', 'child', $hashes);

        $this->assertEquals($details, $kept);
        $this->assertNull(StandardsCache::open($folder, 'rules', $this->root)->php('server/app/Child.php', 'changed', $hashes));
        $this->assertNull(StandardsCache::open($folder, 'rules', $this->root)->php('server/app/Child.php', 'child', [...$hashes, 'server/app/Base.php' => 'other']));
        $this->assertNull(StandardsCache::open($folder, 'other rules', $this->root)->php('server/app/Child.php', 'child', $hashes));
    }

    /**
     * Each finding as its line, in order.
     *
     * @param  list<Finding>  $findings  The findings.
     * @return list<string>
     */
    private function lines(array $findings): array
    {
        return $this->sorted(array_map(static fn (Finding $finding): string => $finding->line(), $findings));
    }

    /**
     * The lines in order.
     *
     * @param  list<string>  $lines  The lines.
     * @return list<string>
     */
    private function sorted(array $lines): array
    {
        sort($lines);

        return $lines;
    }
}

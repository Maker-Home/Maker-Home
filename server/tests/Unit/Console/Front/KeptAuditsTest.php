<?php

declare(strict_types=1);

namespace Tests\Unit\Console\Front;

use App\Console\Front\KeptAudits;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * A kept report of the check of the dependencies is fresh for a day while the lock files are as they were
 * (docs/codingStandards.md, Enforcement and review).
 */
final class KeptAuditsTest extends TestCase
{
    private string $checkout;

    public function test_a_kept_report_is_read_for_under_a_day_and_while_the_lock_files_are_unchanged(): void
    {
        (new KeptAudits($this->checkout, new MockClock))->keep('server', '{"advisories":[]}');
        $path = (new KeptAudits($this->checkout, new MockClock))->fresh('server');
        $this->assertNotNull($path);
        $keptAt = (int) filemtime($path);
        $at = fn (int $seconds): KeptAudits => new KeptAudits($this->checkout, new MockClock(new \DateTimeImmutable('@'.($keptAt + $seconds))));

        $this->assertSame($path, $at(KeptAudits::FRESH_SECONDS - 1)->fresh('server'), 'A day less a second after, it is fresh.');
        $this->assertSame('{"advisories":[]}', $at(KeptAudits::FRESH_SECONDS)->text('server'), 'What the front found fresh is read as given, whatever its age by then.');
        $this->assertNull($at(KeptAudits::FRESH_SECONDS)->fresh('server'), 'A day after, the audit asks again.');
        $this->assertNull($at(0)->fresh('frontend'), 'An audit with no report kept asks.');

        file_put_contents($this->checkout.'/tests/e2e/package-lock.json', '{"lockfileVersion":3,"changed":true}');
        $this->assertNull($at(0)->fresh('server'), 'A lock file changed, every audit asks again.');
        $at(0)->keep('browserTests', '{"vulnerabilities":{}}');
        $this->assertCount(1, glob($this->checkout.'/'.KeptAudits::FOLDER.'/*', GLOB_ONLYDIR) ?: [], 'What was kept for the old lock files is removed.');
    }

    #[\Override]
    protected function setUp(): void
    {
        $this->checkout = sys_get_temp_dir().'/keptAudits'.bin2hex(random_bytes(4));
        foreach (KeptAudits::LOCK_FILES as $file) {
            @mkdir(dirname($this->checkout.'/'.$file), 0700, true);
            file_put_contents($this->checkout.'/'.$file, '{"for":"'.$file.'"}');
        }
    }

    #[\Override]
    protected function tearDown(): void
    {
        $remove = static function (string $path) use (&$remove): void {
            if (is_dir($path) && ! is_link($path)) {
                array_map($remove, glob($path.'/{,.}[!.]*', GLOB_BRACE) ?: []);
                rmdir($path);
            } elseif (file_exists($path)) {
                unlink($path);
            }
        };
        $remove($this->checkout);
    }
}

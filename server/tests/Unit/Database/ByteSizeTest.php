<?php

declare(strict_types=1);

namespace Tests\Unit\Database;

use App\Support\Database\ByteSize;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A figure read as bytes, and bytes shown in the largest unit that fits.
 */
final class ByteSizeTest extends TestCase
{
    /**
     * Figures as a migration writes them, and their bytes.
     *
     * @return array<string, array{0: string|int, 1: int}>
     */
    public static function readableFigures(): array
    {
        return [
            'a whole number' => [3221225472, 3221225472],
            'bare digits are bytes' => ['4096', 4096],
            'gigabytes' => ['3GB', 3221225472],
            'one letter, any case' => ['3g', 3221225472],
            'a space before the unit' => ['512 MB', 536870912],
            'kilobytes' => ['1K', 1024],
            'terabytes' => ['2TB', 2199023255552],
            'bytes said in so many words' => ['10B', 10],
            'a decimal part' => ['1.5GB', 1610612736],
            'separators between digits' => ['3_221_225_472', 3221225472],
            'commas between digits' => ['1,024', 1024],
            'zero' => ['0', 0],
        ];
    }

    #[DataProvider('readableFigures')]
    public function test_a_figure_is_read_as_bytes(string|int $declared, int $bytes): void
    {
        $this->assertSame($bytes, ByteSize::parse($declared));
    }

    /**
     * Figures that must refuse the run.
     *
     * @return array<string, array{0: string|int}>
     */
    public static function unreadableFigures(): array
    {
        return [
            'an unknown unit' => ['3 GiB'],
            'words' => ['three gigabytes'],
            'empty' => [''],
            'a negative number' => [-1],
            'a negative text' => ['-3GB'],
            'past what can be held' => ['99999999999TB'],
        ];
    }

    #[DataProvider('unreadableFigures')]
    public function test_an_unreadable_figure_is_refused(string|int $declared): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ByteSize::parse($declared);
    }

    public function test_bytes_are_shown_in_the_largest_unit_that_fits(): void
    {
        $this->assertSame('2.5 GB', ByteSize::format(2684354560));
        $this->assertSame('-1 GB', ByteSize::format(-1073741824));
        $this->assertSame('512 B', ByteSize::format(512));
        $this->assertSame('1 KB', ByteSize::format(1024));
        $this->assertSame('unknown', ByteSize::format(null));
    }
}

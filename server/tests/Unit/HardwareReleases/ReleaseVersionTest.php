<?php

declare(strict_types=1);

namespace Tests\Unit\HardwareReleases;

use App\Support\HardwareReleases\ReleaseVersion;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A release's version is read as the reader reads it (docs/design.md HW-15): numbers with dots, at most 32
 * characters, ordered part by part as numbers with a missing part read as zero. The cases are the reader's
 * own (`referenceReader/internal/release`), and where PHP's `version_compare` orders two versions
 * otherwise, the reader's order holds.
 */
final class ReleaseVersionTest extends TestCase
{
    /**
     * Versions the reader signs, and those it does not.
     *
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function versions(): array
    {
        return [
            '0.3.0' => ['0.3.0', true],
            'one part' => ['7', true],
            'leading zeros' => ['00.04', true],
            '32 characters' => [str_repeat('1.', 15).'11', true],
            'dev' => ['dev', false],
            'a commit' => ['e3ff466e', false],
            'an empty part' => ['1..2', false],
            'empty' => ['', false],
            'a v before it' => ['v1.2', false],
            'a dot at the end' => ['1.2.', false],
            'a dot first' => ['.1', false],
            '33 characters' => [str_repeat('1.', 16).'1', false],
            'a line feed after it' => ["0.4.0\n", false],
            'a space' => ['0.4 ', false],
            'a sign' => ['+1.2', false],
        ];
    }

    #[DataProvider('versions')]
    public function test_only_numbers_with_dots_of_at_most_32_characters_are_a_version(string $version, bool $numbered): void
    {
        $this->assertSame($numbered, ReleaseVersion::numbered($version));
    }

    /**
     * Two versions and how the reader orders them.
     *
     * @return array<string, array{0: string, 1: string, 2: int}>
     */
    public static function orders(): array
    {
        return [
            'higher in the last part' => ['0.3.0', '0.2.9', 1],
            'a part of two digits' => ['0.10.0', '0.9.0', 1],
            'the same' => ['0.3.0', '0.3.0', 0],
            'lower' => ['0.3.0', '0.4.0', -1],
            'a missing part is zero' => ['0.4', '0.4.0', 0],
            'a missing part is lower than one' => ['0.4', '0.4.1', -1],
            'leading zeros' => ['0.04', '0.4', 0],
            'more parts' => ['1.0.0.1', '1', 1],
            'parts too large for an integer are the largest' => ['99999999999999999999', '99999999999999999998', 0],
            'a part too large is above any other' => ['99999999999999999999', '9223372036854775806', 1],
            'the largest integer itself' => ['9223372036854775807', '9223372036854775806', 1],
        ];
    }

    #[DataProvider('orders')]
    public function test_versions_are_ordered_part_by_part_as_numbers(string $first, string $second, int $order): void
    {
        $this->assertSame($order, ReleaseVersion::compare($first, $second));
        $this->assertSame(-$order, ReleaseVersion::compare($second, $first));
        $this->assertSame($order === 0, ReleaseVersion::comparable($first) === ReleaseVersion::comparable($second), 'Two versions are written alike exactly where they are one version.');
    }

    public function test_the_reader_s_order_holds_where_php_orders_otherwise(): void
    {
        $this->assertSame(-1, version_compare('0.4', '0.4.0'), 'PHP reads 0.4 as lower than 0.4.0.');
        $this->assertSame(0, ReleaseVersion::compare('0.4', '0.4.0'));
    }

    public function test_back_from_is_the_stated_version_as_it_stands_only_where_it_is_higher(): void
    {
        $this->assertSame(['0.4.0', '00.5', null, null, null, null, null, null], [
            ReleaseVersion::backFrom('0.4.0', '0.3.0'),
            ReleaseVersion::backFrom('00.5', '0.4'),
            ReleaseVersion::backFrom('0.4', '0.4.0'),
            ReleaseVersion::backFrom('0.2.0', '0.3.0'),
            ReleaseVersion::backFrom('dev', '0.3.0'),
            ReleaseVersion::backFrom('', '0.3.0'),
            ReleaseVersion::backFrom(null, '0.3.0'),
            ReleaseVersion::backFrom("0.4.0\n", '0.3.0'),
        ]);
    }

    public function test_a_version_is_written_one_way(): void
    {
        $this->assertSame(['0.4', '0.4', '0.4', '0', '10.0.1', '9223372036854775807'], [
            ReleaseVersion::comparable('0.4'),
            ReleaseVersion::comparable('0.4.0'),
            ReleaseVersion::comparable('00.04.0.0'),
            ReleaseVersion::comparable('0.0'),
            ReleaseVersion::comparable('10.0.01'),
            ReleaseVersion::comparable('99999999999999999999'),
        ]);
    }

    public function test_only_a_numbered_version_is_written_one_way(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        ReleaseVersion::comparable('dev');
    }
}

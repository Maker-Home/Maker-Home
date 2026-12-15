<?php

declare(strict_types=1);

namespace Tests\Unit\Sessions;

use App\Services\Sessions\PricingLevels;
use App\Services\Sessions\SessionLists;
use App\Services\Sessions\SessionRecords;
use App\Services\Sessions\SessionRepository;
use App\Services\Sessions\SessionRules;
use PHPUnit\Framework\TestCase;

/**
 * An event's prices, materials fee, length and seats are read in one place (docs/design.md EVT-1, EVT-2,
 * EVT-6, P6): a class's are its program's until it records what it ran at, so a read of an event's eight
 * columns anywhere but the reader ({@see SessionRules}), the writers ({@see SessionRepository}, {@see SessionRecords})
 * and the calendar's `free` filter ({@see SessionLists}) would answer a class with nothing, or with its
 * program's where it ran at its own. The model declares them, the programs part names its own columns
 * of the same names on a program, and the prices are a pricing level's, which its own reader and writer
 * name ({@see PricingLevels}).
 */
final class PricesAndSeatsReadOnceTest extends TestCase
{
    /** The eight columns, as code names them. */
    private const string COLUMNS = '/\b(seat_limit|member_price_amount|member_price_currency|nonmember_price_amount|nonmember_price_currency|materials_fee_amount|materials_fee_currency|length_seconds)\b/';

    /** The files that may name them, by their path under `app/`. */
    private const array ALLOWED = [
        'Models/Sessions/Session.php',
        'Services/Sessions/SessionRules.php',
        'Services/Sessions/SessionRepository.php',
        'Services/Sessions/SessionLists.php',
        // The writer of a session's record of what it ran at, which the reader answers from then on.
        'Services/Sessions/SessionRecords.php',
        // A program's own columns, which every session of it reads through the programs part.
        'Models/Programs/Program.php',
        'Services/Programs/Programs.php',
        'Services/Programs/ProgramResources.php',
        // A pricing level's own columns, which every session and program reads through its one reader (EVT-43).
        'Models/Sessions/PricingLevel.php',
        'Services/Sessions/PricingLevels.php',
    ];

    public function test_no_file_but_the_reader_the_writer_and_the_filter_reads_an_events_prices_and_seats(): void
    {
        $app = dirname(__DIR__, 3).'/app/';
        $found = [];
        $seen = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($app, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (! $file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $path = substr($file->getPathname(), strlen($app));
            if (preg_match(self::COLUMNS, (string) file_get_contents($file->getPathname())) === 1) {
                $seen[] = $path;
                if (! in_array($path, self::ALLOWED, true)) {
                    $found[] = $path;
                }
            }
        }

        $this->assertContains('Services/Sessions/SessionRules.php', $seen, 'The search reads the reader itself.');
        $this->assertSame([], $found, 'Read an event\'s prices, materials fee, length and seats through SessionRules.');
    }
}

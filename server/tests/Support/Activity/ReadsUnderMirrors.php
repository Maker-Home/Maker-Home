<?php

declare(strict_types=1);

namespace Tests\Support\Activity;

use App\Contracts\Activity\ActivitySource;
use App\Models\People\Person;
use App\Support\Activity\ActivityLine;
use App\Support\Api\MergedBound;

/**
 * Holds a source of activity to the mirrors of its bound (docs/design.md API-5): from a point at each of
 * the person's lines, under each mirror the source answers the lines newer than the point, oldest first,
 * and a limit keeps the oldest of them.
 */
trait ReadsUnderMirrors
{
    /**
     * Ask the source under every mirror from every line it gives, and hold each answer to the lines it
     * gives from the newest, turned round and kept to what is newer than the point.
     *
     * @param  ActivitySource  $source  The source, made for a caller who may see the person's lines.
     * @param  Person  $person  The person, who has at least two lines of it.
     */
    protected function assertReadsUnderMirrors(ActivitySource $source, Person $person): void
    {
        $whole = $source->listLines($person, MergedBound::newest(), 50);
        $this->assertGreaterThanOrEqual(2, count($whole), 'The person has lines to read back.');
        $oldestFirst = array_reverse($whole);
        foreach ($whole as $point) {
            $key = $point->recordId->value;
            $mirrors = [
                'after' => [MergedBound::after($point->at), static fn (ActivityLine $line): bool => $line->at > $point->at],
                'atOrAfter' => [MergedBound::atOrAfter($point->at), static fn (ActivityLine $line): bool => $line->at >= $point->at],
                'beforeLine' => [MergedBound::beforeLine($point->at, $key), static fn (ActivityLine $line): bool => $line->at > $point->at || ($line->at == $point->at && strcmp($line->recordId->value, $key) > 0)],
            ];
            foreach ($mirrors as $name => [$bound, $newer]) {
                $expected = self::described(array_values(array_filter($oldestFirst, $newer)));
                $this->assertSame($expected, self::described($source->listLines($person, $bound, 50)), $name.' from '.$key.': the newer lines, oldest first.');
                $this->assertSame(array_slice($expected, 0, 1), self::described($source->listLines($person, $bound, 1)), $name.' from '.$key.': the limit keeps the oldest.');
            }
        }
    }

    /**
     * Lines as text to compare: what happened, its moment and its record.
     *
     * @param  list<ActivityLine>  $lines  The lines.
     * @return list<string>
     */
    private static function described(array $lines): array
    {
        return array_map(static fn (ActivityLine $line): string => $line->what->value.' '.$line->at->format('Y-m-d H:i:s.u').' '.$line->recordId->value, $lines);
    }
}

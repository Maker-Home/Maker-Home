<?php

declare(strict_types=1);

namespace App\Console\Commands\Access;

use App\Services\AccessCards\AccessCardClashes;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Lists the access cards assigned now that have the same number as another once leading zeros and the
 * case of letters are ignored (docs/design.md ACC-4, ACC-6), the cards that stop the upgrade bringing each
 * card's digest to the number's one form. It only reads. Each line is a pair of cards by their ids, the
 * card assigned first and another of the same number, so an admin can unassign or replace one of each
 * pair by hand and run the upgrade again. It never prints a number, a digest or whose a card is.
 *
 *     mh access card-clashes
 */
#[Signature('mh:access:card-clashes')]
#[Description('List the access cards assigned now that have the same number as another, in pairs by their ids, never a number or whose')]
final class CardClashesCommand extends Command
{
    /**
     * List the pairs.
     *
     * @param  AccessCardClashes  $clashes  Finds them.
     */
    public function handle(AccessCardClashes $clashes): int
    {
        $pairs = $clashes->pairs();
        if ($pairs === []) {
            $this->info('No two access cards assigned now have the same number.');

            return self::SUCCESS;
        }
        $this->line(count($pairs).' pairs of access cards assigned now have the same number once leading zeros and the case of letters are ignored. Unassign or replace one card of each pair, then run the upgrade again:');
        foreach ($pairs as [$first, $other]) {
            $this->line("{$first} {$other}");
        }

        return self::SUCCESS;
    }
}

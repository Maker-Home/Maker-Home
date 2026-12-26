<?php

declare(strict_types=1);

namespace App\Http\Resources\LegacySubscriptions;

use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * The comparison of the legacy subscriptions for one payment plugin (MIG-35), worked out when it is read and stored nowhere (P6): the payments its company took over the time
 * read, as counted lines set beside the subscriptions on record of that plugin, and each difference between
 * the two. A line names nobody and is given whole. A difference about a person is given only to a caller
 * who may see that person's name and money, and one about a subscription no record here has only to a
 * caller who may also see the payments that matched no member; each difference left out is counted.
 */
#[Example(['pluginId' => 'Pm3xR7cV', 'readFrom' => '2030-04-04T18:30:00Z', 'readUntil' => '2030-05-04T18:30:00Z', 'differencesNotShown' => 0])]
final readonly class LegacySubscriptionComparison
{
    /**
     * @param  PublicId  $pluginId  The plugin whose payment company runs the subscriptions.
     * @param  \DateTimeInterface  $readFrom  The first moment of the time read at the payment company.
     * @param  \DateTimeInterface  $readUntil  The moment after the last of it: when it was read.
     * @param  ?LegacySubscriptionComparisonRefusal  $readRefused  Why the payment company's payments could not be
     *                                                             read, with no lines and no differences; null where they were.
     * @param  list<LegacySubscriptionComparisonLine>  $lines  The counts at the payment company and on record, in the order of their measures.
     * @param  list<LegacySubscriptionDifference>  $differences  Each difference, by its type, then by the person's name, then by the payment company's id.
     * @param  int  $differencesNotShown  How many differences were left out, about people or payers the caller may not be given.
     */
    public function __construct(
        public PublicId $pluginId,
        public \DateTimeInterface $readFrom,
        public \DateTimeInterface $readUntil,
        public ?LegacySubscriptionComparisonRefusal $readRefused,
        public array $lines,
        public array $differences,
        public int $differencesNotShown,
    ) {}
}

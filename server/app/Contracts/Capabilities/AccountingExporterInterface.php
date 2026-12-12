<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Integrations\AccountingExporterAbility;
use App\Support\Refusal;

/**
 * The `accountingExporterInterface` capability (docs/design.md section 6.2, PAY-15): posts each record of
 * money to an accounting package, once it is recorded. What is posted, when, and whether it waits is the
 * core's: it works out what waits from the records, keeps a posting for each, and retries. The plugin posts
 * one record when told, and first looks for an earlier try's object by the record's reference, so nothing is
 * posted twice. Reading the entries a payment company's own connection wrote, and the balances of the clearing
 * accounts, are its declared abilities ({@see AccountingExporterAbility}).
 *
 * A refusal with code `needsPerson` says a person must mend something first, in the books' own words: a
 * mapping that is unset or gone there, a vendor to pick, a connection to make again. One with code `goneThere`
 * says the object a void would take back was deleted there. One with code `unavailable` may pass at a later try.
 */
interface AccountingExporterInterface extends PluginInterface
{
    /** The contract's version (INT-12). */
    public const string VERSION = '2';

    /**
     * Whose sales and refunds it posts, and from when (QBO-8), from its settings and its store alone.
     */
    public function scope(): AccountingScope;

    /**
     * Post one record: find an earlier try's object by the record's reference and answer it, or make it.
     * A void takes back the object its record's posting made, and answers done where that is already gone.
     *
     * @param  AccountingRecord  $record  The record.
     * @return AccountingPosted|Refusal A refusal with code `needsPerson`, `goneThere` or `unavailable`.
     */
    public function post(AccountingRecord $record): AccountingPosted|Refusal;

    /**
     * Whether an object a posting made is still in the books, asked before it is posted again (QBO-5).
     *
     * @param  AccountingVoided  $posted  The object.
     * @return bool|Refusal A refusal with code `unavailable` when the books cannot be asked now.
     */
    public function exists(AccountingVoided $posted): bool|Refusal;

    /**
     * The entries a payment company's own connection wrote in its clearing account over a period (QBO-9).
     * Only a plugin that declares it reconciles a feed is asked.
     *
     * @param  string  $paymentPlugin  The payment plugin's name.
     * @param  string  $from  The first day, `Y-m-d`.
     * @param  string  $to  The last day, `Y-m-d`.
     * @return list<AccountingFeedEntry>|Refusal A refusal with code `notFound` where it reads no feed of that company,
     *                                           as one with no clearing account mapped; `unavailable` when the books cannot be asked now.
     */
    public function listFeed(string $paymentPlugin, string $from, string $to): array|Refusal;

    /**
     * The balance of each clearing account of a payment company whose sales it posts (QBO-8). Only a plugin
     * that declares it reports balances is asked.
     *
     * @return list<AccountingBalance>|Refusal A refusal with code `unavailable` when the books cannot be asked now.
     */
    public function listBalances(): array|Refusal;
}

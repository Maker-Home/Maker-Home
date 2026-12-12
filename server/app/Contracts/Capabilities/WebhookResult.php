<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Support\Integrations\PaymentFields;

/**
 * What a receiver did with a webhook (docs/design.md INT-9), and, for a payment plugin, what the webhook
 * reports (INT-16, section 8.2): the reports are answered here and never handed to the core by the
 * plugin itself. The worker that handled the webhook gives them to the core's {@see PaymentReports} and
 * {@see SubscriptionReports} after the plugin's guarded call has returned, in the same transaction and
 * with the plugin's name, so a report is always of the plugin whose webhook was verified, and the core's
 * own work on it is neither timed nor faulted as the plugin's.
 */
final readonly class WebhookResult
{
    /** The most reports one webhook carries. */
    public const int MAX_REPORTS = 50;

    /**
     * @param  string  $summary  What it did, in words that carry no secret and nothing personal, for the log:
     *                           short plain words that hold no card number ({@see PaymentFields::isWords()}).
     * @param  list<PaymentReport|SubscriptionReport>  $reports  What the webhook reports, in the order the core is to take them; none for a webhook of any other capability.
     *
     * @throws PluginNonsense When the summary is not short plain words, or a report is not one of those, or there are too many.
     */
    public function __construct(
        public string $summary,
        public array $reports = [],
    ) {
        if (! PaymentFields::isWords($summary)) {
            throw new PluginNonsense('A handled webhook says what it did in at most '.PaymentFields::WORDS_MAX_LENGTH.' characters of plain words, holding no card number.');
        }
        if (count($reports) > self::MAX_REPORTS || ! self::areReports($reports)) {
            throw new PluginNonsense('A handled webhook answers at most '.self::MAX_REPORTS.' reports, each a payment\'s or a subscription\'s.');
        }
    }

    /**
     * Whether what a plugin gave is a list of reports and nothing else, whatever its types claim.
     *
     * @param  array<array-key, mixed>  $reports  What it gave.
     */
    private static function areReports(array $reports): bool
    {
        return array_is_list($reports) && array_filter($reports, static fn (mixed $report): bool => ! $report instanceof PaymentReport && ! $report instanceof SubscriptionReport) === [];
    }
}

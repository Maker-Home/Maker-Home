<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

/**
 * A problem with a plugin's settings that stops it doing part of its work, which only an admin can put
 * right (docs/design.md INT-6, INT-4): a payment company that does not let the plugin read its payouts
 * until a setting there is turned on, say. The plugin reports it ({@see PluginFactReporter::problems()})
 * from what it keeps, and its page shows it as a problem in the plugin's own words: what cannot be done,
 * and what to change. It names a setting, never its value, and never a key. A problem is no state of the
 * plugin, which is on or off whatever it reports (INT-15).
 */
final readonly class PluginProblem
{
    /** The most characters the title has. */
    public const int TITLE_MAX_LENGTH = 80;

    /** The most characters the detail has. */
    public const int DETAIL_MAX_LENGTH = 300;

    /** The most problems a plugin reports. */
    public const int MOST = 3;

    /**
     * @param  string  $title  What cannot be done, in plain words, such as "Payouts can't be read".
     * @param  string  $detail  Why, and what to change, and where, in plain words.
     * @param  ?\DateTimeImmutable  $since  When the plugin last met it; null for none.
     *
     * @throws PluginNonsense When the title or the detail is empty or too long.
     */
    public function __construct(
        public string $title,
        public string $detail,
        public ?\DateTimeImmutable $since = null,
    ) {
        if (trim($title) === '' || mb_strlen($title) > self::TITLE_MAX_LENGTH) {
            throw new PluginNonsense('A problem has a title of at most '.self::TITLE_MAX_LENGTH.' characters.');
        }
        if (trim($detail) === '' || mb_strlen($detail) > self::DETAIL_MAX_LENGTH) {
            throw new PluginNonsense('A problem has a detail of at most '.self::DETAIL_MAX_LENGTH.' characters.');
        }
    }
}

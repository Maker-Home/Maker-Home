<?php

declare(strict_types=1);

namespace App\Support\Admin\Home;

use App\Enums\Tone;

/**
 * One change of the admin home's What's new band (docs/design.md QUE-1): its commit's prefix and the
 * sentences its Changelog trailer or note gives for an admin.
 */
final readonly class ChangelogEntry
{
    /** The prefixes a commit's subject may carry, in the order a day draws them, to the tone of their badge. */
    public const array TYPES = ['New' => Tone::Success, 'Fixed' => Tone::Info, 'Update' => Tone::Neutral, 'Dev' => Tone::Neutral];

    /**
     * @param  string  $type  The commit's prefix: a key of {@see TYPES}.
     * @param  string  $text  What changed, for an admin.
     */
    public function __construct(
        public string $type,
        public string $text,
    ) {}

    /**
     * The tone the prefix's badge is drawn in.
     */
    public function tone(): Tone
    {
        return self::TYPES[$this->type] ?? Tone::Neutral;
    }
}

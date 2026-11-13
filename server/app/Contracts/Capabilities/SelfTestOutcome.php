<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

/**
 * What a provider's own test found (docs/design.md ADM-4).
 */
final readonly class SelfTestOutcome
{
    /** The most characters the detail has. */
    public const int DETAIL_MAX_LENGTH = 1000;

    /**
     * @param  bool  $passed  Whether the outside system answered as it should with these settings.
     * @param  string  $detail  What it found, in words, for an admin. It carries no secret.
     *
     * @throws ProviderNonsense When the detail is empty or too long.
     */
    public function __construct(
        public bool $passed,
        public string $detail,
    ) {
        if (trim($detail) === '' || mb_strlen($detail) > self::DETAIL_MAX_LENGTH) {
            throw new ProviderNonsense('A test says what it found, in at most '.self::DETAIL_MAX_LENGTH.' characters.');
        }
    }
}

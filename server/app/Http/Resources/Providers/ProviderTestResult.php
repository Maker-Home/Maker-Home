<?php

declare(strict_types=1);

namespace App\Http\Resources\Providers;

use App\Contracts\Capabilities\SelfTestOutcome;

/**
 * What a provider's own test found, as the API gives it (docs/design.md ADM-4).
 */
final readonly class ProviderTestResult
{
    /**
     * @param  bool  $passed  Whether it passed.
     * @param  string  $detail  What the test found, in words. It carries no secret.
     */
    public function __construct(
        public bool $passed,
        public string $detail,
    ) {}

    /**
     * The answer for a test's outcome.
     *
     * @param  SelfTestOutcome  $outcome  The outcome.
     */
    public static function of(SelfTestOutcome $outcome): self
    {
        return new self($outcome->passed, $outcome->detail);
    }
}

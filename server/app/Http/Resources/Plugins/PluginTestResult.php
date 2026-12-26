<?php

declare(strict_types=1);

namespace App\Http\Resources\Plugins;

use App\Contracts\Capabilities\SelfTestResult;
use App\Support\Contract\Example;

/**
 * What a plugin's own test found, as the API gives it (ADM-4).
 */
#[Example(['passed' => true, 'detail' => 'Reached the payment company with the key given.'])]
final readonly class PluginTestResult
{
    /**
     * @param  bool  $passed  Whether it passed.
     * @param  string  $detail  What the test found, in words. It carries no secret.
     */
    public function __construct(
        public bool $passed,
        public string $detail,
    ) {}

    /** The answer for a test's outcome. */
    public static function of(SelfTestResult $outcome): self
    {
        return new self($outcome->passed, $outcome->detail);
    }
}

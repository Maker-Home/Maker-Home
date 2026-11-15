<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Enums\Contract\RateLimitTargetKind;
use App\Http\Middleware\CountTarget;

/**
 * What an operation's limit by target is counted by, as its route declares it with {@see CountTarget}
 * (docs/design.md SEC-7, API-10, R47): a kind, and for a field or a path's parameter its name; for the
 * caller, the setting it is counted by where it names one in place of its class's.
 */
final readonly class CountedTarget
{
    /**
     * @param  RateLimitTargetKind  $kind  What the target is.
     * @param  ?string  $name  The field or the path's parameter; for the caller, the setting it is counted
     *                         by, or null for its class's number.
     *
     * @throws \InvalidArgumentException When a field or a parameter is not named, or a name is empty.
     */
    public function __construct(
        public RateLimitTargetKind $kind,
        public ?string $name,
    ) {
        if (($kind !== RateLimitTargetKind::Caller && $name === null) || $name === '') {
            throw new \InvalidArgumentException('A target by a field or a path\'s parameter names it, and a target by the caller names a setting or nothing.');
        }
    }

    /**
     * The target as a table of declarations and a message write it: `field:address`, `caller`,
     * `caller:directorySearchesPerMinute`.
     */
    public function text(): string
    {
        return $this->kind->value.($this->name === null ? '' : ':'.$this->name);
    }

    /**
     * The target as the contract's `x-rateLimitTarget` writes it: for the caller counted by a setting of
     * its own, that setting's name as `setting`.
     *
     * @return array{by: string, name?: string, setting?: string}
     */
    public function contract(): array
    {
        if ($this->kind === RateLimitTargetKind::Caller) {
            return ['by' => $this->kind->value, ...($this->name === null ? [] : ['setting' => $this->name])];
        }

        return ['by' => $this->kind->value, 'name' => (string) $this->name];
    }
}

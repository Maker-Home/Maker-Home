<?php

declare(strict_types=1);

namespace App\Support\Access;

use App\Enums\Access\AccessNotice;
use App\Enums\Access\AccessReason;

/**
 * The one decider's answer (docs/design.md ACC-1, ACC-2, ACC-3): allowed or not, every reason it found
 * in the order of ACC-2's steps, and what an allowed answer also tells the person. An answer that allows
 * holds no reason; one that refuses holds at least one, and no notice.
 */
final readonly class AccessAnswer
{
    /**
     * @param  bool  $allowed  Whether the person may come in.
     * @param  list<AccessReason>  $reasons  Why not, in the order of ACC-2's steps; empty when allowed.
     * @param  ?AccessNotice  $notice  What an allowed answer also tells; null for nothing, and always for
     *                                 a refusal.
     *
     * @throws \InvalidArgumentException When the facts do not fit together.
     */
    public function __construct(
        public bool $allowed,
        public array $reasons,
        public ?AccessNotice $notice,
    ) {
        if ($allowed !== ($reasons === []) || in_array(AccessReason::None, $reasons, true)) {
            throw new \InvalidArgumentException('An answer that allows holds no reason, and one that refuses holds a reason that is not empty.');
        }
        if (! $allowed && $notice !== null) {
            throw new \InvalidArgumentException('A refusal carries no notice.');
        }
    }

    /**
     * An answer that allows.
     *
     * @param  ?AccessNotice  $notice  What it also tells; null for nothing.
     */
    public static function allowed(?AccessNotice $notice = null): self
    {
        return new self(true, [], $notice);
    }

    /**
     * An answer that refuses.
     *
     * @param  AccessReason  $first  The first reason, by ACC-2's order.
     * @param  AccessReason  ...$more  Any further reasons, in that order.
     */
    public static function refused(AccessReason $first, AccessReason ...$more): self
    {
        return new self(false, [$first, ...array_values($more)], null);
    }

    /**
     * The reason a reader shows: the first found, or the empty one when allowed (ACC-3).
     */
    public function reason(): AccessReason
    {
        return $this->reasons[0] ?? AccessReason::None;
    }
}

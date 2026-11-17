<?php

declare(strict_types=1);

namespace App\Support\Access;

use App\Enums\Access\AccessNotice;
use App\Enums\Access\AccessReason;

/**
 * The one decider's answer (docs/design.md ACC-1, ACC-2, ACC-3): allowed or not, every reason it found
 * in the order of ACC-2's steps, and what an allowed answer also tells the person. An answer that allows
 * holds no reason; one that refuses holds at least one, and no notice. A class pass refused for its time
 * also says when its next window opens, or that none is left, and one refused for its registration says
 * whether it was the class that was canceled, so a reader can say which (EVT-34, EVT-35). One refused for
 * certifications says what lacks of each, so a reader and the portal can say what to do (CERT-2, P11).
 */
final readonly class AccessAnswer
{
    /**
     * @param  bool  $allowed  Whether the person may come in.
     * @param  list<AccessReason>  $reasons  Why not, in the order of ACC-2's steps; empty when allowed.
     * @param  ?AccessNotice  $notice  What an allowed answer also tells; null for nothing, and always for
     *                                 a refusal.
     * @param  ?\DateTimeImmutable  $opensAt  For a first reason `passNotValidNow`, when the next window of
     *                                        the class opens; null where none is left, and for every other answer.
     * @param  bool  $eventCanceled  For a first reason `registrationCanceled`, whether it is the class that
     *                               was canceled; false for every other answer.
     * @param  list<CertificationShortfall>  $shortfalls  What it found lacking of the certifications the place
     *                                                    asks for, one for each certification reason, in the
     *                                                    order of the reasons; empty when allowed.
     *
     * @throws \InvalidArgumentException When the facts do not fit together.
     */
    public function __construct(
        public bool $allowed,
        public array $reasons,
        public ?AccessNotice $notice,
        public ?\DateTimeImmutable $opensAt = null,
        public bool $eventCanceled = false,
        public array $shortfalls = [],
    ) {
        if ($allowed !== ($reasons === []) || in_array(AccessReason::None, $reasons, true)) {
            throw new \InvalidArgumentException('An answer that allows holds no reason, and one that refuses holds a reason that is not empty.');
        }
        if (! $allowed && $notice !== null) {
            throw new \InvalidArgumentException('A refusal carries no notice.');
        }
        if ($opensAt !== null && $this->reason() !== AccessReason::PassNotValidNow) {
            throw new \InvalidArgumentException('Only a pass refused for its time says when its next window opens.');
        }
        if ($eventCanceled && $this->reason() !== AccessReason::RegistrationCanceled) {
            throw new \InvalidArgumentException('Only a pass refused for its registration says the class was canceled.');
        }
        $ofCertifications = array_values(array_filter($reasons, static fn (AccessReason $reason): bool => in_array($reason, [AccessReason::CertificationMissing, AccessReason::CertificationExpired], true)));
        if ($ofCertifications !== array_map(static fn (CertificationShortfall $shortfall): AccessReason => $shortfall->reason, $shortfalls)) {
            throw new \InvalidArgumentException('Each certification reason has what lacks, in its order.');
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
     * A class pass refused because the moment is in no window of its class's meetings.
     *
     * @param  ?\DateTimeImmutable  $opensAt  When the next window opens; null where the last has closed.
     */
    public static function passNotValidNow(?\DateTimeImmutable $opensAt): self
    {
        return new self(false, [AccessReason::PassNotValidNow], null, $opensAt);
    }

    /**
     * A class pass refused because its registration is not confirmed or is canceled, or its class is canceled.
     *
     * @param  bool  $eventCanceled  Whether it is the class that was canceled.
     */
    public static function registrationCanceled(bool $eventCanceled): self
    {
        return new self(false, [AccessReason::RegistrationCanceled], null, null, $eventCanceled);
    }

    /**
     * The reason a reader shows: the first found, or the empty one when allowed (ACC-3).
     */
    public function reason(): AccessReason
    {
        return $this->reasons[0] ?? AccessReason::None;
    }
}

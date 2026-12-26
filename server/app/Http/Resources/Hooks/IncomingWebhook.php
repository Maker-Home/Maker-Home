<?php

declare(strict_types=1);

namespace App\Http\Resources\Hooks;

use App\Enums\IncomingWebhooks\IncomingWebhookState;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\MayBeLeftOut;
use App\Support\IncomingWebhooks\IncomingWebhookRow;
use App\Support\PublicId;

/**
 * One call a plugin's outside system made, as it was stored, as the API gives it (INT-9, OPS-13). What
 * its receiver kept of its body is given only where one call is read: it can hold a payer's address or a
 * reference to a payment method, and of a card never more than a saved method's display hints. A refused
 * call nobody proved keeps nothing of its body, and the purge clears what was kept of a call once it is
 * done with, which the answer says, since such a call cannot be replayed. A call whose kept body cannot be
 * read with the keys the server holds now is answered too, and says so where it is read.
 */
#[Example(['id' => 'Bs5kD8tL', 'pluginId' => 'Pm3xR7cV', 'receivedAt' => '2030-05-04T18:30:00Z', 'state' => 'processed', 'attempts' => 1, 'lastError' => null, 'bodyClearedAt' => null, 'proven' => true, 'mayRefuse' => false, 'body' => '{"type":"payment.succeeded","id":"evt_sample_8812"}', 'keptUnreadable' => false])]
final readonly class IncomingWebhook
{
    /**
     * @param  PublicId  $pluginId  The plugin it was made to.
     * @param  \DateTimeInterface  $receivedAt  When it arrived.
     * @param  IncomingWebhookState  $state  Where its processing stands; a call that was not proven is refused.
     * @param  int  $attempts  How many times it was tried.
     * @param  ?string  $lastError  What its last try failed with, or why it was refused.
     * @param  ?\DateTimeInterface  $bodyClearedAt  When what was kept of its body was cleared, after which
     *                                              it cannot be replayed; null for a call never cleared.
     * @param  bool  $proven  Whether it was proven, at the door or by asking its sender back. A refused
     *                        call that was proven was given up by an admin, and keeps what was kept of
     *                        it until the purge; one never proven keeps nothing.
     * @param  bool  $mayRefuse  Whether an admin can give it up now: it failed, it waits for a plugin
     *                           that is off or does not fit, or it waits, unproven, for a sender that
     *                           could not be asked in its tries. Giving up one never proven clears
     *                           what was kept of it, so it cannot be replayed afterwards. Derived.
     * @param  ?string  $body  What its receiver kept of the message, which is all of it only where the
     *                         receiver needs it whole; left out in a list, and null for a call of which
     *                         nothing is kept: one refused that was never proven, one cleared, or one
     *                         whose kept body cannot be read.
     * @param  ?bool  $keptUnreadable  Whether what was kept of it is there and cannot be read with the keys
     *                                 the server holds now, so it can be neither worked nor replayed,
     *                                 only given up; left out in a list. Derived.
     */
    public function __construct(
        public PublicId $id,
        public PublicId $pluginId,
        public \DateTimeInterface $receivedAt,
        public IncomingWebhookState $state,
        public int $attempts,
        public ?string $lastError,
        public ?\DateTimeInterface $bodyClearedAt,
        public bool $proven,
        #[Derived] public bool $mayRefuse,
        #[MayBeLeftOut] public ?string $body = null,
        #[MayBeLeftOut] #[Derived] public ?bool $keptUnreadable = null,
    ) {}

    /**
     * The answer for a stored call.
     *
     * @param  bool  $withBody  Whether the body is given: where one call is read.
     * @param  bool  $mayRefuse  Whether it can be given up now, as giving up decides it.
     */
    public static function of(IncomingWebhookRow $row, PublicId $pluginId, bool $withBody, bool $mayRefuse): self
    {
        return new self(
            $row->publicId,
            $pluginId,
            $row->receivedAt,
            $row->state,
            $row->attempts,
            $row->lastError,
            $row->bodyClearedAt,
            $row->proven,
            $mayRefuse,
            $withBody && $row->body !== null ? mb_scrub($row->body, 'UTF-8') : null,
            $withBody ? $row->keptUnreadable : null,
        );
    }
}

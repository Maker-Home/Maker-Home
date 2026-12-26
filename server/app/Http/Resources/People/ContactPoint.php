<?php

declare(strict_types=1);

namespace App\Http\Resources\People;

use App\Enums\Notifications\Channel;
use App\Enums\Notifications\LinkedBy;
use App\Enums\People\SuppressionReason;
use App\Http\Resources\Reference;
use App\Support\Contract\Example;
use App\Support\Contract\References;
use App\Support\People\ReachablePoint;

/**
 * One way the person can be reached, and whether it works (MSG-6, SLK-2).
 */
#[Example(['channel' => 'email', 'address' => 'member@example.org', 'working' => true, 'suppressionReason' => null, 'linkedBy' => null])]
final readonly class ContactPoint
{
    /**
     * @param  Channel  $channel  What a message to it travels on.
     * @param  ?Reference  $plugin  For a chat account, the message transport it is at. Null for email.
     * @param  string  $address  The email address, or the transport's own id for the person's account.
     * @param  bool  $working  False once the transport reported that the address fails or that the person complained. Every later send obeys it.
     * @param  ?SuppressionReason  $suppressionReason  Why it stopped working; null while it works.
     * @param  ?LinkedBy  $linkedBy  For a chat account, whether the system found it by matching the email address, an admin tied it by hand, or an import tied it from the account id the other system keeps for the person. Null for email.
     */
    public function __construct(
        public Channel $channel,
        #[References('plugin')] public ?Reference $plugin,
        public string $address,
        public bool $working,
        public ?SuppressionReason $suppressionReason,
        public ?LinkedBy $linkedBy,
    ) {}

    /**
     * The answer for a way to reach a person.
     *
     * @param  ReachablePoint  $point  The point.
     */
    public static function of(ReachablePoint $point): self
    {
        return new self($point->channel, $point->pluginId === null || $point->pluginName === null ? null : Reference::byId($point->pluginId, $point->pluginName), $point->address, $point->suppressionReason === null, $point->suppressionReason, $point->linkedBy);
    }
}

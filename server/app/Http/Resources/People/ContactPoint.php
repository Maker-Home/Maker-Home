<?php

declare(strict_types=1);

namespace App\Http\Resources\People;

use App\Enums\Notifications\Channel;
use App\Enums\Notifications\TiedBy;
use App\Enums\People\NotWorkingReason;
use App\Support\People\ReachablePoint;
use App\Support\PublicId;

/**
 * One way the person can be reached, and whether it works (docs/design.md MSG-6, SLK-2).
 */
final readonly class ContactPoint
{
    /**
     * @param  Channel  $channel  What a message to it travels on.
     * @param  ?PublicId  $pluginId  For a chat account, the message transport it is at. Null for email.
     * @param  ?string  $pluginName  For a chat account, the name of the message transport it is at, so a client names the service without another call. Null for email.
     * @param  string  $address  The email address, or the transport's own id for the person's account.
     * @param  bool  $working  False once the transport reported that the address fails or that the person complained. Every later send obeys it.
     * @param  ?NotWorkingReason  $notWorkingReason  Why it stopped working; null while it works.
     * @param  ?TiedBy  $tiedBy  For a chat account, whether the system found it by matching the email address, an admin tied it by hand, or an import tied it from the account id the other system keeps for the person. Null for email.
     */
    public function __construct(
        public Channel $channel,
        public ?PublicId $pluginId,
        public ?string $pluginName,
        public string $address,
        public bool $working,
        public ?NotWorkingReason $notWorkingReason,
        public ?TiedBy $tiedBy,
    ) {}

    /**
     * The answer for a way to reach a person.
     *
     * @param  ReachablePoint  $point  The point.
     */
    public static function of(ReachablePoint $point): self
    {
        return new self($point->channel, $point->pluginId, $point->pluginName, $point->address, $point->notWorkingReason === null, $point->notWorkingReason, $point->tiedBy);
    }
}

<?php

declare(strict_types=1);

namespace App\Support\People;

use App\Enums\Notifications\Channel;
use App\Enums\Notifications\LinkedBy;
use App\Enums\People\SuppressionReason;
use App\Support\PublicId;

/**
 * One way a person can be reached, and whether it works (docs/design.md MSG-6, SLK-2): the address that
 * messages go to by email, or an account at a chat transport. Whether it works is derived from the reason
 * it stopped, which a transport reported. A value object.
 */
final readonly class ReachablePoint
{
    /**
     * @param  Channel  $channel  What a message to it travels on.
     * @param  ?PublicId  $pluginId  For a chat account, the message transport it is at; null for email.
     * @param  ?string  $pluginName  For a chat account, that transport's name; null for email.
     * @param  string  $address  The email address, or the transport's own id for the person's account.
     * @param  ?SuppressionReason  $suppressionReason  Why it stopped working; null while it works.
     * @param  ?LinkedBy  $linkedBy  For a chat account, how it was tied; null for email.
     */
    public function __construct(
        public Channel $channel,
        public ?PublicId $pluginId,
        public ?string $pluginName,
        public string $address,
        public ?SuppressionReason $suppressionReason,
        public ?LinkedBy $linkedBy,
    ) {}
}

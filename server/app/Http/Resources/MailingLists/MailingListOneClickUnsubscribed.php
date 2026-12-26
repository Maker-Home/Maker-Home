<?php

declare(strict_types=1);

namespace App\Http\Resources\MailingLists;

use App\Support\Contract\Example;

/**
 * The answer to a mail application's one-click unsubscribe (MSG-5): the address the link
 * was sent to is sent no list from now on.
 */
#[Example(['unsubscribed' => true])]
final readonly class MailingListOneClickUnsubscribed
{
    /**
     * @param  bool  $unsubscribed  Always true: the address is unsubscribed from every list.
     */
    public function __construct(
        public bool $unsubscribed,
    ) {}
}

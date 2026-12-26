<?php

declare(strict_types=1);

namespace App\Http\Resources\Messages;

use App\Enums\Notifications\WordingVersion;
use App\Support\Contract\Example;
use App\Support\Contract\MayBeLeftOut;

/**
 * One version of a notification as it would be sent, filled in with made-up facts (NTF-1).
 * The body is the text a transport is handed.
 */
#[Example(['version' => 'long', 'subject' => 'You are registered for CNC router basics', 'body' => 'You are registered for CNC router basics on Saturday at 2 PM.'])]
final readonly class NotificationPreview
{
    /**
     * @param  WordingVersion  $version  The version previewed.
     * @param  ?string  $subject  The subject, in the long version; left out in the short one.
     * @param  string  $body  The body.
     */
    public function __construct(
        public WordingVersion $version,
        #[MayBeLeftOut] public ?string $subject,
        public string $body,
    ) {}
}

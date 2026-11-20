<?php

declare(strict_types=1);

namespace App\Http\Resources\Messages;

use App\Enums\Integrations\PluginState;
use App\Support\Contract\Derived;
use App\Support\PublicId;

/**
 * A chat transport a person's account can be tied at, as a holder of the permission to tie one reads it
 * (docs/design.md SLK-2, W-60): its id, the path's `pluginId` of `tieChatAccount`, its name and state,
 * whether it takes a new tie now and whether it finds accounts by email itself. Nothing of its settings.
 */
final readonly class ChatTransport
{
    /**
     * @param  PublicId  $pluginId  The message transport's id.
     * @param  string  $name  The name in its manifest.
     * @param  PluginState  $state  Its state.
     * @param  bool  $takesTies  Whether a tie made there now is taken: false for a transport being wound down, or off after it was in use (R212).
     * @param  bool  $findsAccounts  Whether it finds a person's account by their email address, so a tie by hand is needed only where it finds none.
     */
    public function __construct(
        public PublicId $pluginId,
        public string $name,
        public PluginState $state,
        #[Derived] public bool $takesTies,
        public bool $findsAccounts,
    ) {}
}

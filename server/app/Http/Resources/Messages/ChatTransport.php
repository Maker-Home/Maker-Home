<?php

declare(strict_types=1);

namespace App\Http\Resources\Messages;

use App\Enums\Integrations\PluginState;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * A chat transport a person's account can be tied at, as a holder of the permission to tie one reads it
 * (SLK-2, W-60): its id, the path's `pluginId` of `setPersonChatAccount`, its name and state,
 * whether it takes a new tie now and whether it finds accounts by email itself. Nothing of its settings.
 */
#[Example(['pluginId' => 'Pm3xR7cV', 'name' => 'Sample chat', 'state' => 'inUse', 'takesTies' => true, 'findsAccounts' => true])]
final readonly class ChatTransport
{
    /**
     * @param  PublicId  $pluginId  The message transport's id.
     * @param  string  $name  The name in its manifest.
     * @param  PluginState  $state  Its state.
     * @param  bool  $takesTies  Whether a tie made there now is taken: false for a transport that is off after it was on.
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

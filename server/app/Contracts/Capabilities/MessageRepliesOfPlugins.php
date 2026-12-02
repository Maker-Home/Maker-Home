<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

/**
 * The core's taker of replies as each plugin is given it (docs/design.md EVT-46): bound to the one plugin that
 * hands replies in, so a reply that names a message by its outside id finds only a message that plugin carried.
 */
interface MessageRepliesOfPlugins
{
    /**
     * The taker of replies of one plugin.
     *
     * @param  int  $pluginRecordId  The plugin's row key.
     */
    public function forPlugin(int $pluginRecordId): MessageReplies;
}

<?php

declare(strict_types=1);

namespace App\Http\Resources\Plugins;

use App\Support\Contract\Example;

/**
 * What a press of a plugin's action did (INT-6): the plugin's sentence, which a screen shows as its notice,
 * and the plugin's page as `readPlugin` gives it to this caller after the act.
 */
#[Example(['message' => 'The invoice was sent.'])]
final readonly class PluginActionResult
{
    /**
     * @param  string  $message  What was done, in the plugin's words.
     * @param  Plugin  $plugin  The plugin's page as it now stands.
     */
    public function __construct(
        public string $message,
        public Plugin $plugin,
    ) {}
}

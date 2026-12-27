<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Catalogue\Permission;

/**
 * A section of text on a plugin's page (INT-6, CNT-7): the Markdown subset a document is written in,
 * which a frontend reads with its own parser and draws with every value escaped. A link is http, https or
 * mailto; a plugin has no files, so a picture or a link to a file is drawn as it was typed.
 */
final readonly class PluginText
{
    /** The most characters the text has. */
    public const int TEXT_MAX_LENGTH = 5000;

    /**
     * @param  string  $key  Its key, unique on the page.
     * @param  string  $text  The text, in Markdown.
     * @param  ?string  $title  Its heading; null for none.
     * @param  Permission  $permission  The permission that shows it.
     *
     * @throws PluginNonsense When the key, the title or the text breaks its limit.
     */
    public function __construct(
        public string $key,
        public string $text,
        public ?string $title = null,
        public Permission $permission = Permission::SystemPluginSettingView,
    ) {
        PluginPageLimits::requireKey($key, 'section');
        PluginPageLimits::requireOptionalWords($title, PluginPageLimits::TITLE_MAX_LENGTH, 'section\'s title');
        PluginPageLimits::requireWords($text, self::TEXT_MAX_LENGTH, 'text');
    }
}

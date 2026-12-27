<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Integrations\PluginOwnAbility;
use App\Support\Refusal;

/**
 * The calls of {@see PluginOwnAbility::DescribesPage} (INT-4, INT-6): a plugin of any capability that
 * declares it implements this beside its capability's contract, and describes the rest of its page as data
 * of the contract's section types, after the core's own, and does what one of its actions asks.
 *
 * It describes what and never how: no markup, colour or width. It answers its sections from its settings
 * and its own store alone, since they are asked at every read of its page, and calls its outside system
 * only from an action. Every word it gives is checked against its secrets, and an answer that breaks a
 * limit or holds a secret is a fault and shows nothing.
 */
interface PluginPage
{
    /** The most sections a plugin gives of its page. */
    public const int MOST_SECTIONS = 20;

    /** The keys of the core's own sections of the page, which no section a plugin describes takes. */
    public const array CORE_KEYS = ['problems', 'settings', 'facts', 'destinations', 'importRuns'];

    /**
     * The sections of its page, in the order to show them, at most {@see self::MOST_SECTIONS}. A section an action opens is among
     * them; a frontend draws it where the action opens it.
     *
     * @return list<PluginText|PluginTable|PluginForm|PluginActions|PluginFacts>
     */
    public function sections(): array;

    /**
     * Do what an action asks, with the values its form sent, each checked by its type.
     *
     * @return PluginActionDone|Refusal A refusal with code `actionRefused`, in its words, for one it does not do.
     */
    public function invoke(PluginActionCall $call): PluginActionDone|Refusal;
}

<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\PathRecordAnswer;
use App\Http\Controllers\Api\Plugins\ReadPlugin;
use App\Http\Resources\Plugins\Plugin;
use App\Http\Resources\Plugins\PluginAnswers;
use App\Models\Integrations\PluginRecord;
use App\Support\Api\Caller;
use App\Support\Api\ReadPermission;
use App\Support\Api\ResolvedPath;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;

/**
 * A plugin's page as its read gives it to the caller, built again under its record's row lock, for the check
 * of a write's `If-Match` (docs/design.md API-26, INT-4, INT-15): its record's row locked `FOR UPDATE` where it
 * has one, the plugin found again as it now stands, and what {@see ReadPlugin} answers. A caller without the
 * read's permission, or shown no section of the page, drew no version, and is asked no tag.
 */
final readonly class PluginRecordAnswer implements PathRecordAnswer
{
    /** The path parameter that names a plugin. */
    public const string PARAMETER = 'pluginId';

    /**
     * @param  PluginRegistry  $registry  Finds the plugin again once its record is locked.
     * @param  PluginAnswers  $answers  The read's answer.
     * @param  ReadPermission  $reads  Whether the caller holds the permission the read declares.
     */
    public function __construct(
        private PluginRegistry $registry,
        private PluginAnswers $answers,
        private ReadPermission $reads,
    ) {}

    /**
     * Lock the plugin's record, and answer its page as the read would; nothing where the read would refuse.
     *
     * @param  ResolvedPath  $path  The path's records, the plugin among them.
     * @param  Caller  $caller  Who is calling.
     */
    #[\Override]
    public function lockAndAnswer(ResolvedPath $path, Caller $caller): ?Plugin
    {
        $named = $path->records[self::PARAMETER] ?? null;
        if (! $named instanceof InstalledPlugin || ! $this->reads->holdsFor($caller, ReadPlugin::class, $named)) {
            return null;
        }
        if ($named->recordId !== null) {
            PluginRecord::query()->whereKey($named->recordId)->lockForUpdate()->first();
        }
        $plugin = $this->registry->find($named->id->value);
        $answer = $plugin === null ? null : $this->answers->one($plugin, $caller);

        return $answer instanceof Refusal ? null : $answer;
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\Capabilities\ImportPage;
use App\Contracts\Capabilities\ImportRequest;
use App\Contracts\Capabilities\ImportSourceInterface;
use App\Contracts\Capabilities\SelfTestOutcome;
use App\Enums\Integrations\ImportKind;
use App\Enums\Integrations\ImportSourceAbility;
use App\Support\Api\StandardRefusals;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;

/**
 * An import source as the core is handed it (docs/design.md INT-11): every call goes through the guard,
 * and a kind it does not declare, a read of changes from one that does not read them, or an outline from
 * one that gives none or of a kind that has none, is refused before the plugin is asked.
 */
final readonly class GuardedImportSourcePlugin implements ImportSourceInterface
{
    /**
     * @param  PluginGuard  $guard  The boundary.
     * @param  InstalledPlugin  $plugin  Which plugin it is.
     * @param  ImportSourceInterface  $inner  The plugin itself.
     */
    public function __construct(
        private PluginGuard $guard,
        private InstalledPlugin $plugin,
        private ImportSourceInterface $inner,
    ) {}

    /**
     * The plugin's own test, guarded.
     */
    #[\Override]
    public function selfTest(): SelfTestOutcome|Refusal
    {
        return $this->guard->call($this->plugin, 'importSourceInterface.selfTest', fn (): SelfTestOutcome|Refusal => $this->inner->selfTest(), static fn (mixed $answer): bool => $answer instanceof SelfTestOutcome);
    }

    /**
     * Read one page, guarded.
     *
     * @param  ImportRequest  $request  What to read.
     */
    #[\Override]
    public function read(ImportRequest $request): ImportPage|Refusal
    {
        if (! $this->plugin->can($request->kind->ability())) {
            return StandardRefusals::malformed(['kind' => "The source does not read {$request->kind->value}."]);
        }
        if ($request->changedSince !== null && ! $this->plugin->can(ImportSourceAbility::ReadsChangesSince)) {
            return StandardRefusals::malformed(['changedSince' => 'The source does not read only what changed.']);
        }
        if ($request->outline && (! $this->plugin->can(ImportSourceAbility::ReadsOutlines) || ! in_array($request->kind, [ImportKind::Invoices, ImportKind::Payments], true))) {
            return StandardRefusals::malformed(['outline' => "The source gives no outline of {$request->kind->value}."]);
        }

        return $this->guard->call($this->plugin, 'importSourceInterface.read', fn (): ImportPage|Refusal => $this->inner->read($request), static fn (mixed $answer): bool => $answer instanceof ImportPage);
    }
}

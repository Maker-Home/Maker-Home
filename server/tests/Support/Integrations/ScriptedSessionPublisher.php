<?php

declare(strict_types=1);

namespace Tests\Support\Integrations;

use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\PublishedSessionListing;
use App\Contracts\Capabilities\SelfTestResult;
use App\Contracts\Capabilities\SessionListingRequest;
use App\Contracts\Capabilities\SessionPublisherInterface;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Refusal;

/**
 * A session publisher whose behaviour a test scripts ({@see PluginScript}), for the guard's tests: each call
 * throws, answers nonsense, takes too long or refuses as the script says, and otherwise posts a listing whose
 * id is made of its key. Each call it was asked is kept in the script, as its action and the listing's key,
 * with the listing it was handed, so a test reads whether it was asked and with what.
 */
final readonly class ScriptedSessionPublisher implements SessionPublisherInterface
{
    /**
     * @param  PluginContext  $context  Its name, settings and store.
     * @param  PluginScript  $script  What the test says it does, its making included.
     *
     * @throws \RuntimeException When the script says its making throws.
     */
    public function __construct(
        private PluginContext $context,
        private PluginScript $script,
    ) {
        $this->script->before($this->context->name, 'make');
    }

    /**
     * It always passes.
     */
    #[\Override]
    public function selfTest(): SelfTestResult
    {
        $this->script->before($this->context->name, 'selfTest');

        return new SelfTestResult(true, 'The scripted listing site is ready.');
    }

    /**
     * Publish a listing, as the script says.
     *
     * @param  SessionListingRequest  $listing  What the listing says.
     */
    #[\Override]
    public function publish(SessionListingRequest $listing): PublishedSessionListing|Refusal
    {
        return $this->asked('post', $listing) ?? new PublishedSessionListing('scripted-'.$listing->idempotencyKey, 'https://listings.example.org/scripted-'.$listing->idempotencyKey);
    }

    /**
     * Update a listing, as the script says.
     *
     * @param  string  $externalId  The place's id for the listing.
     * @param  SessionListingRequest  $listing  What the listing now says.
     */
    #[\Override]
    public function update(string $externalId, SessionListingRequest $listing): true|Refusal
    {
        return $this->asked('change', $listing) ?? true;
    }

    /**
     * Unpublish a listing, as the script says.
     *
     * @param  string  $externalId  The place's id for the listing.
     * @param  SessionListingRequest  $listing  What the listing says.
     */
    #[\Override]
    public function unpublish(string $externalId, SessionListingRequest $listing): true|Refusal
    {
        return $this->asked('cancel', $listing) ?? true;
    }

    /**
     * Keep that it was asked, then do what the script says before the call: throw, answer nonsense, let the
     * time run past the limit, or refuse.
     *
     * @param  string  $action  The method.
     * @param  SessionListingRequest  $listing  What it was handed.
     * @return ?Refusal Its own refusal where the script says it refuses; null to answer as it would.
     */
    private function asked(string $action, SessionListingRequest $listing): ?Refusal
    {
        $this->script->processed[$this->context->name][] = $action.':'.$listing->idempotencyKey;
        $this->script->listings[$this->context->name][] = $listing;
        $this->script->before($this->context->name, $action);
        if ($this->script->refuses($this->context->name, $action)) {
            return new Refusal(RefusalCode::PermissionMissing, 'The account at the listing site may not post events.', 'The scripted publisher was told to refuse.');
        }

        return null;
    }
}

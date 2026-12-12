<?php

declare(strict_types=1);

namespace Tests\Support\Integrations;

use App\Contracts\Capabilities\BackupDestinationInterface;
use App\Contracts\Capabilities\BackupObject;
use App\Contracts\Capabilities\OAuthConnector;
use App\Contracts\Capabilities\OAuthReturn;
use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\SelfTestOutcome;
use App\Contracts\Capabilities\SettingChoice;
use App\Contracts\Capabilities\SettingOptions;
use App\Contracts\Capabilities\StoredBackup;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * A plugin connected by OAuth with settings picked from its lists, for the tests of the general mechanism
 * (docs/design.md INT-17). It answers the codes `good` and `renewed` with tokens it keeps as secrets, and
 * refuses any other; its lists are `accounts` and `items`. Its capability is a backup destination only
 * because one must be named, and it stores nothing.
 */
final readonly class OAuthTestPlugin implements BackupDestinationInterface, OAuthConnector, SettingOptions
{
    /** The address it sends an admin to. */
    public const string AUTHORIZE = 'https://company.example/authorize';

    /**
     * @param  PluginContext  $context  Its settings and its store.
     */
    public function __construct(private PluginContext $context) {}

    /**
     * Always ready.
     */
    #[\Override]
    public function selfTest(): SelfTestOutcome
    {
        return new SelfTestOutcome(true, 'Ready.');
    }

    /**
     * It stores nothing.
     *
     * @param  BackupObject  $backup  The backup.
     */
    #[\Override]
    public function write(BackupObject $backup): Refusal
    {
        return StandardRefusals::busy();
    }

    /**
     * It downloads nothing.
     *
     * @param  StoredBackup  $backup  The backup.
     * @param  string  $toPath  The file.
     */
    #[\Override]
    public function download(StoredBackup $backup, string $toPath): Refusal
    {
        return StandardRefusals::notFound();
    }

    /**
     * It holds nothing.
     *
     * @return list<StoredBackup>
     */
    #[\Override]
    public function list(): array
    {
        return [];
    }

    /**
     * It deletes nothing.
     *
     * @param  StoredBackup  $backup  The backup.
     */
    #[\Override]
    public function delete(StoredBackup $backup): Refusal
    {
        return StandardRefusals::notFound();
    }

    /**
     * The company's address, with the state and the return address.
     *
     * @param  string  $state  The state.
     * @param  string  $returnAddress  The return address.
     */
    #[\Override]
    public function authorizationAddress(string $state, string $returnAddress): string|Refusal
    {
        $client = $this->context->settings->text('clientId');
        if ($client === null || $client === '') {
            return new Refusal(RefusalCode::SettingsNeeded, 'Set clientId first.', 'The client id is unset.', ['clientId' => 'Needed to connect.']);
        }

        return self::AUTHORIZE.'?'.http_build_query(['client_id' => $client, 'state' => $state, 'redirect_uri' => $returnAddress]);
    }

    /**
     * Keep tokens for the code `good`, with the company id sent back.
     *
     * @param  OAuthReturn  $returned  What came back.
     */
    #[\Override]
    public function finishConnection(OAuthReturn $returned): true|Refusal
    {
        if ($returned->code !== 'good') {
            return new Refusal(RefusalCode::Unavailable, 'The company refused the code.', 'invalid_grant');
        }
        $this->context->store->putSecret('refreshToken', 'refresh-1');
        $this->context->store->put('realmId', $returned->field('realmId') ?? '');
        $this->context->store->put('returnAddress', $returned->returnAddress);

        return true;
    }

    /**
     * Replace the refresh token with the next one.
     */
    #[\Override]
    public function renewConnection(): true|Refusal
    {
        $token = $this->context->store->getSecret('refreshToken');
        if ($token === null) {
            return true;
        }
        $this->context->store->putSecret('refreshToken', 'refresh-'.((int) substr($token, 8) + 1));

        return true;
    }

    /**
     * Forget the tokens.
     */
    #[\Override]
    public function disconnect(): true
    {
        $this->context->store->forget('refreshToken');

        return true;
    }

    /**
     * Whether it holds a refresh token.
     */
    #[\Override]
    public function connected(): bool
    {
        return $this->context->store->getSecret('refreshToken') !== null;
    }

    /**
     * Its two lists.
     *
     * @param  string  $list  The list.
     * @param  ?string  $search  The words.
     * @return list<SettingChoice>|Refusal
     */
    #[\Override]
    public function listOptions(string $list, ?string $search): array|Refusal
    {
        $all = match ($list) {
            'accounts' => [new SettingChoice('35', 'Checking'), new SettingChoice('36', 'Square Clearing'), new SettingChoice('80', 'Bank Fees')],
            'items' => [new SettingChoice('1', 'Dues'), new SettingChoice('2', 'Classes')],
            default => null,
        };
        if ($all === null) {
            return StandardRefusals::notFound();
        }

        return array_values(array_filter($all, static fn (SettingChoice $choice): bool => $search === null || stripos($choice->name, $search) !== false));
    }
}

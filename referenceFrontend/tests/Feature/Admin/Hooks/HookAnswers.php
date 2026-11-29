<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Hooks;

/**
 * The webhooks' records as the API answers them, for the tests of their screens: an outgoing webhook
 * subscription, a delivery and a stored incoming webhook, each built from the moment the test runs at.
 */
trait HookAnswers
{
    private const string SUBSCRIPTION_ID = 'SubscriptionId00000001';

    private const string SUBSCRIPTION_PATH = '/api/v1/webhookSubscriptions/'.self::SUBSCRIPTION_ID;

    private const string DELIVERY_ID = 'DeliveryId000000000001';

    private const string INCOMING_ID = 'IncomingId000000000001';

    /**
     * A subscription as `readWebhookSubscription` answers it.
     *
     * @param  array<string, mixed>  $overrides  Fields to change.
     * @return array<string, mixed>
     */
    private static function subscription(array $overrides = []): array
    {
        return ['etag' => '"r61388ba32fdb7bae575307b9de7747eb"', ...[
            'id' => self::SUBSCRIPTION_ID,
            'etag' => '"r61388ba32fdb7bae575307b9de7747eb"',
            'address' => 'https://hooks.example.org/in',
            'hooks' => ['person.created', 'membership.lapsed'],
            'createdAt' => self::at('-3 days'),
            'updatedAt' => self::at('-2 days'),
            'lastDeliveredAt' => self::at('-90 minutes'),
        ], ...$overrides];
    }

    /**
     * A delivery as `listWebhookDeliveries` answers it.
     *
     * @param  array<string, mixed>  $overrides  Fields to change.
     * @return array<string, mixed>
     */
    private static function delivery(array $overrides = []): array
    {
        return ['etag' => '"r90017b3c3ad9c5dac932109d7826de51"', ...[
            'id' => self::DELIVERY_ID,
            'etag' => '"r90017b3c3ad9c5dac932109d7826de51"',
            'webhookSubscriptionId' => self::SUBSCRIPTION_ID,
            'hookId' => 'HookId0000000000000001',
            'hookName' => 'person.created',
            'state' => 'failed',
            'attempts' => 3,
            'lastAttemptAt' => self::at('-30 minutes'),
            'nextAttemptAt' => null,
            'lastStatus' => 500,
        ], ...$overrides];
    }

    /**
     * A stored incoming webhook as `listIncomingWebhooks` answers it.
     *
     * @param  array<string, mixed>  $overrides  Fields to change.
     * @return array<string, mixed>
     */
    private static function incoming(array $overrides = []): array
    {
        return ['etag' => '"r47a96d4e917777fd5a6282022ab49f5a"', ...[
            'id' => self::INCOMING_ID,
            'etag' => '"r47a96d4e917777fd5a6282022ab49f5a"',
            'pluginId' => 'PluginId00000000000001',
            'receivedAt' => self::at('-5 minutes'),
            'state' => 'refused',
            'attempts' => 1,
            'lastError' => 'The signature did not match.',
            'bodyClearedAt' => null,
            'proven' => false,
            'mayBeGivenUp' => false,
        ], ...$overrides];
    }
}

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
        return ['etag' => '"ra5cd3fe860148521a1e8d7519b71cfd9"', ...[
            'id' => self::SUBSCRIPTION_ID,
            'address' => 'https://hooks.example.org/in',
            'hooks' => ['person.created', 'membership.lapsed'],
            'carriesPersonalData' => false,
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
        return ['etag' => '"ra5c557b4807de386bac4c6c8116e9d43"', ...[
            'id' => self::DELIVERY_ID,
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
        return ['etag' => '"redf661b2a4b723e6731a6064bb1aca34"', ...[
            'id' => self::INCOMING_ID,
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

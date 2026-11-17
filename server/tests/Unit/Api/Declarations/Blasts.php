<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Declarations;

use Tests\Unit\Api\RouteWalkTest;

/**
 * What each operation of the tag `blasts` declares, written by hand: the table the route walk holds every
 * route of the tag to ({@see RouteWalkTest}). An operation added to the tag adds its row here, and a
 * declaration changed on a route is changed here too, on purpose. A row holds `namesPerson` always, and
 * says its answer status, `firstParty`, `ownTransactions`, `rateLimitTarget` and
 * `idempotencyKeyRequired` only where they hold: one it leaves out reads as the walk's default.
 */
final class Blasts
{
    /** @var array<string, array{permission: string, rateLimitClass: string, reauthentication: string, scopes: list<string>, ownRecords: bool, namesPerson: bool, idempotencyKey: bool, refusals: list<string>, answerStatus?: int, firstParty?: bool, ownTransactions?: bool, rateLimitTarget?: string, idempotencyKeyRequired?: bool, pathPersonClasses?: list<string>}> */
    public const array OPERATIONS = [
        'listBlasts' => [
            'permission' => 'messages.blast.view',
            'rateLimitClass' => 'admin',
            'reauthentication' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'createBlast' => [
            'permission' => 'messages.blast.write',
            'rateLimitClass' => 'admin',
            'reauthentication' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => true,
            'refusals' => ['unknownReference'],
            'answerStatus' => 201,
            'idempotencyKeyRequired' => true,
        ],
        'readBlast' => [
            'permission' => 'messages.blast.view',
            'rateLimitClass' => 'admin',
            'reauthentication' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'changeBlast' => [
            'permission' => 'messages.blast.write',
            'rateLimitClass' => 'admin',
            'reauthentication' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => ['alreadySent', 'unknownReference'],
        ],
        'removeBlast' => [
            'permission' => 'messages.blast.write',
            'rateLimitClass' => 'admin',
            'reauthentication' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => ['alreadySent'],
        ],
        'previewBlast' => [
            'permission' => 'messages.blast.write',
            'rateLimitClass' => 'admin',
            'reauthentication' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'sendBlastTest' => [
            'permission' => 'messages.blast.write',
            'rateLimitClass' => 'admin',
            'reauthentication' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => true,
            'refusals' => ['noWorkingChannel', 'unavailable'],
            'answerStatus' => 202,
        ],
        'sendBlast' => [
            'permission' => 'messages.blast.send',
            'rateLimitClass' => 'admin',
            'reauthentication' => 'recent',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => ['alreadySent', 'inChargeElsewhere', 'noWorkingChannel', 'settingsNeeded'],
            'answerStatus' => 202,
        ],
        'cancelBlastSend' => [
            'permission' => 'messages.blast.send',
            'rateLimitClass' => 'admin',
            'reauthentication' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => ['alreadySent'],
        ],
    ];
}

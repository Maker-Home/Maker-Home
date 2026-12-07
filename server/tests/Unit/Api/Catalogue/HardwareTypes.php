<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Catalogue;

/**
 * Each hardware type's facts, as the catalogue must give them (docs/design.md D38, HW-3, HW-9): its own
 * permissions, the types of place it may be located at, the layouts it draws, null for a type that states
 * none, and the preset of its device's key: the permissions, pace and allowed networks a page sends to
 * make it, whether it takes releases (HW-15), the types of credential a piece of it may read (ACC-24), and
 * whether it may call over plain HTTP (SEC-68), how a piece of it is given its key (HW-4), and the names of
 * the settings a piece of it takes, in their order (HW-17), and whether it holds a latch (HW-16). A type added to the catalogue adds its row here.
 */
final class HardwareTypes
{
    /** The allowed networks every preset gives: the building's network alone. */
    private const array BUILDING = ['buildingNetwork' => true, 'ranges' => []];

    /** @var array<string, array{permissions: list<string>, locationTypes: list<string>, layouts: ?list<string>, preset: array{permissions: list<string>, heartbeatIntervalSeconds: int, allowedNetworks: array{buildingNetwork: bool, ranges: list<string>}}, takesReleases: bool, holdsLatch: bool, credentialTypes: list<string>, plainHttp: bool, keyDelivery: string, settings: list<string>}> */
    public const array ROWS = [
        'reader' => ['permissions' => ['access.access.check', 'access.toolSession.end'], 'locationTypes' => ['tool', 'area'], 'layouts' => null, 'preset' => ['permissions' => ['access.access.check', 'access.toolSession.end'], 'heartbeatIntervalSeconds' => 120, 'allowedNetworks' => self::BUILDING], 'takesReleases' => true, 'holdsLatch' => true, 'credentialTypes' => ['badge', 'classPass', 'accessCard'], 'plainHttp' => false, 'keyDelivery' => 'scanned', 'settings' => []],
        'wallDisplay' => ['permissions' => [], 'locationTypes' => ['tool', 'area'], 'layouts' => ['whosHere', 'upcomingEvents', 'whosHereAndUpcomingEvents', 'signAgreement'], 'preset' => ['permissions' => ['access.presence.view', 'events.signatureRequest.create'], 'heartbeatIntervalSeconds' => 60, 'allowedNetworks' => self::BUILDING], 'takesReleases' => false, 'holdsLatch' => false, 'credentialTypes' => ['badge', 'classPass', 'accessCard'], 'plainHttp' => false, 'keyDelivery' => 'scanned', 'settings' => []],
        'checkInTablet' => ['permissions' => ['events.eventCheckIn.create', 'events.eventRegistrationSearch.view', 'events.checkInSignatureRequest.create', 'events.signatureRequest.create'], 'locationTypes' => ['area'], 'layouts' => null, 'preset' => ['permissions' => ['events.eventCheckIn.create', 'events.eventRegistrationSearch.view', 'events.checkInSignatureRequest.create', 'events.signatureRequest.create'], 'heartbeatIntervalSeconds' => 60, 'allowedNetworks' => self::BUILDING], 'takesReleases' => false, 'holdsLatch' => false, 'credentialTypes' => ['badge', 'classPass', 'accessCard'], 'plainHttp' => false, 'keyDelivery' => 'scanned', 'settings' => []],
        'legacyReader' => ['permissions' => ['access.access.check'], 'locationTypes' => ['area'], 'layouts' => [], 'preset' => ['permissions' => ['access.access.check'], 'heartbeatIntervalSeconds' => 120, 'allowedNetworks' => self::BUILDING], 'takesReleases' => false, 'holdsLatch' => true, 'credentialTypes' => ['accessCard'], 'plainHttp' => true, 'keyDelivery' => 'sent', 'settings' => ['lockPin', 'lockOnLevel', 'greenLedPin', 'greenLedOnLevel', 'redLedPin', 'redLedOnLevel', 'exitButtonPin', 'openSeconds']],
        'cameraBarcodeReader' => ['permissions' => ['access.access.check', 'access.hardware.unlock'], 'locationTypes' => ['area'], 'layouts' => [], 'preset' => ['permissions' => ['access.access.check', 'access.hardware.unlock'], 'heartbeatIntervalSeconds' => 120, 'allowedNetworks' => self::BUILDING], 'takesReleases' => false, 'holdsLatch' => false, 'credentialTypes' => ['badge', 'classPass'], 'plainHttp' => false, 'keyDelivery' => 'scanned', 'settings' => ['cameraType', 'address', 'user', 'password', 'streamPath', 'framesPerSecond', 'decodeFrames', 'door', 'openSeconds', 'allowedSays', 'allowedQuickReply', 'allowedSpeech', 'refusedSays', 'refusedQuickReply', 'refusedSpeech']],
    ];
}

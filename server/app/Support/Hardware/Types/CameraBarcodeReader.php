<?php

declare(strict_types=1);

namespace App\Support\Hardware\Types;

use App\Contracts\Hardware\HardwareTypeDefinition;
use App\Enums\Access\AccessCredentialType;
use App\Enums\Catalogue\HardwareLayout;
use App\Enums\Catalogue\Permission;
use App\Enums\Hardware\HardwareKeyDelivery;
use App\Enums\Hardware\HardwareLocationType;
use App\Enums\Hardware\HardwareSettingType;
use App\Support\Hardware\HardwareSetting;
use App\Support\HardwareReleases\ReleaseDetails;

/**
 * A program on the server host that watches a camera at a door (docs/design.md HW-18, HW-17): a person shows
 * the camera a badge or a session pass, and it asks the access check as a reader does, opens the door it is set
 * to by the unlock any admin uses (HW-16), and speaks the answer through the camera. It reads no card. It is
 * located at an area alone, since at a tool the check opens a session that a camera cannot end. It draws
 * nothing, takes no releases, and is installed by hand. Its settings say how its camera's stream is opened,
 * the camera's address, user, password and stream path, how many frames a second are read and which
 * are decoded, the door it opens and for how long, and what the
 * camera says when a code is allowed and when it is refused. A camera type is a name the program knows; the
 * server knows only which of them have recorded messages.
 */
final readonly class CameraBarcodeReader implements HardwareTypeDefinition
{
    /** The camera types: a named one adds what that camera can do, and any RTSP camera works as `rtsp`. */
    private const array CAMERA_TYPES = ['reolinkDoorbell', 'rtsp'];

    /** The camera type that has no recorded messages. */
    private const string PLAIN_RTSP = 'rtsp';

    /** What the camera may say: nothing, a message recorded on it, or words spoken through it. */
    private const array SAYS = ['nothing', 'quickReply', 'speech'];

    /** The words of each of those, as the form draws them. */
    private const array SAYS_WORDS = ['Does nothing', 'Plays a quick reply', 'Speaks words'];

    /** The choice that plays a message recorded on the camera. */
    private const string QUICK_REPLY = 'quickReply';

    /** The choice that speaks words through the camera. */
    private const string SPEECH = 'speech';

    /** What a host is: a name or an IP address, with a port where it is not the usual one. */
    private const string ADDRESS_PATTERN = '^[A-Za-z0-9](?:[A-Za-z0-9.-]{0,251}[A-Za-z0-9])?(?::[0-9]{1,5})?$';

    /** One line with no control character, as a value a piece shows is (HW-9). */
    private const string ONE_LINE_PATTERN = '^[^\x00-\x1F\x7F]*$';

    /**
     * Its own permissions.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::AccessAccessCheck, Permission::AccessHardwareUnlock];
    }

    /**
     * Where a piece may be located.
     *
     * @return list<HardwareLocationType>
     */
    #[\Override]
    public function locationTypes(): array
    {
        return [HardwareLocationType::Area];
    }

    /**
     * Its pace, in seconds.
     */
    #[\Override]
    public function pace(): int
    {
        return 120;
    }

    /**
     * What a new piece reads.
     *
     * @return list<AccessCredentialType>
     */
    #[\Override]
    public function startingCredentialTypes(): array
    {
        return AccessCredentialType::codes();
    }

    /**
     * What a piece may read.
     *
     * @return list<AccessCredentialType>
     */
    #[\Override]
    public function credentialTypes(): array
    {
        return AccessCredentialType::codes();
    }

    /**
     * Whether a piece may call over plain HTTP.
     */
    #[\Override]
    public function canUsePlainHttp(): bool
    {
        return false;
    }

    /**
     * Whether a piece holds a latch.
     */
    #[\Override]
    public function hasLatch(): bool
    {
        return false;
    }

    /**
     * Whether a piece is pointed at one session.
     */
    #[\Override]
    public function isPointedAtSession(): bool
    {
        return false;
    }

    /**
     * The layouts it draws.
     *
     * @return list<HardwareLayout>
     */
    #[\Override]
    public function layouts(): array
    {
        return [];
    }

    /**
     * What its releases say.
     */
    #[\Override]
    public function releases(): ?ReleaseDetails
    {
        return null;
    }

    /**
     * How a piece is given its key.
     */
    #[\Override]
    public function keyDelivery(): HardwareKeyDelivery
    {
        return HardwareKeyDelivery::Typed;
    }

    /**
     * Its settings, in the order a form draws them.
     *
     * @return list<HardwareSetting>
     */
    #[\Override]
    public function settings(): array
    {
        return [
            new HardwareSetting('cameraType', HardwareSettingType::Choice, false, self::PLAIN_RTSP, 'Camera type', 'How the camera\'s stream is opened and how it speaks. Any RTSP camera works as rtsp; a named type adds what that camera can do.', choices: self::CAMERA_TYPES, choiceLabels: ['Reolink video doorbell', 'Any RTSP camera']),
            new HardwareSetting('address', HardwareSettingType::Text, false, null, 'Camera address', 'The camera\'s host name or IP address on the building\'s network, with a port where it is not the usual one.', maxLength: 253, pattern: self::ADDRESS_PATTERN, format: 'a host name or an IP address, with a port after a colon where it is not the usual one, such as 192.0.2.20 or 192.0.2.20:554'),
            new HardwareSetting('user', HardwareSettingType::Text, true, null, 'Camera user', maxLength: 64, pattern: self::ONE_LINE_PATTERN, format: 'the user on one line, at most 64 characters'),
            new HardwareSetting('password', HardwareSettingType::Secret, true, null, 'Camera password', maxLength: 128, format: 'the password on one line, at most 128 characters'),
            new HardwareSetting('streamPath', HardwareSettingType::Text, true, null, 'Stream path', 'Left empty, the camera type\'s usual path is used.', maxLength: 200, pattern: '^/[^\s]*$', format: 'a path that begins with a slash and holds no space, at most 200 characters'),
            new HardwareSetting('framesPerSecond', HardwareSettingType::Integer, false, 4, 'Frames read a second', 'How many frames a second are read for a code. More reads a code sooner and costs more processing.', ranges: [[1, 10]]),
            new HardwareSetting('decodeFrames', HardwareSettingType::Choice, false, 'all', 'Frames decoded', 'Key frames only costs far less processing on a large stream, and reads a code only as often as the camera sends a key frame, usually every second or two.', choices: ['all', 'keyFramesOnly'], choiceLabels: ['Every frame', 'Key frames only']),
            new HardwareSetting('door', HardwareSettingType::Hardware, true, null, 'Door to open', 'The hardware whose door opens when a code is allowed. Left empty, nothing opens.', format: 'hardware that holds a lock'),
            new HardwareSetting('openSeconds', HardwareSettingType::Integer, false, 10, 'Open for (seconds)', ranges: [[5, 60]]),
            new HardwareSetting('allowedSays', HardwareSettingType::Choice, false, 'nothing', 'When someone is let in, the camera', 'What the camera does when the check lets the person in.', choices: self::SAYS, choiceLabels: self::SAYS_WORDS),
            new HardwareSetting('allowedQuickReply', HardwareSettingType::Integer, true, null, 'Quick reply when let in', 'The number of the message recorded on the camera that plays when someone is let in.', ranges: [[0, 99]], usedWhen: ['setting' => 'allowedSays', 'choices' => [self::QUICK_REPLY]]),
            new HardwareSetting('allowedSpeech', HardwareSettingType::Text, true, null, 'Words when let in', 'Spoken through the camera when someone is let in, such as Welcome.', maxLength: 200, pattern: self::ONE_LINE_PATTERN, format: 'the words on one line, at most 200 characters', usedWhen: ['setting' => 'allowedSays', 'choices' => [self::SPEECH]]),
            new HardwareSetting('refusedSays', HardwareSettingType::Choice, false, 'nothing', 'When someone is turned away, the camera', 'What the camera does when the check turns the person away.', choices: self::SAYS, choiceLabels: self::SAYS_WORDS),
            new HardwareSetting('refusedQuickReply', HardwareSettingType::Integer, true, null, 'Quick reply when turned away', 'The number of the message recorded on the camera that plays when someone is turned away.', ranges: [[0, 99]], usedWhen: ['setting' => 'refusedSays', 'choices' => [self::QUICK_REPLY]]),
            new HardwareSetting('refusedSpeech', HardwareSettingType::Text, true, null, 'Words when turned away', 'Spoken through the camera when someone is turned away, such as Sorry, you can\'t come in now.', maxLength: 200, pattern: self::ONE_LINE_PATTERN, format: 'the words on one line, at most 200 characters', usedWhen: ['setting' => 'refusedSays', 'choices' => [self::SPEECH]]),
        ];
    }

    /**
     * The faults across its settings: no address, which has no value to start from and so is given whenever the
     * settings are set; a quick reply chosen with no number, or on a camera type that has no recorded
     * messages; and words chosen with none given.
     *
     * @param  array<string, int|string|bool|null>  $values  Every setting's value, by name.
     * @return array<string, string>
     */
    #[\Override]
    public function settingFaults(array $values): array
    {
        $faults = [];
        if (($values['address'] ?? null) === null) {
            $faults['address'] = 'Enter the camera\'s address.';
        }
        foreach (['allowed', 'refused'] as $when) {
            $says = $values[$when.'Says'] ?? null;
            if ($says === self::QUICK_REPLY && ($values['cameraType'] ?? null) === self::PLAIN_RTSP) {
                $faults[$when.'Says'] = 'This camera type has no recorded messages.';
            } elseif ($says === self::QUICK_REPLY && ($values[$when.'QuickReply'] ?? null) === null) {
                $faults[$when.'QuickReply'] = 'Give the message\'s number.';
            } elseif ($says === self::SPEECH && in_array($values[$when.'Speech'] ?? null, [null, ''], true)) {
                $faults[$when.'Speech'] = 'Give the words.';
            }
        }

        return $faults;
    }
}

<?php

declare(strict_types=1);

namespace App\Http\Requests\Badges;

use App\Http\Requests\ApiRequest;
use App\Services\Badges\BadgeEnrollments;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\InputDefault;
use App\Support\Contract\NotARecord;

/**
 * The input of enrolling a phone for the badge (docs/design.md ACC-5, ACC-26): the public key the phone
 * made, what to list it by, and the device the client enrolls for.
 */
#[Describes('The phone\'s Ed25519 public key: its 32 raw bytes in base64url with no padding, 43 characters. A key is enrolled once, ever.', field: 'publicKey')]
#[Describes('What the phone is listed by, so it can be told from the person\'s others and revoked by itself.', field: 'name')]
#[Describes('A stable id of the device the client enrolls for, of the client\'s own choosing: 1 to 100 letters, digits, `_` and `-`. Where the person already has an enrollment not revoked under the same id, that one is revoked as this one is made, before the count against the limit, and the person is not told of a new phone. It reaches only the person\'s own enrollments.', field: 'deviceId')]
#[NotARecord('deviceId', 'A stable id of the device the client chose itself, which the enrollment\'s own code compares with the person\'s own enrollments, and no record.')]
#[InputDefault('name', BadgeEnrollments::DEFAULT_NAME)]
#[Example(['publicKey' => '7fx1GktXkGDv-ESES_BBZgOQYMWYmRAFZGBsULhpgcE', 'name' => 'Sample phone', 'deviceId' => 'q7Lm2Xc9Rt4Vb8Nk3Hs6Wd'])]
final class EnrollBadgeRequest extends ApiRequest
{
    /**
     * The key, the name and the device. 43 characters of base64url are 32 bytes exactly where the last is one of the
     * sixteen that leave no bits over.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'publicKey' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{42}[AEIMQUYcgkosw048]$/'],
            'name' => ['sometimes', 'string', 'min:1', 'max:100'],
            'deviceId' => ['sometimes', 'string', 'regex:/^[A-Za-z0-9_-]{1,100}\z/'],
        ];
    }

    /**
     * The public key, as it is kept.
     */
    public function publicKey(): string
    {
        return (string) $this->validated('publicKey');
    }

    /**
     * What the phone is listed by.
     */
    public function name(): string
    {
        return (string) $this->validated('name', InputDefault::of(self::class, 'name'));
    }

    /**
     * The device the client enrolls for.
     *
     * @return ?string Null where the client named none.
     */
    public function deviceId(): ?string
    {
        $deviceId = $this->validated('deviceId');

        return is_string($deviceId) ? $deviceId : null;
    }
}

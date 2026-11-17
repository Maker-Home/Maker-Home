<?php

declare(strict_types=1);

namespace App\Http\Requests\Badges;

use App\Http\Requests\ApiRequest;
use App\Services\Badges\BadgeEnrollments;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\InputDefault;

/**
 * The input of enrolling a phone for the badge (docs/design.md ACC-5, ACC-26): the public key the phone
 * made, and what to list it by.
 */
#[Describes('The phone\'s Ed25519 public key: its 32 raw bytes in base64url with no padding, 43 characters. A key is enrolled once, ever.', field: 'publicKey')]
#[Describes('What the phone is listed by, so it can be told from the person\'s others and revoked by itself.', field: 'name')]
#[InputDefault('name', BadgeEnrollments::DEFAULT_NAME)]
#[Example(['publicKey' => '7fx1GktXkGDv-ESES_BBZgOQYMWYmRAFZGBsULhpgcE', 'name' => 'Sample phone'])]
final class EnrollBadgeRequest extends ApiRequest
{
    /**
     * The key and the name. 43 characters of base64url are 32 bytes exactly where the last is one of the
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
}

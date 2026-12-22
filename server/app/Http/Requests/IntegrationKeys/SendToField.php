<?php

declare(strict_types=1);

namespace App\Http\Requests\IntegrationKeys;

use App\Http\Requests\ApiRequest;

/**
 * The field `sendTo` of making a key tied to hardware and of replacing one (docs/design.md HW-4): the IPv4
 * address on the building's network of a piece whose type says its key is sent, which the server sends the
 * new key to. Whether it may be sent there is the operation's to answer.
 */
final readonly class SendToField
{
    /** The field. */
    public const string FIELD = 'sendTo';

    /** What a person is told for an address that is not an IPv4 address. */
    public const string NOT_AN_ADDRESS = 'That isn\'t an IP address. Type one like 192.0.2.25.';

    /** What the contract says of it. */
    public const string WORDS = 'The IPv4 address on the building\'s network of the piece of hardware the key is tied to, for a type whose keyDelivery is sent (x-catalogues.hardwareTypes): the server sends the new key there, by plain HTTP, and the answer\'s send says whether the piece took it. Refused as invalidArgument for any other type, for a key tied to no hardware, while the setting legacyHardwareServerAddress is empty or plain HTTP for legacy hardware is off, and for an address the server may not call. The key is made, and kept, whether or not the piece takes it.';

    /**
     * Its rules.
     *
     * @return list<string>
     */
    public static function rules(): array
    {
        return ['sometimes', 'string', 'regex:/^((25[0-5]|2[0-4][0-9]|1[0-9]{2}|[1-9]?[0-9])\.){3}(25[0-5]|2[0-4][0-9]|1[0-9]{2}|[1-9]?[0-9])$/'];
    }

    /**
     * What a person is told for an address that is not one.
     *
     * @return array<string, string>
     */
    public static function messages(): array
    {
        return [self::FIELD.'.string' => self::NOT_AN_ADDRESS, self::FIELD.'.regex' => self::NOT_AN_ADDRESS];
    }

    /**
     * The address sent; null where none was.
     *
     * @param  ApiRequest  $request  The request, validated.
     */
    public static function of(ApiRequest $request): ?string
    {
        $address = $request->validated(self::FIELD);

        return is_string($address) ? $address : null;
    }
}

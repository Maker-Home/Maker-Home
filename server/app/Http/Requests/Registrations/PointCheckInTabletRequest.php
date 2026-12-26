<?php

declare(strict_types=1);

namespace App\Http\Requests\Registrations;

use App\Http\Requests\ApiRequest;
use App\Support\Api\InputIdNames;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\JudgedAsPath;

/**
 * The input of pointing a check-in tablet at a session (HW-11): the tablet. Whether that id
 * names a tablet the caller may reach is the operation's to answer, as not found.
 */
#[Example(['hardwareId' => 'Jx4pS9mC'])]
#[Describes('The check-in tablet pointed at the session.', field: 'hardwareId')]
#[JudgedAsPath('hardwareId')]
final class PointCheckInTabletRequest extends ApiRequest
{
    /** What a public id is. */
    private const string ID_PATTERN = 'regex:'.InputIdNames::ID_PATTERN;

    /**
     * The fields.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return ['hardwareId' => ['required', 'string', self::ID_PATTERN]];
    }

    /**
     * The tablet's public id.
     */
    public function hardwareId(): string
    {
        return (string) $this->validated('hardwareId');
    }
}

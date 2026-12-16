<?php

declare(strict_types=1);

namespace App\Http\Requests\Hardware;

use App\Http\Requests\ApiRequest;
use App\Support\Api\InputIdNames;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\HardwareReleases\ReleaseVersion;
use App\Support\IntegrationKeys\StatedClient;

/**
 * The input of ordering a piece of hardware to run a release (docs/design.md HW-15): the release, and the
 * version the piece stated when the form was drawn, both sent, since the order is made from what the form
 * showed.
 */
#[Describes('The order, whole: both fields are sent.')]
#[Describes('The id of the release to run, of the hardware\'s own type: a later one, or an earlier one, which is going back.', field: 'releaseId')]
#[Describes('The version the hardware stated it runs, as its read gave it in software.version when the form was drawn; null where it stated none. Where it now states another, the order is refused as changed since it was read, and is made again.', field: 'softwareVersion')]
#[Example(['releaseId' => 'R7kM2xQ9', 'softwareVersion' => '0.3.0'])]
final class InstallHardwareReleaseRequest extends ApiRequest
{
    /**
     * The fields, both required.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'releaseId' => ['required', 'string', 'regex:'.InputIdNames::ID_PATTERN],
            'softwareVersion' => ['present', 'nullable', 'string', 'min:1', 'max:'.StatedClient::VERSION_LENGTH],
        ];
    }

    /**
     * The release's id.
     */
    public function releaseId(): string
    {
        return (string) $this->validated('releaseId');
    }

    /**
     * The version the hardware stated when the form was drawn; null for none. It is compared as text, as
     * the hardware stated it, and need not be numbered ({@see ReleaseVersion}).
     */
    public function softwareVersion(): ?string
    {
        $version = $this->validated('softwareVersion');

        return is_string($version) ? $version : null;
    }
}

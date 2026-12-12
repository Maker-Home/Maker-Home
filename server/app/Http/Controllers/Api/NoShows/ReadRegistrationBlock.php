<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\NoShows;

use App\Http\Resources\NoShows\RegistrationBlock;
use App\Models\NoShows\RegistrationBlock as RegistrationBlockRecord;
use App\Services\NoShows\RegistrationBlockResources;

/**
 * Read one block from registering (docs/design.md EVT-21), as the list answers it. It is read by its own
 * permission, whoever its person is (SEC-10).
 */
final readonly class ReadRegistrationBlock
{
    /**
     * @param  RegistrationBlockResources  $resources  The answer.
     */
    public function __construct(private RegistrationBlockResources $resources) {}

    /**
     * The block.
     *
     * @param  RegistrationBlockRecord  $registrationBlockId  The block the path names.
     */
    public function __invoke(RegistrationBlockRecord $registrationBlockId): RegistrationBlock
    {
        return $this->resources->of([$registrationBlockId])[0];
    }
}

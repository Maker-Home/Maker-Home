<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Providers;

use App\Http\Resources\Providers\Provider;
use App\Http\Resources\Providers\ProviderAnswers;
use App\Support\Integrations\InstalledProvider;
use App\Support\Refusal;

/**
 * Read one provider (docs/design.md INT-2, INT-4, INT-6): its capability and interface version, the
 * abilities it declares, the settings it needs and whether each is set, and the least authority its key
 * needs at the outside system. A secret is never shown.
 */
final readonly class ReadProvider
{
    /**
     * @param  ProviderAnswers  $answers  Makes the answer.
     */
    public function __construct(private ProviderAnswers $answers) {}

    /**
     * Read it.
     *
     * @param  InstalledProvider  $providerId  The provider the path named.
     * @return Provider|Refusal A refusal with code `notFound` for one the API does not name.
     */
    public function __invoke(InstalledProvider $providerId): Provider|Refusal
    {
        return $this->answers->one($providerId);
    }
}

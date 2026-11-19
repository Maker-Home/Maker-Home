<?php

declare(strict_types=1);

namespace App\Services\Documents;

use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Support\ActedBy;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Who makes a version of a document (docs/design.md CNT-4, API-22): the person a token names, alone or beside a
 * key, or an integration key that calls alone, which the version then names in place of a person, and the audit
 * trail names too. Making a document, publishing a version, retiring one and putting or removing a file each
 * write a version, so each asks here.
 */
final readonly class DocumentAuthors
{
    /** The column a version keeps a key in. */
    private const string KEY_COLUMN = 'document_versions.made_by_integration_key_id';

    /**
     * @param  ActedByCaller  $actors  Who the caller acts as.
     * @param  KeyColumns  $keyColumns  Whether a version keeps a key yet.
     */
    public function __construct(
        private ActedByCaller $actors,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Who the caller writes as.
     *
     * @param  Request  $request  A request that passed the API layer.
     * @return ActedBy|Refusal A refusal with code `noCredential` for a caller that is neither a person nor a key
     *                         alone, or `unavailable` for a key while the column that keeps it is pending.
     */
    public function of(Request $request): ActedBy|Refusal
    {
        $by = $this->actors->of(Caller::of($request));
        if ($by === null) {
            return StandardRefusals::noCredential();
        }

        return $this->keyColumns->refusal($by, 'write documents', [self::KEY_COLUMN]) ?? $by;
    }
}

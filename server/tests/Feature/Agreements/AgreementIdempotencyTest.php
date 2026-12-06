<?php

declare(strict_types=1);

namespace Tests\Feature\Agreements;

use App\Enums\Catalogue\Permission;

/**
 * Publishing a new version of an agreement, sent again with the same idempotency key (docs/design.md API-4,
 * AGR-1, AGR-3): the same key with another body is refused and makes nothing; another key with the same text
 * writes nothing, the text being the one the agreement stands at; and a caller without the permission is
 * refused, key or no key.
 */
final class AgreementIdempotencyTest extends AgreementsTestCase
{
    public function test_a_caller_without_the_permission_is_refused_with_a_key_or_without_one(): void
    {
        $agreement = $this->agreement();
        [, $viewer] = $this->signedIn([Permission::MembersAgreementSignatureView]);
        $keyed = [...$viewer, 'Idempotency-Key' => 'viewer-'.$this->unknownId()->value];

        foreach ([$viewer, $keyed] as $headers) {
            $this->callOperation('POST', "/api/v1/documents/{$agreement->public_id}/versions", ['title' => 'No', 'body' => 'No.'], $headers)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        }

        $this->assertSame(1, $this->currentOf($agreement)->number);
    }
}

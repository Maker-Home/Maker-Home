<?php

declare(strict_types=1);

namespace Tests\Feature\Agreements;

use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Models\Documents\DocumentVersion;
use App\Services\Agreements\SignAgainMoments;
use App\Services\Memberships\MembershipDays;
use App\Support\Memberships\MembershipFacts;
use Illuminate\Support\Facades\DB;

/**
 * Publishing a new version of an agreement, sent again with the same idempotency key (docs/design.md API-4,
 * AGR-1, AGR-3): a repeat with the same body is answered as the first and does the thing once, so one
 * version is written, audited once and announced once, and a day to sign again by is set once and told
 * once; the same key with another body is refused and makes nothing; another key with the same text writes
 * nothing, the text being the one the agreement stands at; and a caller without the permission is refused,
 * key or no key.
 */
final class AgreementIdempotencyTest extends AgreementsTestCase
{
    public function test_a_version_published_again_with_the_same_key_is_published_audited_announced_and_told_once(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesDocumentSigningDelete, Permission::MessagesDocumentSigningEdit]);
        $agreement = $this->agreement();
        $signer = $this->people->person();
        $this->sign($agreement, $signer);
        $day = MembershipFacts::addDays($this->app->make(MembershipDays::class)->today(), 20);
        $path = "/api/v1/documents/{$agreement->public_id}/versions";
        $body = ['title' => $this->currentOf($agreement)->title, 'body' => 'The second text.', 'signAgainBy' => $day];
        $headers = [...$this->withTagOf("/api/v1/documents/{$agreement->public_id}", $as), 'Idempotency-Key' => 'publish-'.$this->unknownId()->value];

        $first = $this->callOperation('POST', $path, $body, $headers)->assertStatus(201);
        $again = $this->callOperation('POST', $path, $body, $headers)->assertStatus(201);

        $this->assertSame($first->json(), $again->json());
        $this->assertSame('no-store', $again->headers->get('Cache-Control'));
        $again->assertJsonPath('version', 2);
        $versions = $this->stored(DocumentVersion::class)->where('document_id', $agreement->id)->orderBy('number')->get();
        $this->assertSame([1, 2], $versions->pluck('number')->all());
        $this->assertSame([null, $day], $versions->pluck('sign_again_by')->all(), 'The day to sign again by is set once.');
        $this->assertSame(1, DB::table('audit_entries')->where('operation_id', 'publishDocumentVersion')->where('record_public_id', $versions->sole(static fn (DocumentVersion $version): bool => $version->number === 2)->public_id)->count());
        $this->assertSame(1, $this->versionsAnnounced($agreement->public_id), 'The new version is announced once.');
        $this->app->make(SignAgainMoments::class)->announce();
        $this->assertSame(1, DB::table('hook_outbox')->where('name', HookName::AgreementSignAgainDue->value)->whereRaw("ids->>'personId' = ?", [$signer->public_id])->whereRaw("ids->>'documentId' = ?", [$agreement->public_id])->count(), 'The signer is told once.');

        $this->callOperation('POST', $path, [...$body, 'body' => 'Other words.'], $headers)->assertStatus(409)->assertJsonPath('error.code', 'idempotencyKeyReused');
        $this->assertSame(2, $this->currentOf($agreement)->number);

        $this->callOperation('POST', $path, [...$body, 'signAgainBy' => null], [...$this->withTagOf("/api/v1/documents/{$agreement->public_id}", $as), 'Idempotency-Key' => 'another-'.$this->unknownId()->value])->assertStatus(201)->assertJsonPath('version', 2);
        $this->assertSame(2, $this->currentOf($agreement)->number, 'The text the agreement stands at, sent again, writes nothing.');
    }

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

    /**
     * How many versions of an agreement the outbox holds announced as published.
     *
     * @param  string  $documentId  The agreement's document's id.
     */
    private function versionsAnnounced(string $documentId): int
    {
        return DB::table('hook_outbox')->where('name', HookName::AgreementVersionPublished->value)->whereRaw("ids->>'documentId' = ?", [$documentId])->count();
    }
}

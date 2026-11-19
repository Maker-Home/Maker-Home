<?php

declare(strict_types=1);

namespace Tests\Feature\Agreements;

use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Models\Agreements\Agreement;
use App\Models\Agreements\AgreementVersion;
use App\Services\Agreements\SignAgainMoments;
use App\Services\Memberships\MembershipDays;
use App\Support\Memberships\MembershipFacts;
use Illuminate\Support\Facades\DB;

/**
 * Making an agreement and publishing a new version of one, each sent again with the same idempotency key
 * (docs/design.md API-4, AGR-1, AGR-3): a repeat with the same body is answered as the first and does the
 * thing once, so one record is made, audited once and announced once, and a day to sign again by is set
 * once and told once; the same key with another body is refused and makes nothing; another key makes a
 * second, as a call without a key does; and a caller without the permission is refused, key or no key.
 */
final class AgreementIdempotencyTest extends AgreementsTestCase
{
    public function test_an_agreement_made_again_with_the_same_key_is_made_once_and_another_body_is_refused(): void
    {
        [, $as] = $this->signedIn([Permission::MembersAgreementManage]);
        $key = 'waiver'.bin2hex(random_bytes(4));
        $body = ['key' => $key, 'name' => 'Liability waiver', 'text' => 'The words.'];
        $headers = [...$as, 'Idempotency-Key' => 'create-'.$this->unknownId()->value];

        $first = $this->callOperation('POST', '/api/v1/agreements', $body, $headers)->assertStatus(201);
        $again = $this->callOperation('POST', '/api/v1/agreements', $body, $headers)->assertStatus(201);

        $this->assertSame($first->json(), $again->json());
        $this->assertSame('no-store', $again->headers->get('Cache-Control'));
        $agreement = $this->stored(Agreement::class)->where('key', $key)->sole();
        $this->assertSame(1, DB::table('audit_entries')->where('record_type', 'agreement')->where('record_public_id', $agreement->public_id)->count());
        $this->assertSame(1, $this->stored(AgreementVersion::class)->where('agreement_id', $agreement->id)->count());
        $this->assertSame(1, $this->versionsAnnounced($key));

        $other = 'other'.bin2hex(random_bytes(4));
        $this->callOperation('POST', '/api/v1/agreements', [...$body, 'key' => $other], $headers)->assertStatus(409)->assertJsonPath('error.code', 'idempotencyKeyReused');
        $this->assertSame(0, $this->stored(Agreement::class)->where('key', $other)->count());
    }

    public function test_a_version_published_again_with_the_same_key_is_published_audited_announced_and_told_once(): void
    {
        [, $as] = $this->signedIn([Permission::MembersAgreementManage]);
        $agreement = $this->agreement();
        $signer = $this->people->person();
        $this->sign($agreement, $signer);
        $day = MembershipFacts::addDays($this->app->make(MembershipDays::class)->today(), 20);
        $path = "/api/v1/agreements/{$agreement->key}/versions";
        $body = ['text' => 'The second text.', 'signAgainBy' => $day];
        $headers = [...$as, 'Idempotency-Key' => 'publish-'.$this->unknownId()->value];

        $first = $this->callOperation('POST', $path, $body, $headers)->assertStatus(201);
        $again = $this->callOperation('POST', $path, $body, $headers)->assertStatus(201);

        $this->assertSame($first->json(), $again->json());
        $this->assertSame('no-store', $again->headers->get('Cache-Control'));
        $again->assertJsonPath('number', 2)->assertJsonPath('signAgainBy', $day);
        $versions = $this->stored(AgreementVersion::class)->where('agreement_id', $agreement->id)->orderBy('number')->get();
        $this->assertSame([1, 2], $versions->pluck('number')->all());
        $this->assertSame([null, $day], $versions->pluck('sign_again_by')->all(), 'The day to sign again by is set once.');
        $this->assertSame(1, DB::table('audit_entries')->where('operation_id', 'publishAgreementVersion')->where('record_public_id', $versions->sole(static fn (AgreementVersion $version): bool => $version->number === 2)->public_id)->count());
        $this->assertSame(2, $this->versionsAnnounced($agreement->key), 'The new version is announced once, beside the first.');
        $this->app->make(SignAgainMoments::class)->announce();
        $this->assertSame(1, DB::table('hook_outbox')->where('name', HookName::AgreementSignAgainDue->value)->whereRaw("ids->>'personId' = ?", [$signer->public_id])->whereRaw("facts->>'agreementKey' = ?", [$agreement->key])->count(), 'The signer is told once.');

        $this->callOperation('POST', $path, ['text' => 'Other words.', 'signAgainBy' => $day], $headers)->assertStatus(409)->assertJsonPath('error.code', 'idempotencyKeyReused');
        $this->assertSame(2, $this->currentOf($agreement)->number);

        $this->callOperation('POST', $path, $body, [...$as, 'Idempotency-Key' => 'another-'.$this->unknownId()->value])->assertStatus(201)->assertJsonPath('number', 3);
        $this->callOperation('POST', $path, $body, $as)->assertStatus(201)->assertJsonPath('number', 4);
    }

    public function test_a_caller_without_the_permission_is_refused_with_a_key_or_without_one(): void
    {
        $agreement = $this->agreement();
        [, $viewer] = $this->signedIn([Permission::MembersAgreementView]);
        $keyed = [...$viewer, 'Idempotency-Key' => 'viewer-'.$this->unknownId()->value];
        $key = 'viewerMade'.bin2hex(random_bytes(3));

        foreach ([$viewer, $keyed] as $headers) {
            $this->callOperation('POST', '/api/v1/agreements', ['key' => $key, 'name' => 'No', 'text' => 'No.'], $headers)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
            $this->callOperation('POST', "/api/v1/agreements/{$agreement->key}/versions", ['text' => 'No.'], $headers)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        }

        $this->assertSame(0, $this->stored(Agreement::class)->where('key', $key)->count());
        $this->assertSame(1, $this->currentOf($agreement)->number);
    }

    /**
     * How many versions of an agreement the outbox holds announced as published.
     *
     * @param  string  $key  The agreement's key.
     */
    private function versionsAnnounced(string $key): int
    {
        return DB::table('hook_outbox')->where('name', HookName::AgreementVersionPublished->value)->whereRaw("facts->>'agreementKey' = ?", [$key])->count();
    }
}

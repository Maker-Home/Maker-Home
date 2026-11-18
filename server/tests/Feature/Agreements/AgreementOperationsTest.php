<?php

declare(strict_types=1);

namespace Tests\Feature\Agreements;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Models\Agreements\Agreement;
use App\Models\Agreements\AgreementVersion;
use App\Services\Agreements\AgreementBook;
use App\Services\Memberships\MembershipDays;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The operations on agreements and their versions (docs/design.md AGR-1, AGR-3, MEM-6): anyone lists
 * them and reads a version's exact text; an admin who manages them makes one with its first version,
 * changes its name, its hold on memberships and its signatures' lifetime, and publishes a new version.
 * Each is answered as it declares, refuses a field it does not declare and a key it does not know, and
 * leaves a version as it was published.
 */
final class AgreementOperationsTest extends AgreementsTestCase
{
    public function test_an_agreement_is_made_with_its_first_version_audited_announced_and_answered_as_declared(): void
    {
        [$admin, $as] = $this->signedIn([Permission::MembersAgreementManage]);
        $key = 'waiver'.bin2hex(random_bytes(4));

        $response = $this->callOperation('POST', '/api/v1/agreements', ['key' => $key, 'name' => 'Liability waiver', 'text' => 'The words.', 'holdsMemberships' => true], $as);

        $response->assertStatus(201);
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame(['key', 'name', 'holdsMembershipsFrom', 'signatureLifetimeDays', 'currentVersion', 'createdAt', 'updatedAt'], array_keys((array) $response->json()));
        $response->assertJsonPath('key', $key)->assertJsonPath('holdsMembershipsFrom', $this->fixture->day(1))->assertJsonPath('signatureLifetimeDays', null)->assertJsonPath('currentVersion.number', 1);
        $agreement = $this->stored(Agreement::class)->where('key', $key)->sole();
        $entry = DB::table('audit_entries')->where('record_type', 'agreement')->where('record_public_id', $agreement->public_id)->sole();
        $this->assertSame(['created', $admin->public_id, 'createAgreement'], [$entry->action, $entry->actor_person_id, $entry->operation_id]);
        $this->assertSame(1, DB::table('hook_outbox')->where('name', 'agreement.versionPublished')->whereRaw("facts->>'agreementKey' = ?", [$key])->count());

        $this->callOperation('POST', '/api/v1/agreements', ['key' => $key, 'name' => 'Again', 'text' => 'Again.'], $as)->assertStatus(409)->assertJsonPath('error.code', 'agreementKeyTaken')->assertJsonStructure(['error' => ['fields' => ['key']]]);
        $this->callOperation('POST', '/api/v1/agreements', ['key' => 'Not a key', 'name' => 'Bad', 'text' => 'Bad.'], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['key']]]);
        $this->callOperation('POST', '/api/v1/agreements', ['key' => 'extra'.bin2hex(random_bytes(3)), 'name' => 'Extra', 'text' => 'Extra.', 'expires' => true], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['expires']]]);
        $this->callOperation('POST', '/api/v1/agreements', ['key' => 'zero'.bin2hex(random_bytes(3)), 'name' => 'Zero', 'text' => 'Zero.', 'signatureLifetimeDays' => 0], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['signatureLifetimeDays']]]);
        $this->assertSame(1, $this->stored(Agreement::class)->where('key', $key)->count());
    }

    public function test_anyone_lists_the_agreements_and_reads_a_versions_exact_text(): void
    {
        $agreement = $this->agreement();
        $this->book->publish($agreement, 'The second text.');

        $page = $this->callOperation('GET', '/api/v1/agreements?limit=200')->assertStatus(200);
        $this->assertSame(['items', 'nextCursor'], array_keys((array) $page->json()));
        $listed = collect((array) $page->json('items'))->firstWhere('key', $agreement->key);
        $this->assertSame(2, $listed['currentVersion']['number']);

        $first = $this->callOperation('GET', "/api/v1/agreements/{$agreement->key}/versions/1")->assertStatus(200);
        $this->assertSame(['agreementKey', 'number', 'text', 'takesEffectAt', 'signAgainBy', 'current'], array_keys((array) $first->json()));
        $first->assertJsonPath('text', 'The first text.')->assertJsonPath('current', false);
        $this->callOperation('GET', "/api/v1/agreements/{$agreement->key}/versions/2")->assertStatus(200)->assertJsonPath('text', 'The second text.')->assertJsonPath('current', true);

        $unknown = $this->callOperation('GET', "/api/v1/agreements/{$agreement->key}/versions/3")->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->assertSame($unknown->getContent(), $this->callOperation('GET', '/api/v1/agreements/noSuchAgreement/versions/1')->assertStatus(404)->getContent());
        $this->callOperation('GET', "/api/v1/agreements/{$agreement->key}/versions/01")->assertStatus(404);
        $this->callOperation('GET', "/api/v1/agreements/{$agreement->key}/versions/1?detail=all")->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['detail']]]);
        $this->callOperation('GET', '/api/v1/agreements?cursor=madeUp')->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['cursor']]]);
    }

    public function test_the_current_version_is_read_without_its_text_and_what_joining_asks_to_sign_carries_it(): void
    {
        $this->holdFrom($this->fixture->day(0));
        $agreement = $this->agreement();
        $this->book->publish($agreement, 'The second text.');

        $current = $this->currentOf($agreement);

        $this->assertSame(2, $current->number);
        $this->assertSame(AgreementBook::VERSION_FACTS, array_keys($current->getAttributes()), 'The text is not loaded to read a number.');
        $this->travelTo(CarbonImmutable::now()->addDay());
        $toSign = collect($this->signatures->stillToSign($this->people->person(), $this->days()->now()))->firstWhere('id', $current->id);
        $this->assertInstanceOf(AgreementVersion::class, $toSign);
        $this->assertSame('The second text.', $toSign->text);
    }

    public function test_a_new_version_takes_the_next_number_leaves_the_earlier_untouched_and_earlier_signers_current(): void
    {
        [, $as] = $this->signedIn([Permission::MembersAgreementManage]);
        $agreement = $this->agreement();
        $signer = $this->people->person();
        $this->sign($agreement, $signer);
        $first = $this->currentOf($agreement);

        $response = $this->callOperation('POST', "/api/v1/agreements/{$agreement->key}/versions", ['text' => 'The second text.'], $as)->assertStatus(201);

        $response->assertJsonPath('number', 2)->assertJsonPath('current', true)->assertJsonPath('text', 'The second text.');
        $this->assertSame(2, $this->currentOf($agreement)->number);
        $this->assertSame(['The first text.', $first->takes_effect_at->format('Uu')], [$this->stored(AgreementVersion::class)->whereKey($first->id)->value('text'), $this->stored(AgreementVersion::class)->whereKey($first->id)->firstOrFail()->takes_effect_at->format('Uu')]);
        $this->assertTrue($this->signatures->isCurrent($signer, $agreement, $this->days()->now()), 'A new version ends nobody\'s currency.');
        $this->assertFalse($this->signatures->isCurrent($this->people->person(), $agreement, $this->days()->now()));
        $this->assertSame(1, DB::table('hook_outbox')->where('name', 'agreement.versionPublished')->whereRaw("facts->>'versionNumber' = '2'")->whereRaw("facts->>'agreementKey' = ?", [$agreement->key])->count());

        $this->callOperation('POST', "/api/v1/agreements/{$agreement->key}/versions", ['text' => " \n\t\u{00A0}"], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['text']]]);
        $this->callOperation('POST', '/api/v1/agreements', ['key' => 'blank'.bin2hex(random_bytes(3)), 'name' => 'Blank', 'text' => '   '], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['text']]]);
        $this->callOperation('POST', "/api/v1/agreements/{$agreement->key}/versions", ['text' => 'Third.', 'number' => 9], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['number']]]);
        $this->callOperation('POST', '/api/v1/agreements/noSuchAgreement/versions', ['text' => 'Third.'], $as)->assertStatus(404);
        $this->assertSame(2, $this->currentOf($agreement)->number);
    }

    public function test_a_text_is_stored_with_line_feeds_however_its_lines_were_ended_and_nothing_else_of_it_changes(): void
    {
        [, $as] = $this->signedIn([Permission::MembersAgreementManage]);
        $agreement = $this->agreement();
        $first = $this->currentOf($agreement);
        $key = 'pasted'.bin2hex(random_bytes(4));

        $this->callOperation('POST', "/api/v1/agreements/{$agreement->key}/versions", ['text' => "One paragraph.\r\n\r\nAnother,\ron a line.\n  Indented.\t"], $as)
            ->assertStatus(201)->assertJsonPath('text', "One paragraph.\n\nAnother,\non a line.\n  Indented.\t");
        $this->callOperation('POST', '/api/v1/agreements', ['key' => $key, 'name' => 'Pasted', 'text' => "First.\r\nSecond."], $as)->assertStatus(201);

        $this->assertSame("One paragraph.\n\nAnother,\non a line.\n  Indented.\t", $this->stored(AgreementVersion::class)->where('agreement_id', $agreement->id)->where('number', 2)->value('text'));
        $made = $this->stored(Agreement::class)->where('key', $key)->sole();
        $this->assertSame("First.\nSecond.", $this->stored(AgreementVersion::class)->where('agreement_id', $made->id)->where('number', 1)->value('text'), 'The first version is stored the same way.');
        $this->assertSame('The first text.', $this->stored(AgreementVersion::class)->whereKey($first->id)->value('text'), 'A text already stored is left as it is.');
    }

    public function test_a_change_sets_what_is_sent_and_never_the_key_or_the_text(): void
    {
        [, $as] = $this->signedIn([Permission::MembersAgreementManage]);
        $agreement = $this->agreement(holdsMemberships: false);
        $path = "/api/v1/agreements/{$agreement->key}";

        $this->callOperation('PATCH', $path, ['name' => 'Renamed', 'signatureLifetimeDays' => 365, 'holdsMemberships' => true], $as)->assertStatus(200)
            ->assertJsonPath('name', 'Renamed')->assertJsonPath('signatureLifetimeDays', 365)->assertJsonPath('holdsMembershipsFrom', $this->fixture->day(1))->assertJsonPath('key', $agreement->key);
        $this->callOperation('PATCH', $path, ['signatureLifetimeDays' => null], $as)->assertStatus(200)->assertJsonPath('signatureLifetimeDays', null)->assertJsonPath('name', 'Renamed');
        $this->callOperation('PATCH', $path, ['holdsMemberships' => false], $as)->assertStatus(200)->assertJsonPath('holdsMembershipsFrom', null);
        $this->callOperation('PATCH', $path, ['key' => 'another'], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['key']]]);
        $this->callOperation('PATCH', $path, ['text' => 'New words.'], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['text']]]);
        $this->callOperation('PATCH', $path, [], $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->callOperation('PATCH', '/api/v1/agreements/noSuchAgreement', ['name' => 'Gone'], $as)->assertStatus(404);

        $this->assertSame('The first text.', $this->book->findVersion($agreement, 1)?->text);
        $this->assertSame(1, $this->currentOf($agreement)->number);
    }

    public function test_agreements_are_made_changed_and_published_only_by_an_admin_who_manages_them_with_a_full_token(): void
    {
        $agreement = $this->agreement();
        [, $viewer] = $this->signedIn([Permission::MembersAgreementView]);
        [, $personal] = $this->signedIn([Permission::MembersAgreementManage], TokenScope::PersonalToken);
        $path = "/api/v1/agreements/{$agreement->key}";

        $this->callOperation('POST', '/api/v1/agreements', ['key' => 'viewerMade', 'name' => 'No', 'text' => 'No.'], $viewer)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('POST', '/api/v1/agreements', ['key' => 'personalMade', 'name' => 'No', 'text' => 'No.'], $personal)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->callOperation('POST', '/api/v1/agreements', ['key' => 'nobodyMade', 'name' => 'No', 'text' => 'No.'])->assertStatus(401);
        $this->callOperation('PATCH', $path, ['name' => 'Changed'], $viewer)->assertStatus(403);
        $this->callOperation('POST', $path.'/versions', ['text' => 'Changed.'], $viewer)->assertStatus(403);

        $this->assertSame(0, $this->stored(Agreement::class)->whereIn('key', ['viewerMade', 'personalMade', 'nobodyMade'])->count());
        $this->assertSame(1, $this->currentOf($agreement)->number);
        $this->assertSame('A sample agreement', $this->stored(Agreement::class)->whereKey($agreement->id)->value('name'));
    }

    /**
     * The organization's days.
     */
    private function days(): MembershipDays
    {
        return $this->app->make(MembershipDays::class);
    }
}

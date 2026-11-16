<?php

declare(strict_types=1);

namespace Tests\Feature\PrintedCodes;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Http\Resources\PrintedCodes\MadePrintedCode;
use App\Models\People\Person;
use App\Models\PrintedCodes\PrintedCode;
use Illuminate\Support\Facades\DB;

/**
 * The operations of the printed codes (docs/design.md ACC-4, SEC-10, SEC-59, R129, PRM-14): an admin lists
 * a person's codes without their texts, makes one behind a reauthentication and is shown it once, as text and
 * as a QR image, and revokes one, for good. A person the caller may not see is answered on all three
 * exactly as an id that names nobody, with the refusal counted alike; a code under another person's path
 * is not found; a key is refused making one, and a personal token is refused all three.
 */
final class PrintedCodeOperationsTest extends PrintedCodesTestCase
{
    public function test_an_admin_makes_a_code_and_is_shown_it_once_as_text_and_as_its_image(): void
    {
        [$admin, $as] = $this->signedIn(self::MAKER);
        $person = $this->people->person();

        $response = $this->callOperation('POST', $this->codesOf($person), ['label' => 'Sample tag'], $as);

        $response->assertStatus(201)->assertJsonPath('printedCode.label', 'Sample tag')->assertJsonPath('printedCode.revokedAt', null);
        $this->assertSame(['printedCode', 'code', 'qrCode'], array_keys((array) $response->json()));
        $this->assertSame(['id', 'label', 'createdAt', 'revokedAt'], array_keys((array) $response->json('printedCode')));
        $code = (string) $response->json('code');
        $this->assertSame(47, strlen($code));
        $this->assertMatchesRegularExpression('/^mhc_[0-9A-Za-z]{43}$/', $code);
        $this->assertSame($person->public_id, $this->holderOf($code), 'The code made is the person\'s.');
        $image = (string) $response->json('qrCode');
        $this->assertSame(MadePrintedCode::imageOf($code), $image, 'The image is the QR code of exactly that text.');
        $this->assertStringStartsWith('<svg ', $image);
        $this->assertDoesNotMatchRegularExpression('/<script|\son[a-z]+=|\sstyle=|href=/i', $image, 'The image holds no script and no style.');
        $this->assertStringNotContainsString($code, $image, 'The image draws the code and does not spell it.');
        $stored = $this->stored(PrintedCode::class)->where('public_id', $response->json('printedCode.id'))->sole();
        $this->assertSame([$person->id, 'Sample tag', hash('sha256', $code)], [$stored->person_id, $stored->label, $stored->fingerprint]);
        $entry = DB::table('audit_entries')->where('record_type', 'printedCode')->where('record_public_id', $stored->public_id)->sole();
        $this->assertSame([$admin->public_id, 'makePrintedCode'], [$entry->actor_person_id, $entry->operation_id], 'The trail says who made it.');
    }

    public function test_each_code_made_is_another_and_a_person_may_hold_several(): void
    {
        [, $as] = $this->signedIn(self::MAKER);
        $person = $this->people->person();

        $first = (string) $this->callOperation('POST', $this->codesOf($person), ['label' => 'Sample tag'], $as)->assertStatus(201)->json('code');
        $second = (string) $this->callOperation('POST', $this->codesOf($person), ['label' => 'Sample tag'], $as)->assertStatus(201)->json('code');

        $this->assertNotSame($first, $second);
        $this->assertSame([$person->public_id, $person->public_id], [$this->holderOf($first), $this->holderOf($second)]);
        $this->assertSame(2, $this->stored(PrintedCode::class)->where('person_id', $person->id)->count());
    }

    public function test_the_list_holds_every_code_the_newest_first_revoked_ones_included_and_never_a_text(): void
    {
        [, $as] = $this->signedIn([Permission::AccessPrintedCodeView, Permission::MembersPersonView]);
        $person = $this->people->person();
        $older = $this->codes->revoked($person);
        $newer = $this->codes->code($person, 'Sample tag two');
        $this->codes->code($this->people->person());

        $response = $this->callOperation('GET', $this->codesOf($person).'?limit=1', headers: $as);

        $response->assertStatus(200)->assertJsonPath('items.0.id', $newer->code->public_id)->assertJsonPath('items.0.label', 'Sample tag two')->assertJsonPath('items.0.revokedAt', null);
        $next = $this->callOperation('GET', $this->codesOf($person).'?limit=1&cursor='.urlencode((string) $response->json('nextCursor')), headers: $as);
        $next->assertStatus(200)->assertJsonPath('items.0.id', $older->code->public_id)->assertJsonPath('nextCursor', null);
        $this->assertNotNull($next->json('items.0.revokedAt'));
        $this->assertSame(['id', 'label', 'createdAt', 'revokedAt'], array_keys((array) $next->json('items.0')));
        foreach ([$response, $next] as $page) {
            $this->assertStringNotContainsString($older->text->text(), (string) $page->getContent());
            $this->assertStringNotContainsString($newer->text->text(), (string) $page->getContent());
            $this->assertStringNotContainsString($newer->code->fingerprint, (string) $page->getContent());
        }
    }

    public function test_a_code_revoked_stops_working_for_good_and_a_second_revoke_answers_as_the_first(): void
    {
        [, $as] = $this->signedIn(self::MAKER);
        $made = $this->codes->code();
        $person = $this->stored(Person::class)->whereKey($made->code->person_id)->sole();
        $path = $this->codesOf($person).'/'.$made->code->public_id;

        $first = $this->callOperation('DELETE', $path, headers: $as);
        $second = $this->callOperation('DELETE', $path, headers: $as);

        $first->assertStatus(200)->assertJsonPath('id', $made->code->public_id)->assertJsonPath('label', 'Sample tag');
        $this->assertNotNull($first->json('revokedAt'));
        $this->assertSame($first->getContent(), $second->getContent(), 'A second revoke answers as the first.');
        $this->assertNull($this->holderOf($made->text->text()), 'A revoked code works for nobody.');
        $this->assertSame(['created', 'updated'], DB::table('audit_entries')->where('record_type', 'printedCode')->where('record_public_id', $made->code->public_id)->orderBy('sequence')->pluck('action')->all());
    }

    public function test_a_code_named_under_another_persons_path_is_not_found_and_is_left_as_it_is(): void
    {
        [, $as] = $this->signedIn(self::MAKER);
        $made = $this->codes->code();
        $other = $this->people->person();

        $this->callOperation('DELETE', $this->codesOf($other).'/'.$made->code->public_id, headers: $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('DELETE', $this->codesOf($other).'/'.$this->unknownId()->value, headers: $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');

        $this->assertNotNull($this->holderOf($made->text->text()));
    }

    public function test_a_person_the_caller_may_not_see_is_answered_on_all_three_exactly_as_an_id_nobody_has(): void
    {
        [$admin, $as] = $this->signedIn([Permission::AccessPrintedCodeManage, Permission::AccessPrintedCodeView]);
        $made = $this->codes->code($this->people->person(name: 'Sample Hidden Person'));
        $hidden = $this->stored(Person::class)->whereKey($made->code->person_id)->sole();
        $unknown = $this->unknownId()->value;
        $calls = [
            'listing' => ['GET', '', null],
            'making' => ['POST', '', ['label' => 'Sample tag']],
            'revoking' => ['DELETE', '/'.$made->code->public_id, null],
        ];

        foreach ($calls as $what => [$method, $tail, $body]) {
            $before = $this->refusals($admin);
            $toHidden = $this->callOperation($method, $this->codesOf($hidden).$tail, $body, $as);
            $afterHidden = $this->refusals($admin);
            $toNobody = $this->callOperation($method, $this->codesOf($unknown).$tail, $body, $as);

            $toNobody->assertStatus(404)->assertJsonPath('error.code', 'notFound');
            $this->assertSame([$toNobody->getStatusCode(), $toNobody->getContent()], [$toHidden->getStatusCode(), $toHidden->getContent()], "{$what} a hidden person is answered as for nobody.");
            $this->assertStringNotContainsString('Sample Hidden Person', (string) $toHidden->getContent());
            $this->assertSame([$before + 1, $afterHidden + 1], [$afterHidden, $this->refusals($admin)], "{$what} a hidden person counts one refusal, as nobody does.");
        }
        $this->assertSame(1, $this->stored(PrintedCode::class)->where('person_id', $hidden->id)->count(), 'Nothing was made.');
        $this->assertNotNull($this->holderOf($made->text->text()), 'Nothing was revoked.');
    }

    public function test_a_key_is_refused_making_a_code_and_a_personal_token_is_refused_all_three(): void
    {
        $person = $this->people->person();
        $made = $this->codes->code($person);
        $key = $this->key([Permission::AccessPrintedCodeView, Permission::MembersPersonView]);
        [$member, $personal] = $this->signedIn(scope: TokenScope::PersonalToken);
        $this->give($member, self::MAKER);

        $this->callOperation('POST', $this->codesOf($person), ['label' => 'Sample tag'], $key)
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'access.printedCode.manage');
        $this->callOperation('DELETE', $this->codesOf($person).'/'.$made->code->public_id, headers: $key)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', $this->codesOf($person), headers: $key)->assertStatus(200)->assertJsonPath('items.0.id', $made->code->public_id);
        foreach ([['GET', '', null], ['POST', '', ['label' => 'Sample tag']], ['DELETE', '/'.$made->code->public_id, null]] as [$method, $tail, $body]) {
            $this->callOperation($method, $this->codesOf($person).$tail, $body, $personal)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
            $this->callOperation($method, $this->codesOf($person).$tail, $body)->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
        }
        $this->assertSame(1, $this->stored(PrintedCode::class)->where('person_id', $person->id)->count());
        $this->assertNotNull($this->holderOf($made->text->text()));
    }

    public function test_without_a_reauthentication_nothing_is_made(): void
    {
        [, $as] = $this->signedIn(self::MAKER);
        $person = $this->people->person();
        $this->reauthentications->given = false;

        $response = $this->callOperation('POST', $this->codesOf($person), ['label' => 'Sample tag'], $as);

        $response->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->assertStringNotContainsString('mhc_', (string) $response->getContent());
        $this->assertSame(0, $this->stored(PrintedCode::class)->where('person_id', $person->id)->count());
    }

    public function test_an_undeclared_input_field_is_refused_by_each_operation_and_a_label_is_one_to_a_hundred_characters(): void
    {
        [, $as] = $this->signedIn(self::MAKER);
        $person = $this->people->person();
        $made = $this->codes->code($person);

        $this->callOperation('POST', $this->codesOf($person), ['label' => 'Sample tag', 'code' => 'mhc_chosen'], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['code']]]);
        $this->callOperation('GET', $this->codesOf($person).'?label=Sample', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['label']]]);
        $this->callOperation('DELETE', $this->codesOf($person).'/'.$made->code->public_id.'?reason=lost', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['reason']]]);
        foreach ([[], ['label' => ''], ['label' => str_repeat('a', 101)], ['label' => 7]] as $body) {
            $this->callOperation('POST', $this->codesOf($person), $body, $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['label']]]);
        }
        $this->callOperation('POST', $this->codesOf($person), ['label' => str_repeat('a', 100)], $as)->assertStatus(201);
        $this->assertSame(2, $this->stored(PrintedCode::class)->where('person_id', $person->id)->count());
        $this->assertNotNull($this->holderOf($made->text->text()));
    }

    /**
     * An integration key given some permissions, made through the operation by an admin who holds them.
     *
     * @param  list<Permission>  $permissions  What it is given.
     * @return array<string, string> The header that presents it.
     */
    private function key(array $permissions): array
    {
        [, $admin] = $this->signedIn([Permission::SystemIntegrationKeyManage, Permission::ReportsPersonalDataExport, Permission::MembersPersonView, ...$permissions]);
        $made = $this->callOperation('POST', '/api/v1/integrationKeys', [
            'name' => 'Key '.$this->ids->next()->value,
            'permissions' => array_map(static fn (Permission $permission): string => $permission->value, $permissions),
            'expiresAt' => now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z'),
        ], $admin);
        $this->assertSame(201, $made->getStatusCode(), (string) $made->getContent());

        return ['MH-Integration-Key' => (string) $made->json('key')];
    }
}

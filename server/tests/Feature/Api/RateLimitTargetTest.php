<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Contracts\CallerIdentifier;
use App\Contracts\PermissionAnswer;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Enums\RateLimits\SecurityEventType;
use App\Enums\WorkingTable;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\CountTarget;
use App\Http\Middleware\RateLimit;
use App\Services\Audit\WorkingStore;
use App\Services\RateLimits\SourceLimiter;
use App\Services\SignInPages\AddressFingerprints;
use App\Support\Api\AddressFacts;
use App\Support\Api\Caller;
use App\Support\Api\OperationDeclarations;
use App\Support\Api\RefusalResponse;
use App\Support\PublicId;
use App\Support\PublicIdGenerator;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\RateLimits\RateLimitTarget;
use App\Support\SettingDeclarations;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;
use Tests\Support\Api\Operations\AimSample;
use Tests\Support\Api\Operations\AimSampleRequest;
use Tests\Support\Api\SampleOperations;
use Tests\Support\Api\SampleRecord;
use Tests\Support\Api\ScriptedCallerIdentifier;
use Tests\Support\Api\ScriptedPermissionAnswer;
use Tests\Support\StaticSettings;

/**
 * A limit an operation declares to be counted by what the call is aimed at, through the whole API layer
 * (docs/design.md SEC-7, SEC-10, SEC-14, SEC-63, API-10, R47, R181): a field's value, read as sent before
 * the input is checked, or the record a path names, over its number is refused while another target from
 * the same caller and address is not; a typed address declared as a target adds to the one count that
 * every class and every code that mails that address keeps. The target is counted only once the caller
 * is known to be allowed, so a call with no credential, with no permission or about a record the caller
 * may not reach moves no count and is answered as it would be with none; a field left out is counted as
 * the value it is taken to be; a key alone is counted by the key; and a target is kept by a digest of
 * its value, never the value.
 */
final class RateLimitTargetTest extends ApiTestCase
{
    private StaticSettings $settings;

    private PublicIdGenerator $ids;

    private PublicId $memberId;

    private SampleRecord $sample;

    private ScriptedCallerIdentifier $callers;

    private ScriptedPermissionAnswer $permissions;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $values = [];
        foreach ($this->app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $values[$name] = $declaration->default;
        }
        $this->settings = new StaticSettings($values);
        $this->app->instance(SettingsReader::class, $this->settings);
        foreach ([RateLimitClass::SignedInMember, RateLimitClass::PublicWriting] as $class) {
            $this->settings->set(RateLimitSettings::perTarget($class), 2);
            $this->settings->set(RateLimitSettings::perSource($class), 100);
        }
        $this->ids = $this->app->make(PublicIdGenerator::class);
        $book = SampleOperations::register($this->app);
        $this->sample = $book->add(new SampleRecord($this->ids->next(), 'Sample Person', CarbonImmutable::now()->subYears(30)->toDateString()));
        $this->memberId = $this->ids->next();
        $this->callers = new ScriptedCallerIdentifier;
        $this->callers->accept('member', new Caller(CredentialType::Token, $this->memberId, $this->ids->next(), [TokenScope::Everything]));
        $this->app->instance(CallerIdentifier::class, $this->callers);
        $this->permissions = new ScriptedPermissionAnswer;
        $this->permissions->hold($this->memberId, Permission::MembersPersonUpdate);
        $this->permissions->reach($this->memberId, $this->sample->id);
        $this->app->instance(PermissionAnswer::class, $this->permissions);

        $declared = [CheckPermission::using(Permission::MembersPersonUpdate), RateLimit::using(RateLimitClass::SignedInMember), CheckReauthentication::using(Reauthentication::None), CheckScope::using(TokenScope::Everything)];
        $public = [CheckPermission::public(), RateLimit::using(RateLimitClass::PublicWriting), CheckReauthentication::using(Reauthentication::None), CheckScope::none()];
        Route::prefix('api/v1')->middleware(OperationDeclarations::GROUP)->group(static function () use ($declared, $public): void {
            Route::post('/samples/{sampleId}/codedAims', AimSample::class)->middleware([...$declared, CountTarget::field('code')]);
            Route::post('/samples/{sampleId}/typeAims', AimSample::class)->middleware([...$declared, CountTarget::field('type')]);
            Route::post('/samples/{sampleId}/countedAims', AimSample::class)->middleware([...$declared, CountTarget::pathRecord('sampleId')]);
            Route::post('/samples/{sampleId}/mailedAims', AimSample::class)->middleware([...$declared, CountTarget::typedAddress('address')]);
            Route::post('/samples/{sampleId}/callerAims', AimSample::class)->middleware([...$declared, CountTarget::caller()]);
            Route::post('/samples/{sampleId}/publicAims', AimSample::class)->middleware([...$public, CountTarget::caller()]);
        });
    }

    public function test_a_field_over_its_number_is_refused_and_another_value_from_the_same_caller_is_not(): void
    {
        $code = 'Code'.$this->ids->next()->value;

        $this->aim('codedAims', $code)->assertStatus(204);
        $this->aim('codedAims', $code)->assertStatus(204);
        $refused = $this->aim('codedAims', $code)->assertStatus(429)->assertJsonPath('error.code', 'overLimit');

        $this->assertGreaterThan(0, (int) $refused->headers->get('Retry-After'));
        $this->aim('codedAims', 'Code'.$this->ids->next()->value)->assertStatus(204);
    }

    public function test_a_value_the_input_refuses_is_counted_all_the_same(): void
    {
        $code = 'not one spelling '.$this->ids->next()->value;

        $this->aim('codedAims', $code)->assertStatus(400);
        $this->aim('codedAims', $code)->assertStatus(400);

        $this->aim('codedAims', $code)->assertStatus(429);
    }

    public function test_a_record_the_path_names_over_its_number_is_refused(): void
    {
        $this->aim('countedAims', 'One1')->assertStatus(204);
        $this->aim('countedAims', 'Two2')->assertStatus(204);

        $this->aim('countedAims', 'Three3')->assertStatus(429);
        $this->aim('codedAims', 'Four'.$this->ids->next()->value)->assertStatus(204);
    }

    public function test_a_caller_over_their_number_is_refused_and_another_caller_is_not(): void
    {
        $this->aim('callerAims', 'One1')->assertStatus(204);
        $this->aim('callerAims', 'Two2')->assertStatus(204);
        $this->aim('callerAims', 'Three3')->assertStatus(429);

        $otherId = $this->ids->next();
        $this->callers->accept('other', new Caller(CredentialType::Token, $otherId, $this->ids->next(), [TokenScope::Everything]));
        $this->permissions->hold($otherId, Permission::MembersPersonUpdate);
        $this->permissions->reach($otherId, $this->sample->id);
        $this->aim('callerAims', 'Four4', 'other')->assertStatus(204);
    }

    public function test_a_typed_address_declared_as_a_target_adds_to_the_one_count_every_mail_to_it_keeps(): void
    {
        $this->settings->set(RateLimitSettings::TYPED_ADDRESS_PER_TARGET, 2);
        $address = 'typed'.$this->ids->next()->value.'@example.org';

        $this->aim('mailedAims', 'One1', 'member', $address)->assertStatus(204);
        $this->aim('mailedAims', 'Two2', 'member', strtoupper($address))->assertStatus(204);

        $request = Request::create('/api/v1/anything', 'POST');
        (new AddressFacts('198.51.100.7'))->keepOn($request);
        (new Caller(CredentialType::Token, $this->ids->next(), $this->ids->next(), [TokenScope::Everything]))->keepOn($request);
        RateLimitTarget::typedAddress($address, $this->app->make(AddressFingerprints::class))->keepOn($request);
        $this->assertInstanceOf(RefusalResponse::class, $this->app->make(SourceLimiter::class)->limit(RateLimitClass::Admin, $request), 'Mail to the address from another class and caller is over the one count.');
    }

    public function test_calls_with_no_credential_or_no_permission_leave_the_targets_count_as_it_was(): void
    {
        $code = 'Code'.$this->ids->next()->value;
        $outsiderId = $this->ids->next();
        $this->callers->accept('outsider', new Caller(CredentialType::Token, $outsiderId, $this->ids->next(), [TokenScope::Everything]));

        foreach ([1, 2, 3] as $call) {
            $this->aim('codedAims', $code, null)->assertStatus(401);
            $this->aim('codedAims', $code, 'outsider')->assertStatus(403);
        }

        $this->aim('codedAims', $code)->assertStatus(204);
        $this->aim('codedAims', $code)->assertStatus(204);
        $this->aim('codedAims', $code)->assertStatus(429);
        $this->aim('codedAims', $code, null)->assertStatus(401);
        $this->aim('codedAims', $code, 'outsider')->assertStatus(403);
    }

    public function test_a_caller_who_may_not_reach_a_record_whose_count_is_full_is_answered_not_found(): void
    {
        $outsiderId = $this->ids->next();
        $this->callers->accept('outsider', new Caller(CredentialType::Token, $outsiderId, $this->ids->next(), [TokenScope::Everything]));
        $this->permissions->hold($outsiderId, Permission::MembersPersonUpdate);
        $this->aim('countedAims', 'One1')->assertStatus(204);
        $this->aim('countedAims', 'Two2')->assertStatus(204);
        $this->aim('countedAims', 'Three3')->assertStatus(429);

        $hidden = $this->aim('countedAims', 'Four4', 'outsider')->assertStatus(404);
        $nothing = $this->callOperation('POST', '/api/v1/samples/'.$this->ids->next()->value.'/countedAims', ['code' => 'Five5', 'address' => 'a@example.org'], ['Authorization' => 'Bearer outsider'])->assertStatus(404);

        $this->assertSame($nothing->json('error'), $hidden->json('error'), 'A record the caller may not reach is answered as an id that names nothing.');
        $this->assertNull($hidden->headers->get('Retry-After'));
    }

    public function test_a_field_left_out_is_counted_as_the_value_it_is_taken_to_be(): void
    {
        $this->aim('typeAims', 'One1')->assertStatus(204);
        $this->aim('typeAims', 'Two2')->assertStatus(204);

        $this->aim('typeAims', 'Three3', 'member', 'a@example.org', ['type' => 'plain'])->assertStatus(429);
        $this->aim('typeAims', 'Four4', 'member', 'a@example.org', ['type' => 'special'])->assertStatus(204);
    }

    public function test_a_key_alone_is_counted_by_the_key_wherever_it_calls_from(): void
    {
        $this->callers->accept('keyOne', new Caller(CredentialType::IntegrationKey, integrationKeyId: $this->ids->next()));
        $this->callers->accept('keyTwo', new Caller(CredentialType::IntegrationKey, integrationKeyId: $this->ids->next()));

        $this->aimFrom('198.51.100.21', 'keyOne')->assertStatus(204);
        $this->aimFrom('198.51.100.22', 'keyOne')->assertStatus(204);
        $this->aimFrom('198.51.100.23', 'keyOne')->assertStatus(429);

        $this->aimFrom('198.51.100.21', 'keyTwo')->assertStatus(204);
        $this->aimFrom('198.51.100.21', null)->assertStatus(204);
        $this->aimFrom('198.51.100.21', null)->assertStatus(204);
        $this->aimFrom('198.51.100.21', null)->assertStatus(429);
        $this->aimFrom('198.51.100.21', 'keyTwo')->assertStatus(204);
    }

    public function test_a_target_is_kept_by_a_digest_and_a_long_or_nul_value_over_its_number_is_answered_429(): void
    {
        foreach (['long' => str_repeat('Lq', 2048).$this->ids->next()->value, 'nul' => "Nul\0".$this->ids->next()->value] as $what => $code) {
            $this->aim('codedAims', $code)->assertStatus(400);
            $this->aim('codedAims', $code)->assertStatus(400);

            $this->aim('codedAims', $code)->assertStatus(429);

            $rows = $this->app->make(WorkingStore::class)->table(WorkingTable::SecurityEvents)
                ->where('type', SecurityEventType::OverLimit->value)->where('counted_by', 'target')->where('subject', 'like', 'field:code:%')->pluck('subject')->all();
            $this->assertNotSame([], $rows, $what);
            foreach ($rows as $subject) {
                $this->assertMatchesRegularExpression('/^field:code:[0-9a-f]{64}$/', (string) $subject, $what);
            }
        }
        $this->aim('countedAims', 'One1')->assertStatus(204);
        $this->aim('countedAims', 'Two2')->assertStatus(204);
        $this->aim('countedAims', 'Three3')->assertStatus(429);
        $this->assertSame(1, $this->app->make(WorkingStore::class)->table(WorkingTable::SecurityEvents)->where('subject', 'pathRecord:sampleId:'.$this->sample->id->value)->count(), 'A record is named by its public id.');
    }

    /**
     * Aim a call at the sample through one of the test's routes.
     *
     * @param  string  $route  The route's last segment.
     * @param  string  $code  The code sent.
     * @param  ?string  $token  The caller's token; null for a call with no credential.
     * @param  string  $address  The address sent.
     * @param  array<string, string>  $more  Further fields.
     * @return TestResponse<Response>
     */
    private function aim(string $route, string $code, ?string $token = 'member', string $address = 'someone@example.org', array $more = []): TestResponse
    {
        $response = $this->callOperation('POST', '/api/v1/samples/'.$this->sample->id->value.'/'.$route, ['code' => $code, 'address' => $address, ...$more], $token === null ? [] : ['Authorization' => 'Bearer '.$token]);
        $this->app->forgetInstance(AimSampleRequest::class);

        return $response;
    }

    /**
     * Aim a call at the public route from an address.
     *
     * @param  string  $address  The connection's address.
     * @param  ?string  $token  The caller's token; null for a call with no credential.
     * @return TestResponse<Response>
     */
    private function aimFrom(string $address, ?string $token): TestResponse
    {
        $server = [...$this->transformHeadersToServerVars($token === null ? [] : ['Authorization' => 'Bearer '.$token]), 'CONTENT_TYPE' => 'application/json', 'REMOTE_ADDR' => $address];
        $response = $this->call('POST', '/api/v1/samples/'.$this->sample->id->value.'/publicAims', [], [], [], $server, json_encode(['code' => 'Code1', 'address' => 'someone@example.org'], JSON_THROW_ON_ERROR));
        $this->assertAnswersAsDeclared($response);
        $this->app->forgetInstance(AimSampleRequest::class);

        return $response;
    }
}

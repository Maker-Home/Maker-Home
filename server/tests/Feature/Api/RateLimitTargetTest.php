<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Contracts\CallerIdentifier;
use App\Contracts\PermissionAnswer;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\FreshProof;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialKind;
use App\Http\Middleware\CheckFreshProof;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\CountTarget;
use App\Http\Middleware\RateLimit;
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
use Tests\Support\Api\Operations\ChangeSample;
use Tests\Support\Api\Operations\ChangeSampleRequest;
use Tests\Support\Api\SampleOperations;
use Tests\Support\Api\SampleRecord;
use Tests\Support\Api\ScriptedCallerIdentifier;
use Tests\Support\Api\ScriptedPermissionAnswer;
use Tests\Support\StaticSettings;

/**
 * A limit an operation declares to be counted by what the call is aimed at, through the whole API layer
 * (docs/design.md SEC-7, SEC-14, API-10, R47, R181): a field's value, read as sent before the input is
 * checked, or the record a path names, over its number is refused while another target from the same
 * caller and address is not; and a typed address declared as a target adds to the one count that every
 * class and every code that mails that address keeps.
 */
final class RateLimitTargetTest extends ApiTestCase
{
    private StaticSettings $settings;

    private PublicIdGenerator $ids;

    private PublicId $memberId;

    private SampleRecord $sample;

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
        $this->settings->set(RateLimitSettings::perTarget(RateLimitClass::SignedInMember), 2);
        $this->settings->set(RateLimitSettings::perSource(RateLimitClass::SignedInMember), 100);
        $this->ids = $this->app->make(PublicIdGenerator::class);
        $book = SampleOperations::register($this->app);
        $this->sample = $book->add(new SampleRecord($this->ids->next(), 'Sample Person', CarbonImmutable::now()->subYears(30)->toDateString()));
        $this->memberId = $this->ids->next();
        $callers = new ScriptedCallerIdentifier;
        $callers->accept('member', new Caller(CredentialKind::Token, $this->memberId, $this->ids->next(), [TokenScope::Everything]));
        $this->app->instance(CallerIdentifier::class, $callers);
        $permissions = new ScriptedPermissionAnswer;
        $permissions->hold($this->memberId, Permission::MembersPersonUpdate);
        $permissions->reach($this->memberId, $this->sample->id);
        $this->app->instance(PermissionAnswer::class, $permissions);

        $declared = [CheckPermission::using(Permission::MembersPersonUpdate), RateLimit::using(RateLimitClass::SignedInMember), CheckFreshProof::using(FreshProof::None), CheckScope::using(TokenScope::Everything)];
        Route::prefix('api/v1')->middleware(OperationDeclarations::GROUP)->group(static function () use ($declared): void {
            Route::post('/samples/{sampleId}/namedChanges', ChangeSample::class)->middleware([...$declared, CountTarget::field('name')]);
            Route::post('/samples/{sampleId}/countedChanges', ChangeSample::class)->middleware([...$declared, CountTarget::pathRecord('sampleId')]);
            Route::post('/samples/{sampleId}/mailedChanges', ChangeSample::class)->middleware([...$declared, CountTarget::typedAddress('name')]);
            Route::post('/samples/{sampleId}/callerChanges', ChangeSample::class)->middleware([...$declared, CountTarget::caller()]);
        });
    }

    public function test_a_field_over_its_number_is_refused_and_another_value_from_the_same_caller_is_not(): void
    {
        $name = 'Name '.$this->ids->next()->value;

        $this->change('namedChanges', $name)->assertStatus(200);
        $this->change('namedChanges', $name)->assertStatus(200);
        $refused = $this->change('namedChanges', $name)->assertStatus(429)->assertJsonPath('error.code', 'overLimit');

        $this->assertGreaterThan(0, (int) $refused->headers->get('Retry-After'));
        $this->change('namedChanges', 'Name '.$this->ids->next()->value)->assertStatus(200);
    }

    public function test_a_value_the_input_refuses_is_counted_all_the_same(): void
    {
        $name = str_repeat('x', 101).$this->ids->next()->value;

        $this->change('namedChanges', $name)->assertStatus(400);
        $this->change('namedChanges', $name)->assertStatus(400);

        $this->change('namedChanges', $name)->assertStatus(429);
    }

    public function test_a_record_the_path_names_over_its_number_is_refused(): void
    {
        $this->change('countedChanges', 'One')->assertStatus(200);
        $this->change('countedChanges', 'Two')->assertStatus(200);

        $this->change('countedChanges', 'Three')->assertStatus(429);
        $this->change('namedChanges', 'Four '.$this->ids->next()->value)->assertStatus(200);
    }

    public function test_a_caller_over_their_number_is_refused_and_another_caller_is_not(): void
    {
        $this->change('callerChanges', 'One')->assertStatus(200);
        $this->change('callerChanges', 'Two')->assertStatus(200);
        $this->change('callerChanges', 'Three')->assertStatus(429);

        $otherId = $this->ids->next();
        $callers = $this->app->make(CallerIdentifier::class);
        $this->assertInstanceOf(ScriptedCallerIdentifier::class, $callers);
        $callers->accept('other', new Caller(CredentialKind::Token, $otherId, $this->ids->next(), [TokenScope::Everything]));
        $permissions = $this->app->make(PermissionAnswer::class);
        $this->assertInstanceOf(ScriptedPermissionAnswer::class, $permissions);
        $permissions->hold($otherId, Permission::MembersPersonUpdate);
        $permissions->reach($otherId, $this->sample->id);
        $this->callOperation('POST', '/api/v1/samples/'.$this->sample->id->value.'/callerChanges', ['name' => 'Four'], ['Authorization' => 'Bearer other'])->assertStatus(200);
    }

    public function test_a_typed_address_declared_as_a_target_adds_to_the_one_count_every_mail_to_it_keeps(): void
    {
        $this->settings->set(RateLimitSettings::TYPED_ADDRESS_PER_TARGET, 2);
        $address = 'typed'.$this->ids->next()->value.'@example.org';

        $this->change('mailedChanges', $address)->assertStatus(200);
        $this->change('mailedChanges', strtoupper($address))->assertStatus(200);

        $request = Request::create('/api/v1/anything', 'POST');
        (new AddressFacts('198.51.100.7'))->keepOn($request);
        (new Caller(CredentialKind::Token, $this->ids->next(), $this->ids->next(), [TokenScope::Everything]))->keepOn($request);
        RateLimitTarget::typedAddress($address, $this->app->make(AddressFingerprints::class))->keepOn($request);
        $this->assertInstanceOf(RefusalResponse::class, $this->app->make(SourceLimiter::class)->limit(RateLimitClass::Admin, $request), 'Mail to the address from another class and caller is over the one count.');
    }

    /**
     * Change the sample through one of the test's routes, as the member.
     *
     * @param  string  $route  The route's last segment.
     * @param  string  $name  The new name.
     * @return TestResponse<Response>
     */
    private function change(string $route, string $name): TestResponse
    {
        $response = $this->callOperation('POST', '/api/v1/samples/'.$this->sample->id->value.'/'.$route, ['name' => $name], ['Authorization' => 'Bearer member']);
        $this->app->forgetInstance(ChangeSampleRequest::class);

        return $response;
    }
}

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
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\CountTarget;
use App\Http\Middleware\RateLimit;
use App\Support\Api\Caller;
use App\Support\Api\OperationDeclarations;
use App\Support\PublicIdGenerator;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\SettingDeclarations;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;
use Tests\Support\Api\Operations\AimSample;
use Tests\Support\Api\Operations\AimSampleRequest;
use Tests\Support\Api\Operations\SampleFormRequest;
use Tests\Support\Api\Operations\TakeSampleForm;
use Tests\Support\Api\SampleBook;
use Tests\Support\Api\SampleOperations;
use Tests\Support\Api\SampleRecord;
use Tests\Support\Api\ScriptedCallerIdentifier;
use Tests\Support\Api\ScriptedPermissionAnswer;
use Tests\Support\StaticSettings;

/**
 * The input is taken only as it was sent, through the whole API layer (docs/design.md SEC-7, SEC-17,
 * API-1, R181): a multipart body or a file is refused, so are fields PHP read from a body that is not
 * JSON on an operation that takes JSON, and a form whose pairs are not all the fields PHP read; a GET or
 * a DELETE that carries a body is refused, naming each field in it; and a target is counted from a
 * form's fields as the input step would read them. No operation runs for a call refused.
 */
final class BodyAsSentTest extends ApiTestCase
{
    private StaticSettings $settings;

    private SampleRecord $sample;

    private SampleBook $book;

    /** @var array<string, string> */
    private array $asMember;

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
        $ids = $this->app->make(PublicIdGenerator::class);
        $this->book = SampleOperations::register($this->app);
        $this->sample = $this->book->add(new SampleRecord($ids->next(), 'Sample Person', CarbonImmutable::now()->subYears(30)->toDateString()));
        $memberId = $ids->next();
        $callers = new ScriptedCallerIdentifier;
        $callers->accept('member', new Caller(CredentialType::Token, $memberId, $ids->next(), [TokenScope::Everything]));
        $this->app->instance(CallerIdentifier::class, $callers);
        $permissions = new ScriptedPermissionAnswer;
        $permissions->hold($memberId, Permission::MembersPersonUpdate);
        $permissions->reach($memberId, $this->sample->id);
        $this->app->instance(PermissionAnswer::class, $permissions);
        $this->asMember = ['Authorization' => 'Bearer member'];

        $declared = [CheckPermission::using(Permission::MembersPersonUpdate), RateLimit::using(RateLimitClass::SignedInMember), CheckReauthentication::using(Reauthentication::None), CheckScope::using(TokenScope::Everything)];
        Route::prefix('api/v1')->middleware(OperationDeclarations::GROUP)->group(static function () use ($declared): void {
            Route::post('/samples/{sampleId}/aims', AimSample::class)->middleware([...$declared, CountTarget::field('code')]);
            Route::get('/samples/{sampleId}/aims', AimSample::class)->middleware($declared);
            Route::delete('/samples/{sampleId}/aims', AimSample::class)->middleware($declared);
            Route::post('/sampleForms', TakeSampleForm::class)->middleware([CheckPermission::public(), RateLimit::using(RateLimitClass::PublicWriting), CheckReauthentication::using(Reauthentication::None), CheckScope::none()]);
        });
    }

    public function test_a_multipart_body_with_fields_and_no_content_is_refused(): void
    {
        $this->send('POST', $this->aims(), ['code' => 'Code1', 'address' => 'a@example.org'], '', 'multipart/form-data; boundary=sample')
            ->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonPath('error.devMessage', 'A body is never multipart: a file is sent as its bytes, and a form as application/x-www-form-urlencoded.');
        $this->send('POST', '/api/v1/sampleForms?secret=s3cret', ['List-Unsubscribe' => 'One-Click'], '', 'multipart/form-data; boundary=sample')
            ->assertStatus(400)->assertJsonPath('error.code', 'malformed');

        $this->assertSame(0, $this->book->runs);
    }

    public function test_a_file_sent_beside_any_body_is_refused(): void
    {
        $this->send('POST', $this->aims(), [], '{"code":"Code1","address":"a@example.org"}', 'application/json', ['picture' => UploadedFile::fake()->create('picture.png', 1)])
            ->assertStatus(400)->assertJsonPath('error.devMessage', 'A body is never multipart: a file is sent as its bytes, and a form as application/x-www-form-urlencoded.');

        $this->assertSame(0, $this->book->runs);
    }

    public function test_form_fields_with_no_content_on_an_operation_that_takes_json_are_refused(): void
    {
        $this->send('POST', $this->aims(), ['code' => 'Code1', 'address' => 'a@example.org'], '', 'application/x-www-form-urlencoded')
            ->assertStatus(400)->assertJsonPath('error.devMessage', 'A body is a JSON object, sent as application/json.');

        $this->assertSame(0, $this->book->runs);
    }

    public function test_a_target_is_counted_from_the_fields_of_a_body_that_is_not_json(): void
    {
        $this->settings->set(RateLimitSettings::perTarget(RateLimitClass::SignedInMember), 2);
        $fields = ['code' => 'Counted1', 'address' => 'a@example.org'];

        $this->send('POST', $this->aims(), $fields, '', 'multipart/form-data; boundary=sample')->assertStatus(400);
        $this->send('POST', $this->aims(), $fields, '', 'application/x-www-form-urlencoded')->assertStatus(400);

        $this->callOperation('POST', $this->aims(), $fields, $this->asMember)->assertStatus(429);
    }

    public function test_a_form_whose_pairs_are_not_the_fields_php_read_is_refused(): void
    {
        $whole = 'The form could not be read whole: each field is sent once, and the form is no larger than the server reads.';

        $this->send('POST', '/api/v1/sampleForms?secret=s3cret', ['List-Unsubscribe' => 'One-Click'], 'List-Unsubscribe=One-Click&List-Unsubscribe=One-Click', 'application/x-www-form-urlencoded')
            ->assertStatus(400)->assertJsonPath('error.devMessage', $whole);
        $this->send('POST', '/api/v1/sampleForms?secret=s3cret', [], 'List-Unsubscribe=One-Click', 'application/x-www-form-urlencoded')
            ->assertStatus(400)->assertJsonPath('error.devMessage', $whole);
        $this->send('POST', '/api/v1/sampleForms?secret=s3cret', ['List-Unsubscribe' => 'One-Click'], 'List-Unsubscribe=One-Click', 'application/x-www-form-urlencoded')
            ->assertStatus(200);
        $this->app->forgetInstance(SampleFormRequest::class);
    }

    public function test_a_get_or_a_delete_that_carries_a_body_is_refused_naming_each_field_in_it(): void
    {
        foreach (['GET', 'DELETE'] as $method) {
            $refused = $this->send($method, $this->aims().'?code=Query1&address=q%40example.org', [], '{"code":"Body1","type":"special"}', 'application/json')
                ->assertStatus(400)->assertJsonPath('error.code', 'malformed');

            $this->assertSame(['code', 'type'], array_keys((array) $refused->json('error.fields')), $method);
        }
        $this->assertSame(0, $this->book->runs);

        $this->send('GET', $this->aims().'?code=Query1&address=q%40example.org', [], '', 'application/json')->assertStatus(204);
    }

    /**
     * The path of the sample's aims.
     */
    private function aims(): string
    {
        return '/api/v1/samples/'.$this->sample->id->value.'/aims';
    }

    /**
     * Send a call as the member, with the fields PHP read beside the body as it arrived.
     *
     * @param  string  $method  The method.
     * @param  string  $uri  The path, with any query.
     * @param  array<string, string>  $fields  The fields PHP read from the body.
     * @param  string  $content  The body as it arrived.
     * @param  string  $contentType  What it is said to be.
     * @param  array<string, UploadedFile>  $files  The files PHP read from the body.
     * @return TestResponse<Response>
     */
    private function send(string $method, string $uri, array $fields, string $content, string $contentType, array $files = []): TestResponse
    {
        $server = [...$this->transformHeadersToServerVars($this->asMember), 'CONTENT_TYPE' => $contentType];
        $response = $this->call($method, $uri, $fields, [], $files, $server, $content);
        $this->assertAnswersAsDeclared($response);
        $this->app->forgetInstance(AimSampleRequest::class);

        return $response;
    }
}

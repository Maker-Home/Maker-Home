<?php

declare(strict_types=1);

namespace Tests;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Http\Middleware\TraceRequest;
use App\Services\Contract\AnswerSchemaCheck;
use App\Support\Api\OpaqueAnswer;
use App\Support\Api\OperationDeclarations;
use App\Support\Api\RefusalResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The base of every test of an operation (docs/codingStandards.md, Tests): it calls the operation as a
 * caller would, through the whole kernel and every step of the API layer, and checks each answer against
 * what the operation declares.
 *
 * Every answer carries a request id and `Cache-Control: no-store`. A success has the status the
 * operation declares (200 with a body, 204 without, unless it declares another) and a body that is a
 * JSON object, but for a stored file, which is its bytes. A refusal is exactly the one envelope, with a code from the catalogue that the operation
 * can answer and the status that code's type gives. A failure is the same envelope with its own code.
 * Each answer is also checked against the schema the contract gives its operation.
 */
abstract class ApiTestCase extends TestCase
{
    /**
     * Call an operation and check the answer against its declarations.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query: `/api/v1/people/<id>?limit=5`.
     * @param  ?array<string, mixed>  $body  The JSON body; null sends none.
     * @param  array<string, string>  $headers  Headers to send, such as `Authorization`.
     * @return TestResponse<Response>
     */
    protected function callOperation(string $method, string $uri, ?array $body = null, array $headers = []): TestResponse
    {
        $server = $this->transformHeadersToServerVars($headers);
        $content = '';
        if ($body !== null) {
            $content = json_encode((object) $body, JSON_THROW_ON_ERROR);
            $server['CONTENT_TYPE'] = 'application/json';
        }
        $response = $this->call($method, $uri, [], [], [], $server, $content);
        $this->assertAnswersAsDeclared($response);

        return $response;
    }

    /**
     * Call an operation with a body that is not JSON, a file's bytes or a form, and check the answer
     * against its declarations.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  string  $body  The body as it is sent.
     * @param  string  $contentType  What it is said to be.
     * @param  array<string, string>  $headers  Headers to send, such as `Authorization`.
     * @return TestResponse<Response>
     */
    protected function callOperationWithBody(string $method, string $uri, string $body, string $contentType, array $headers = []): TestResponse
    {
        $server = [...$this->transformHeadersToServerVars($headers), 'CONTENT_TYPE' => $contentType];
        $parameters = [];
        if ($contentType === 'application/x-www-form-urlencoded') {
            // A form is read into the request's fields, as PHP reads one that arrives.
            parse_str($body, $parameters);
        }
        $response = $this->call($method, $uri, $parameters, [], [], $server, $body);
        $this->assertAnswersAsDeclared($response);

        return $response;
    }

    /**
     * Check one answer against what the operation it reached declares.
     *
     * @param  TestResponse<Response>  $response  The answer.
     */
    protected function assertAnswersAsDeclared(TestResponse $response): void
    {
        $this->assertMatchesRegularExpression('/^[0-9A-Za-z]{22}$/', (string) $response->headers->get(TraceRequest::HEADER), 'Every answer carries its request id.');
        $this->assertSame('no-store', $response->headers->get('Cache-Control'), 'Every answer to the API carries no-store.');

        $route = $response->baseRequest instanceof Request ? $response->baseRequest->route() : null;
        $operations = $this->app->make(OperationDeclarations::class);
        $declaration = $route instanceof Route && $operations->isOperation($route) ? $operations->read($route) : null;
        $status = $response->getStatusCode();
        $content = $response->baseResponse instanceof StreamedResponse ? (string) $response->streamedContent() : (string) $response->getContent();
        if ($route instanceof Route && $declaration !== null) {
            $this->assertSame([], $this->app->make(AnswerSchemaCheck::class)->problems($route, $status, $content), 'The answer is what its operation declares in the contract.');
        }

        if ($status >= 200 && $status < 300) {
            $this->assertNotNull($declaration, 'Only an operation answers with a success.');
            $this->assertSame($declaration->answerStatus ?? ($content === '' ? 204 : 200), $status, 'The answer has the status the operation declares.');
            // A text document is the text its operation declares, which the check of the contract above holds it to.
            $text = str_starts_with((string) $response->headers->get('Content-Type'), 'text/');
            if ($content !== '' && ! $text && ! $response->baseResponse instanceof OpaqueAnswer && ! $response->baseResponse instanceof StreamedResponse) {
                $this->assertInstanceOf(\stdClass::class, json_decode($content, false, 512, JSON_THROW_ON_ERROR), 'A body is a JSON object, but for a plugin\'s own answer or a text document.');
            }

            return;
        }

        $envelope = json_decode($content, false, 512, JSON_THROW_ON_ERROR);
        $this->assertInstanceOf(\stdClass::class, $envelope);
        $this->assertSame(['error'], array_keys((array) $envelope), 'A refusal is the one envelope.');
        $error = $envelope->error;
        $this->assertInstanceOf(\stdClass::class, $error);
        $code = RefusalCode::tryFrom((string) $error->code);
        $fields = match ($code) {
            RefusalCode::PermissionMissing => ['code', 'message', 'devMessage', 'fields', 'permission'],
            RefusalCode::AudienceExcludes => ['code', 'message', 'devMessage', 'fields', 'audience'],
            RefusalCode::CertificationRequired => ['code', 'message', 'devMessage', 'fields', 'certifications'],
            // A submission of attendance names the registrations the caller is given, which may be none.
            RefusalCode::IdentityCheckNeeded => match (true) {
                property_exists($error, 'registrations') => ['code', 'message', 'devMessage', 'fields', 'registrations'],
                property_exists($error, 'certifications') => ['code', 'message', 'devMessage', 'fields', 'certifications'],
                default => ['code', 'message', 'devMessage', 'fields'],
            },
            RefusalCode::AlreadyCheckedIn => ['code', 'message', 'devMessage', 'fields', 'checkIn'],
            RefusalCode::RegistrationsRestOnThis => ['code', 'message', 'devMessage', 'fields', 'heldUp'],
            RefusalCode::ChangeRequestPending => ['code', 'message', 'devMessage', 'fields', 'changeRequest'],
            RefusalCode::NotRegistered => ['code', 'message', 'devMessage', 'fields', 'seatFree'],
            RefusalCode::CredentialNotAccepted => ['code', 'message', 'devMessage', 'fields', 'reason'],
            RefusalCode::PriceChanged => ['code', 'message', 'devMessage', 'fields', 'total'],
            RefusalCode::RegistrationBlocked => ['code', 'message', 'devMessage', 'fields', 'blockedUntil'],
            RefusalCode::TooEarly => ['code', 'message', 'devMessage', 'fields', 'opensAt'],
            default => ['code', 'message', 'devMessage', 'fields'],
        };
        $this->assertSame($fields, array_keys((array) $error), 'The envelope has exactly its four fields, a missing permission names it in a fifth, a set the caller is not in names it in a fifth, certifications a class requires or that require an ID check name them in a fifth, a class\'s attendance not submitted for want of ID checks names the registrations given in a fifth, a person checked in already carries the check-in in a fifth, a cancel that later registrations rest on names them in a fifth, a class with a request waiting carries the request in a fifth, a person scanned who is not registered says whether a seat is free in a fifth, a scanned code not taken says why in a fifth, a price not the one shown carries the total in a fifth, a person blocked from registering carries when the block ends in a fifth, and a meeting begun too early carries when it is taken in a fifth.');
        if ($code === RefusalCode::PermissionMissing) {
            $this->assertNotNull(Permission::tryFrom((string) $error->permission), 'The missing permission is a key of the catalogue.');
        }
        if ($code === RefusalCode::AudienceExcludes) {
            $this->assertInstanceOf(\stdClass::class, $error->audience, 'The set is an object.');
            $this->assertSame(['set', 'recordId'], array_keys((array) $error->audience), 'The set names its key and the record it names, or null.');
            $this->assertNotNull(PeopleSetKey::tryFrom((string) $error->audience->set), 'The set is a key of the catalogue.');
        }
        $this->assertIsString($error->message);
        $this->assertIsString($error->devMessage);
        $this->assertInstanceOf(\stdClass::class, $error->fields, 'fields is an object.');
        $this->assertNotNull($code, "The code {$error->code} is in the catalogue.");
        $this->assertSame(RefusalResponse::statusOf($code->type()), $status, 'A refusal has the status of its type.');
        if ($declaration !== null) {
            $this->assertContains($code, $declaration->answerableRefusals(), "The operation {$declaration->operationId} can answer {$code->value}.");
        }
    }
}

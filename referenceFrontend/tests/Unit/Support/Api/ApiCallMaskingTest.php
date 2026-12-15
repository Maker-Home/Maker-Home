<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Api;

use App\ApiClient\AnswerReauthenticationRequest;
use App\ApiClient\AnswerReauthenticationRequestWay;
use App\ApiClient\ApiClient;
use App\ApiClient\ApiTransport;
use App\ApiClient\RecordHandedOverMethodsRequest;
use App\ApiClient\RecordHandedOverMethodsRequestPairsValue;
use App\ApiClient\UnexpectedAnswer;
use App\Services\Api\ApiCallLog;
use App\Services\Api\ApiCallStarts;
use App\Services\Api\RecordingApiTransport;
use App\Support\Api\ApiCallBody;
use App\Support\Api\ApiCallDetail;
use App\Support\Api\ApiCallMasking;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\Response;
use PHPUnit\Framework\TestCase;
use Tests\Support\GivenResponses;

/**
 * What the development bar keeps of a call it can open (docs/design.md D275, R665): the fields the
 * contract marks secret are masked, found on the generated client's request, and a part that holds them
 * is walked in place of being masked whole; a field the list names is masked whatever its case, and a
 * form's body field by field; a code or a key is masked only where its schema makes it a one-time code
 * or a credential, each held to the contract, and shows where it is a name; a refusal shows whole; a credential's header keeps only its name, and an Authorization header its
 * scheme; a body that is not text, or not the JSON it says it is, is not kept; a body is cut at the bound
 * on a whole character; and what is kept reads back as it was written.
 */
final class ApiCallMaskingTest extends TestCase
{
    public function test_the_fields_the_contract_marks_are_found_on_the_client_and_a_part_that_holds_them_is_walked(): void
    {
        $reauthentication = ApiCallMasking::maskedIn(ApiCallMasking::requestClasses('answerReauthentication'));

        $this->assertContains('answer', $reauthentication);
        $this->assertContains('passwordinuse', $reauthentication);
        $this->assertNotContains('way', $reauthentication, 'A field the contract does not mark is not.');
        $this->assertNotContains('pairs', ApiCallMasking::maskedIn(ApiCallMasking::requestClasses('recordHandedOverMethods')), 'A part that holds marks is walked, not masked whole.');
        $this->assertSame([], ApiCallMasking::requestClasses('noSuchOperation'));
        $this->assertSame([], ApiCallMasking::getResourceClasses('noSuchOperation'));
    }

    public function test_an_access_cards_number_is_masked_where_its_name_shows(): void
    {
        $masked = ApiCallMasking::fields(['number' => '0000510001', 'name' => 'Blue fob', 'replacementFor' => 'CardCardCardCardCard01'], ApiCallMasking::requestClasses('assignAccessCard'));

        $this->assertSame(['number' => ApiCallMasking::HIDDEN, 'name' => 'Blue fob', 'replacementFor' => 'CardCardCardCardCard01'], $masked);
    }

    public function test_each_credential_field_named_by_its_schema_is_in_the_contract_and_each_value_the_contract_says_is_shown_once_is_masked(): void
    {
        $text = file_get_contents(dirname(__DIR__, 5).'/api/openapi.json');
        $this->assertIsString($text);
        $schemas = json_decode($text, true)['components']['schemas'] ?? null;
        $this->assertIsArray($schemas);
        foreach (ApiCallMasking::CREDENTIAL_FIELDS as $class => $fields) {
            $this->assertTrue(class_exists('App\\ApiClient\\'.$class), "{$class} is a class of the client.");
            foreach ($fields as $field) {
                $this->assertArrayHasKey($field, $schemas[lcfirst($class)]['properties'] ?? [], "{$class} has {$field} in the contract.");
            }
        }
        $always = array_map(strtolower(...), ApiCallMasking::SECRET_FIELDS);
        $found = 0;
        foreach ($schemas as $schema => $definition) {
            foreach ($definition['properties'] ?? [] as $field => $property) {
                if (isset($property['$ref']) || preg_match('/shown (this )?once|one-time|good once|works once/i', (string) ($property['description'] ?? '')) !== 1) {
                    continue;
                }
                $found++;
                $this->assertTrue(in_array(strtolower($field), $always, true) || ($property['x-secret'] ?? false) === true
                    || in_array($field, ApiCallMasking::CREDENTIAL_FIELDS[ucfirst($schema)] ?? [], true), "{$schema}.{$field} is masked.");
            }
        }
        $this->assertGreaterThan(5, $found, 'The contract was read.');
    }

    public function test_a_field_only_the_contract_marks_is_masked_when_its_operation_is_called(): void
    {
        $answer = 'answerSecret'.bin2hex(random_bytes(6));
        $log = new ApiCallLog;
        $log->begin([], true);
        $client = new ApiClient(new RecordingApiTransport((new GivenResponses)->give(204, [], '')->give(201, ['Content-Type' => 'application/json'], '{}'), $log, new ApiCallStarts));

        $client->answerReauthentication('ReauthenticationId0001', new AnswerReauthenticationRequest(AnswerReauthenticationRequestWay::Password, $answer, 'inUse'.$answer));
        try {
            $client->recordHandedOverMethods('aPlugin', new RecordHandedOverMethodsRequest(['one' => new RecordHandedOverMethodsRequestPairsValue('oldOne', 'newOne')]));
        } catch (UnexpectedAnswer) {
            // The answer given is not the operation's; the call was recorded before it was read.
        }
        [$reauthentication, $handOver] = array_values($log->kept());

        $this->assertNotContains('answer', array_map(strtolower(...), ApiCallMasking::SECRET_FIELDS), 'The list does not name it.');
        $this->assertSame('answerReauthentication', $reauthentication->operation);
        $this->assertSame('{"way":"password","answer":"hidden","passwordInUse":"hidden"}', $reauthentication->requestBody?->text);
        $this->assertStringNotContainsString($answer, (string) json_encode($reauthentication->toArray()));
        $this->assertSame('{"pairs":{"one":{"oldToken":"hidden","newToken":"hidden"}}}', $handOver->requestBody?->text);
    }

    public function test_a_named_field_is_masked_whatever_its_case_nested_and_in_a_list_and_a_flag_a_number_or_nothing_is_not(): void
    {
        $masked = ApiCallMasking::fields(json_decode('{"Password":"p1","items":[{"apiKey":"k1"},{"inner":{"SECRET":"s1"}}],"token":null,"secret":true,"refreshToken":7,"name":"shown","empty":{}}', false));

        $this->assertSame('{"Password":"hidden","items":[{"apiKey":"hidden"},{"inner":{"SECRET":"hidden"}}],"token":null,"secret":true,"refreshToken":7,"name":"shown","empty":{}}', json_encode($masked));
    }

    public function test_a_code_or_a_key_is_masked_where_its_schema_makes_it_a_credential_and_shown_where_it_is_a_name(): void
    {
        $code = 'theSignInCode'.bin2hex(random_bytes(6));
        $typed = 'typedCode'.bin2hex(random_bytes(6));
        $integrationKey = 'mhk_theKey'.bin2hex(random_bytes(6));
        $purchase = 'thePurchaseSecret'.bin2hex(random_bytes(6));

        $signInCode = self::answered('issueSignInCode', 200, ['code' => $code, 'expiresAt' => 'later']);
        $confirmed = ApiCallMasking::detail('confirmAuthenticatorSetUp', 'POST', '/api/v1/x', [], ['code' => $typed], [], self::respond(200, ['recoveryCodes' => ['oneCode', 'twoCode']]), 1, 1000);
        $picture = '<svg><desc>'.$integrationKey.' https://server.example.org</desc></svg>';
        $made = self::answered('makeIntegrationKey', 201, ['key' => $integrationKey, 'etag' => '"r14b1bec13ae8b5937bb4197700babdc9"', 'send' => null, 'qrCode' => $picture, 'serverUrl' => 'https://server.example.org', 'serverCertificateFingerprint' => null, 'integrationKey' => ['id' => 'IntegrationKeyId01', 'etag' => '"r45733320c754966cb30b8b27e27ae2ba"', 'name' => 'A reader', 'permissions' => ['access.check']]]);
        $started = self::answered('startMembershipPurchase', 201, ['purchase' => ['id' => 'PurchaseId01', 'etag' => '"r02f3f9c4bcbe6b76b613fc9c55b0f7d0"'], 'secret' => $purchase]);
        $setting = self::answered('readSetting', 200, ['key' => 'siteName', 'value' => 'A name', 'secret' => false]);
        $discount = ApiCallMasking::detail('quotePrice', 'POST', '/api/v1/x', [], ['code' => 'SPRING-DEAL'], [], self::respond(200, []), 1, 1000);
        $unknown = ApiCallMasking::detail('', 'GET', '/api/v1/x', [], null, [], self::respond(200, ['code' => 'aCode', 'key' => 'aKey']), 1, 1000);

        $this->assertStringNotContainsString($code, $signInCode);
        $this->assertStringContainsString('"code":"hidden"', $signInCode);
        $this->assertStringNotContainsString($typed, (string) json_encode($confirmed->toArray()));
        $this->assertStringNotContainsString('oneCode', $confirmed->responseBody->text ?? '', 'Recovery codes are masked.');
        $this->assertStringNotContainsString($integrationKey, $made);
        $this->assertStringContainsString('"qrCode":"hidden"', $made, 'The QR code holds the key, and is masked.');
        $this->assertStringContainsString('"serverUrl":"https://server.example.org"', $made, 'The server\'s address shows.');
        $this->assertStringContainsString('"name":"A reader"', $made, 'The key\'s record shows.');
        $this->assertStringNotContainsString($purchase, $started);
        $this->assertStringContainsString('"key":"siteName"', $setting, 'A setting\'s key is a name and shows.');
        $this->assertStringContainsString('"secret":false', $setting, 'Whether it is a secret shows.');
        $this->assertStringContainsString('SPRING-DEAL', (string) $discount->requestBody?->text, 'A discount code is a name the payer types, and shows.');
        $this->assertSame('{"code":"aCode","key":"aKey"}', $unknown->responseBody->text, 'A code or a key outside those schemas shows.');
    }

    public function test_a_refused_answer_shows_its_code_its_message_and_its_fields_whole(): void
    {
        $refusal = ['error' => ['code' => 'invalidField', 'message' => 'The password is too short.', 'devMessage' => 'Too short.', 'fields' => ['password' => 'Use at least twelve characters.', 'token' => 'Not this one.']]];

        $detail = ApiCallMasking::detail('signInWithPassword', 'POST', '/api/v1/x', [], ['password' => 'p1'], [], self::respond(422, $refusal), 1, 1000);

        $this->assertSame((string) json_encode($refusal, JSON_UNESCAPED_SLASHES), $detail->responseBody->text);
        $this->assertStringNotContainsString('p1', (string) $detail->requestBody?->text);
    }

    public function test_a_form_s_body_and_a_query_are_masked_field_by_field(): void
    {
        $body = ApiCallMasking::body('email=a%40example.org&password=p%26ss&token%5B0%5D=t1&note=', 'application/x-www-form-urlencoded; charset=UTF-8', [], 1000);

        $this->assertSame('email=a%40example.org&password=hidden&token%5B0%5D=hidden&note=', $body->text);
        $this->assertSame('limit=5&secret=hidden&cursor=a%20b&code=c1', ApiCallMasking::query(['limit' => '5', 'secret' => 's1', 'cursor' => 'a b', 'code' => 'c1']));
        $this->assertSame('pin=hidden', ApiCallMasking::query(['pin' => 'p'], ['pin']), 'A name the operation marks is masked too.');
    }

    public function test_a_credential_s_header_keeps_its_name_and_an_authorization_header_its_scheme(): void
    {
        $lines = ApiCallMasking::headers([
            'Authorization' => ['Bearer theToken'],
            'proxy-authorization' => 'Basic dXNlcjpwYXNz',
            'Cookie' => ['a=1', 'b=2'],
            'set-cookie' => 'c=3',
            'MH-Integration-Key' => 'theKey',
            'MH-Caller-Key' => 'theCarriedKey',
            'MH-Browser-Session' => 'theHandle',
            'Idempotency-Key' => 'shown',
        ]);

        $this->assertSame([
            ['name' => 'Authorization', 'value' => 'Bearer hidden'],
            ['name' => 'proxy-authorization', 'value' => 'Basic hidden'],
            ['name' => 'Cookie', 'value' => 'hidden'],
            ['name' => 'Cookie', 'value' => 'hidden'],
            ['name' => 'set-cookie', 'value' => 'hidden'],
            ['name' => 'MH-Integration-Key', 'value' => 'hidden'],
            ['name' => 'MH-Caller-Key', 'value' => 'hidden'],
            ['name' => 'MH-Browser-Session', 'value' => 'hidden'],
            ['name' => 'Idempotency-Key', 'value' => 'shown'],
        ], $lines);
        $this->assertSame([['name' => 'Authorization', 'value' => 'hidden']], ApiCallMasking::headers(['Authorization' => 'aTokenWithNoScheme']));
    }

    public function test_a_body_that_is_not_text_or_not_the_json_it_says_is_not_kept_and_its_type_and_size_are(): void
    {
        $names = [];

        $photo = ApiCallMasking::body("\x89PNG\r\n", 'image/png', $names, 1000);
        $broken = ApiCallMasking::body('{"password":"p1"', 'application/json', $names, 1000);
        $notUtf8 = ApiCallMasking::body("text \xff", 'text/plain', $names, 1000);
        $html = ApiCallMasking::body('<p>shown</p>', 'text/html', $names, 1000);
        $empty = ApiCallMasking::body('', 'application/json', $names, 1000);

        $this->assertFalse($photo->kept());
        $this->assertSame(['image/png', 6], [$photo->type, $photo->bytes]);
        $this->assertFalse($broken->kept());
        $this->assertSame(16, $broken->bytes);
        $this->assertFalse($notUtf8->kept());
        $this->assertSame('<p>shown</p>', $html->text);
        $this->assertTrue($empty->isEmpty());
    }

    public function test_a_body_over_the_bound_is_cut_on_a_whole_character_and_says_by_how_much(): void
    {
        $body = ApiCallMasking::body('ab'.str_repeat('é', 10), 'text/plain', [], 5);

        $this->assertSame('abé', $body->text, 'The character the bound falls inside is left out whole.');
        $this->assertSame(22, $body->bytes);
        $this->assertSame(18, $body->cutBytes);
        $this->assertSame('abé', $body->shown(), 'A cut body is shown as kept.');
        $this->assertSame(0, ApiCallMasking::body('abc', 'text/plain', [], 3)->cutBytes);
    }

    public function test_a_json_body_is_shown_indented(): void
    {
        $body = new ApiCallBody('application/problem+json', 9, '{"a":[1]}');

        $this->assertSame("{\n    \"a\": [\n        1\n    ]\n}", $body->shown());
        $this->assertSame('', (new ApiCallBody('image/png', 9, null))->shown());
    }

    public function test_what_is_kept_reads_back_as_it_was_written_and_anything_of_another_shape_does_not(): void
    {
        $detail = new ApiCallDetail('readHealth', 'GET', '/api/v1/health?limit=5', [['name' => 'Accept', 'value' => 'application/json']],
            null, 200, 7, [['name' => 'Content-Type', 'value' => 'application/json']], new ApiCallBody('application/json', 15, '{"status":"ok"}'));
        $posted = new ApiCallDetail('', 'POST', '/api/v1/x', [], new ApiCallBody('image/png', 3, null), 500, 1, [], new ApiCallBody('', 0, ''));

        $this->assertEquals($detail, ApiCallDetail::fromStored($detail->toArray()));
        $this->assertEquals($posted, ApiCallDetail::fromStored($posted->toArray()));
        $this->assertTrue($posted->failed());
        $this->assertNull(ApiCallDetail::fromStored([...$detail->toArray(), 'status' => '200']));
        $this->assertNull(ApiCallDetail::fromStored([...$detail->toArray(), 'responseBody' => 'text']));
        $this->assertNull(ApiCallDetail::fromStored([...$detail->toArray(), 'requestBody' => ['type' => 'x']]));
    }

    public function test_the_operation_s_markers_are_not_shown_as_headers_where_the_answer_has_no_record_of_its_transfer(): void
    {
        $answer = new Response(new PsrResponse(503, ['Content-Type' => 'application/json'], '{}'));

        $detail = ApiCallMasking::detail('', 'POST', '/api/v1/x', [], ['a' => 1], [ApiTransport::FIRST_PARTY => '1', ApiTransport::KEY_ONLY => '1', 'Idempotency-Key' => 'k'], $answer, 3, 1000);

        $this->assertSame([['name' => 'Idempotency-Key', 'value' => 'k']], $detail->requestHeaders);
        $this->assertNotNull($detail->requestBody);
        $this->assertSame('{"a":1}', $detail->requestBody->text);
        $this->assertSame('application/json', $detail->requestBody->type);
    }

    /**
     * An answer of the given status with a JSON body.
     *
     * @param  int  $status  Its status.
     * @param  array<array-key, mixed>  $body  Its body's fields.
     */
    private static function respond(int $status, array $body): Response
    {
        return new Response(new PsrResponse($status, ['Content-Type' => 'application/json'], (string) json_encode($body)));
    }

    /**
     * The response's body as kept, for an operation answered with these fields.
     *
     * @param  string  $operation  The operation.
     * @param  int  $status  The answer's status.
     * @param  array<array-key, mixed>  $body  The answer's fields.
     */
    private static function answered(string $operation, int $status, array $body): string
    {
        return (string) ApiCallMasking::detail($operation, 'POST', '/api/v1/x', [], null, [], self::respond($status, $body), 1, 1000)->responseBody->text;
    }
}

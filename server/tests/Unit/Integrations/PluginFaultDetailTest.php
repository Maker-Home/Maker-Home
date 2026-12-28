<?php

declare(strict_types=1);

namespace Tests\Unit\Integrations;

use App\Services\Integrations\PluginFaults;
use App\Support\Integrations\PluginFaultDetail;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\ConnectionException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The technical detail of a plugin fault: the throw behind it, its addresses stripped and its secrets masked (INT-11, LOG-3). */
final class PluginFaultDetailTest extends TestCase
{
    public function test_an_address_loses_its_query_string_and_fragment_and_keeps_its_scheme_host_port_and_path(): void
    {
        $this->assertSame(
            'for https://api.example.com:8443/v2/accounts/123/contacts then (http://example.org/a) and "ftp://example.org/b"',
            PluginFaultDetail::stripped('for https://api.example.com:8443/v2/accounts/123/contacts?$filter=Email%20eq%20person%40example.org#part then (http://example.org/a?x=1) and "ftp://example.org/b#top"'),
        );
    }

    public function test_the_userinfo_of_an_address_is_masked(): void
    {
        $this->assertSame('at https://***@api.example.com/v1', PluginFaultDetail::stripped('at https://sample-user:sample-password@api.example.com/v1'));
    }

    public function test_an_authorization_a_bearer_and_a_basic_value_are_masked_whatever_their_case(): void
    {
        $this->assertSame(
            'Authorization: *** then bearer *** then BASIC *** and authorization: ***',
            PluginFaultDetail::stripped('Authorization: Bearer tok_sample_one then bearer tok_sample_two then BASIC c2FtcGxlOnNhbXBsZQ== and authorization: rawSampleValue'),
        );
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function pairs(): array
    {
        return [
            'key=value' => ['refused access_token=tok_sample&next=1', 'refused access_token=***&next=1'],
            'key: value' => ['Client-Secret: sample_secret, then', 'Client-Secret: ***, then'],
            'key => value' => ['[apiKey => sample_key]', '[apiKey => ***]'],
            '"key": "value"' => ['{"session_id": "sample session id", "name": "Sample"}', '{"session_id": "***", "name": "Sample"}'],
        ];
    }

    #[DataProvider('pairs')]
    public function test_the_value_of_a_key_that_names_a_secret_is_masked_in_each_form_of_a_pair(string $text, string $stripped): void
    {
        $this->assertSame($stripped, PluginFaultDetail::stripped($text));
    }

    public function test_each_word_that_names_a_secret_masks_its_keys_value(): void
    {
        foreach (['token', 'secret', 'password', 'passwd', 'apikey', 'api_key', 'api-key', 'authorization', 'credential', 'signature', 'cookie', 'session'] as $word) {
            $this->assertSame("my{$word}=*** and plain=kept", PluginFaultDetail::stripped("my{$word}=sample_value and plain=kept"), $word);
        }
    }

    public function test_a_control_character_but_a_newline_becomes_a_space(): void
    {
        $this->assertSame("one two three\nfour", PluginFaultDetail::stripped("one\ttwo\x07\r\x1bthree\nfour"));
    }

    public function test_the_detail_holds_the_throw_its_causes_the_call_and_the_limit(): void
    {
        $address = 'https://api.example.com/v1/contacts?token=tok_sample_value';
        $message = 'cURL error 7: Failed to connect for '.$address;
        $thrown = new \RuntimeException('The import stopped.', 0, new ConnectionException($message, 0, new ConnectException($message, new Request('POST', $address))));

        $this->assertSame(implode("\n", [
            'RuntimeException: The import stopped.',
            'Caused by Illuminate\Http\Client\ConnectionException: cURL error 7: Failed to connect for https://api.example.com/v1/contacts',
            'Caused by GuzzleHttp\Exception\ConnectException',
            'Call: POST https://api.example.com/v1/contacts',
            'Limit: 30 seconds',
        ]), PluginFaultDetail::of($thrown, 30));
    }

    public function test_a_database_failure_in_the_chain_is_described_without_a_value(): void
    {
        $driver = new \PDOException("SQLSTATE[23505]: Unique violation: 7 ERROR:  duplicate key value violates unique constraint \"samples_code_key\"\nDETAIL:  Key (code)=(sample-secret-code) already exists.");
        $driver->errorInfo = ['23505', 7, 'duplicate key'];
        $query = new QueryException('pgsql', 'insert into samples (code) values (?)', ['sample-secret-code'], $driver);

        $detail = PluginFaultDetail::of(new \RuntimeException('It could not save.', 0, $query), 5);

        $this->assertSame(implode("\n", [
            'RuntimeException: It could not save.',
            'Caused by Illuminate\Database\QueryException: SQLSTATE[23505]: Unique violation: 7 ERROR:  duplicate key value violates unique constraint "samples_code_key" (SQL: insert into samples (code) values (?))',
            'Caused by PDOException: SQLSTATE[23505]: Unique violation: 7 ERROR:  duplicate key value violates unique constraint "samples_code_key"',
            'Limit: 5 seconds',
        ]), $detail);
    }

    public function test_a_detail_is_cut_at_its_most(): void
    {
        $detail = PluginFaultDetail::of(new \RuntimeException(str_repeat('x', PluginFaults::DETAIL_MAX_LENGTH + 100)), 30);

        $this->assertSame(PluginFaults::DETAIL_MAX_LENGTH, mb_strlen($detail));
        $this->assertStringStartsWith('RuntimeException: xxx', $detail);
    }
}

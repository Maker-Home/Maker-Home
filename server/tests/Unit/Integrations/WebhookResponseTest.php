<?php

declare(strict_types=1);

namespace Tests\Unit\Integrations;

use App\Contracts\Capabilities\PluginNonsense;
use App\Contracts\Capabilities\WebhookResponse;
use App\Contracts\Capabilities\WebhookVerification;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What a receiver may ask the door to answer a proven call with (docs/design.md INT-9, SEC-26, R103): 1
 * to 512 printable ASCII characters, sent as plain text, and only on a call it proved.
 */
final class WebhookResponseTest extends TestCase
{
    public function test_a_text_up_to_the_limit_is_taken_as_plain_text_on_a_proven_call(): void
    {
        $text = str_repeat('a', WebhookResponse::MAX_LENGTH);

        $response = WebhookVerification::verified('record', $text)->response;

        $this->assertInstanceOf(WebhookResponse::class, $response);
        $this->assertSame([$text, 'text/plain; charset=utf-8'], [$response->body, $response->contentType]);
        $this->assertNull(WebhookVerification::verified('record')->response);
        $this->assertNull(WebhookVerification::refused('Not genuine.')->response);
    }

    public function test_a_short_xml_document_is_taken_as_xml_and_any_other_type_is_nonsense(): void
    {
        $response = WebhookVerification::verified('record', '<?xml version="1.0" encoding="UTF-8"?><Response></Response>', null, WebhookResponse::XML_TYPE)->response;

        $this->assertInstanceOf(WebhookResponse::class, $response);
        $this->assertSame('text/xml; charset=utf-8', $response->contentType);
        $this->expectException(PluginNonsense::class);
        WebhookVerification::verified('record', '<p>Hello</p>', null, 'text/html');
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function notPlainText(): array
    {
        return [
            'empty' => [''],
            'past the limit' => [str_repeat('a', WebhookResponse::MAX_LENGTH + 1)],
            'a line break' => ["challenge\r\nSet-Cookie: x=1"],
            'a trailing line break' => ["challenge\n"],
            'not ASCII' => ["d\u{e9}fi"],
        ];
    }

    #[DataProvider('notPlainText')]
    public function test_a_text_that_is_not_short_plain_ascii_is_nonsense(string $text): void
    {
        $this->expectException(PluginNonsense::class);

        WebhookVerification::verified('record', $text);
    }
}

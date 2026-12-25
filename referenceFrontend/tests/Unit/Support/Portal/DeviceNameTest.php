<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Portal;

use App\Support\Portal\DeviceName;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A browser's string is shown by a short name, and a long one it cannot name is cut short.
 */
final class DeviceNameTest extends TestCase
{
    /**
     * Browsers' own strings and the names they are shown by.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function strings(): array
    {
        return [
            'Firefox on Linux' => ['Mozilla/5.0 (X11; Linux x86_64; rv:128.0) Gecko/20100101 Firefox/128.0', 'Firefox on Linux'],
            'Chrome on Windows' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36', 'Chrome on Windows'],
            'Edge, not Chrome' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36 Edg/126.0.0.0', 'Edge on Windows'],
            'Safari on a Mac' => ['Mozilla/5.0 (Macintosh; Intel Mac OS X 14_5) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Safari/605.1.15', 'Safari on Mac'],
            'Safari on an iPhone, not a Mac' => ['Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Mobile/15E148 Safari/604.1', 'Safari on iPhone'],
            'Chrome on Android, not Linux' => ['Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Mobile Safari/537.36', 'Chrome on Android'],
            'Firefox on an iPhone' => ['Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) FxiOS/127.0 Mobile/15E148 Safari/605.1.15', 'Firefox on iPhone'],
            'a system alone' => ['Something (Linux)', 'Linux'],
            'a string it does not know' => ['Phone, Sample browser', 'Phone, Sample browser'],
            'nothing' => ['  ', 'Unknown browser'],
        ];
    }

    #[DataProvider('strings')]
    public function test_a_browsers_string_is_shown_by_a_short_name(string $device, string $shown): void
    {
        $this->assertSame($shown, DeviceName::of($device));
    }

    public function test_a_long_string_it_cannot_name_is_cut_short(): void
    {
        $shown = DeviceName::of(str_repeat('a', 200));

        $this->assertSame(DeviceName::LONGEST, mb_strlen($shown));
        $this->assertStringEndsWith('…', $shown);
    }
}

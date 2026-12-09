<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\ApiClient\ApiTransport;
use App\Providers\ApiServiceProvider;
use App\Services\Api\HttpApiTransport;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The frontend's concurrency, MH_FRONTEND_CONCURRENCY: the host's, written at install, with no built-in
 * value, so one that is not a whole number above nought stops a request at boot and the making of the
 * transport, naming the variable; a command boots without it.
 */
final class ConcurrencySettingTest extends TestCase
{
    /**
     * Values that are not a whole number above nought.
     *
     * @return array<string, array{0: string}>
     */
    public static function notANumber(): array
    {
        return ['empty' => [''], 'nought' => ['0'], 'a word' => ['six'], 'a leading nought' => ['06']];
    }

    #[DataProvider('notANumber')]
    public function test_a_value_that_is_not_a_whole_number_above_nought_makes_no_transport_and_names_the_variable(string $value): void
    {
        config(['frontend.api_pool_concurrency' => $value]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('MH_FRONTEND_CONCURRENCY is "'.$value.'", not a whole number above nought');

        $this->app->make(ApiTransport::class);
    }

    public function test_a_whole_number_makes_the_transport_and_a_command_boots_without_one(): void
    {
        config(['frontend.api_pool_concurrency' => '5']);
        $this->assertInstanceOf(HttpApiTransport::class, $this->app->make(ApiTransport::class));

        config(['frontend.api_pool_concurrency' => '']);
        (new ApiServiceProvider($this->app))->boot();
        $this->addToAssertionCount(1);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use App\Services\Contract\ClientGenerator;
use App\Services\Contract\ContractFiles;
use Illuminate\Support\Facades\Process;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * The committed client's table of what each operation's permission is (docs/design.md PRM-1, API-10):
 * it holds every operation of the committed contract and no other, and each row says what the
 * contract's `x-permission`, `x-builtIn` and `x-alsoAsks` say. The client is read in a process of its
 * own, since its classes are the frontend's.
 *
 * It holds a rule over the whole contract or the whole code, so it is in the group rules, which `mh test rules`
 * runs before every change is landed.
 */
#[Group('rules')]
final class OperationPermissionsClientTest extends TestCase
{
    public function test_the_client_holds_the_permission_of_every_operation_as_the_contract_states_it(): void
    {
        $files = $this->app->make(ContractFiles::class);
        $contract = ContractFiles::read($files->contractPath());
        $expected = [];
        foreach ($contract['paths'] as $operations) {
            foreach ($operations as $operation) {
                if (! is_array($operation) || ! isset($operation['operationId'])) {
                    continue;
                }
                $permission = $operation['x-permission'] ?? null;
                $expected[$operation['operationId']] = [
                    'permission' => $permission === 'public' ? null : $permission,
                    'public' => $permission === 'public',
                    'builtInOnly' => $permission === null,
                    'allPermissions' => $permission === 'system.globalAdmin',
                    'for' => $operation['x-builtIn']['for'] ?? [],
                    'forEach' => $operation['x-builtIn']['forEach'] ?? [],
                    'alsoAsks' => $operation['x-alsoAsks'] ?? [],
                ];
            }
        }
        ksort($expected, SORT_STRING);

        // The website directory's five operations are switched off with its routes (DIR-1 to DIR-5): 628 with them.
        $this->assertCount(744, $expected, 'The contract holds the operations it is known to hold.');
        $this->assertSame($expected, $this->read($files->clientFolder()));
    }

    public function test_a_permission_the_catalogue_does_not_hold_stops_the_client(): void
    {
        $contract = ContractFiles::read($this->app->make(ContractFiles::class)->contractPath());
        $contract['paths']['/api/v1/people']['get']['x-alsoAsks'] = ['members.nothing.view'];

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage("listPeople: members.nothing.view is not in the contract's catalogue of PermissionKey.");
        $this->app->make(ClientGenerator::class)->files($contract);
    }

    /**
     * Every row of the client's table, read through its methods in a process of its own.
     *
     * @param  string  $folder  The client's folder.
     * @return array<string, mixed>
     */
    private function read(string $folder): array
    {
        $autoload = var_export(base_path('vendor/autoload.php'), true);
        $clientFolder = var_export($folder, true);
        $script = sys_get_temp_dir().'/operationPermissions-'.bin2hex(random_bytes(6)).'.php';
        file_put_contents($script, <<<PHP
<?php

declare(strict_types=1);

require {$autoload};
spl_autoload_register(static function (string \$class): void {
    if (str_starts_with(\$class, 'App\\\\ApiClient\\\\')) {
        require {$clientFolder}.'/'.substr(\$class, strlen('App\\\\ApiClient\\\\')).'.php';
    }
});

use App\ApiClient\OperationPermissions;

\$ids = array_keys((new ReflectionClassConstant(OperationPermissions::class, 'OPERATIONS'))->getValue());
sort(\$ids, SORT_STRING);
\$rows = [];
foreach (\$ids as \$id) {
    \$rows[\$id] = [
        'permission' => OperationPermissions::permission(\$id)?->value,
        'public' => OperationPermissions::isPublic(\$id),
        'builtInOnly' => OperationPermissions::isBuiltInOnly(\$id),
        'allPermissions' => OperationPermissions::asksAllPermissions(\$id),
        'for' => array_map(static fn (\BackedEnum \$holder): string => (string) \$holder->value, OperationPermissions::builtInFor(\$id)),
        'forEach' => array_map(static fn (\BackedEnum \$relationship): string => (string) \$relationship->value, OperationPermissions::builtInForEach(\$id)),
        'alsoAsks' => array_map(static fn (\BackedEnum \$key): string => (string) \$key->value, OperationPermissions::alsoAsks(\$id)),
    ];
}
echo json_encode(\$rows, JSON_THROW_ON_ERROR);

PHP);

        $result = Process::run([PHP_BINARY, $script]);
        unlink($script);

        $this->assertSame('', $result->errorOutput());
        $this->assertSame(0, $result->exitCode(), $result->output());

        /** @var array<string, mixed> */
        return json_decode($result->output(), true, 512, JSON_THROW_ON_ERROR);
    }
}

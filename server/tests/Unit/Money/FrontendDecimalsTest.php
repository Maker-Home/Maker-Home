<?php

declare(strict_types=1);

namespace Tests\Unit\Money;

use App\Support\Money\Currencies;
use PhpParser\ConstExprEvaluator;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PHPUnit\Framework\TestCase;

/**
 * The reference frontend's table of decimals is the server's (docs/codingStandards.md, Database and data):
 * the two apps share no code, so the frontend keeps its own copy in `MoneyAmount`, and this test holds the
 * copy to `Currencies`, the one truth. It reads the frontend's file as text and never loads it.
 */
final class FrontendDecimalsTest extends TestCase
{
    /** The frontend's formatter, from the repository's root. */
    private const string FRONTEND_TABLE = 'referenceFrontend/app/Support/Admin/MoneyAmount.php';

    public function test_the_frontends_table_of_decimals_is_the_servers(): void
    {
        $server = new \ReflectionClassConstant(Currencies::class, 'DECIMALS');

        $this->assertSame($server->getValue(), self::frontendTable());
    }

    /**
     * The frontend's table, read from its file.
     *
     * @return array<mixed>
     */
    private static function frontendTable(): array
    {
        $code = (string) file_get_contents(dirname(__DIR__, 4).'/'.self::FRONTEND_TABLE);
        $statements = (new ParserFactory)->createForNewestSupportedVersion()->parse($code) ?? [];
        $constant = (new NodeFinder)->findFirst($statements, static fn (Node $node): bool => $node instanceof Node\Const_ && $node->name->toString() === 'DECIMALS');
        self::assertInstanceOf(Node\Const_::class, $constant);
        $table = (new ConstExprEvaluator)->evaluateDirectly($constant->value);
        self::assertIsArray($table);

        return $table;
    }
}

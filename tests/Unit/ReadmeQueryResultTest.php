<?php

declare(strict_types=1);

namespace Ladybug\Tests\Unit;

use Ladybug\QueryResult;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * The README lists the public members of QueryResult. This test keeps the list complete.
 */
#[CoversNothing]
final class ReadmeQueryResultTest extends TestCase
{
    public function testTheReadmeListsEveryPublicMember(): void
    {
        $readme = (string) file_get_contents(__DIR__ . '/../../README.md');
        preg_match('/^### QueryResult$.*?^```php$(.*?)^```$/ms', $readme, $block);
        $code = $block[1] ?? self::fail('No PHP block in the README section "QueryResult".');

        // These methods have a PHP syntax of their own.
        $syntax = ['count' => 'count($result)', 'getIterator' => 'foreach ($result', '__toString' => '(string) $result'];
        $class = new \ReflectionClass(QueryResult::class);

        foreach ($class->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            if (\in_array($method->name, ['__construct', '__destruct'], true)
                || str_contains((string) $method->getDocComment(), '@internal')) {
                continue;
            }

            self::assertStringContainsString($syntax[$method->name] ?? "\$result->{$method->name}(", $code);
        }

        foreach ($class->getProperties(\ReflectionProperty::IS_PUBLIC) as $property) {
            self::assertStringContainsString("\$result->{$property->name};", $code);
        }
    }
}

<?php

declare(strict_types=1);

namespace Ladybug\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * PHPStan learns the extension's classes and functions from a hand-written stub, and a
 * loaded extension hides whatever that stub is missing. So this test parses the C sources
 * and compares the names, in both directions, without building or loading the extension.
 * Signatures are not compared.
 */
#[CoversNothing]
final class ExtensionStubMatchesSourceTest extends TestCase
{
    private const ROOT = __DIR__ . '/../..';

    public function testTheStubDeclaresTheFunctionsTheExtensionRegisters(): void
    {
        preg_match_all('/\bZEND_FE\s*\(\s*(\w+)/', $this->cSource('ext/ladybug_arginfo.h'), $matches);

        self::assertNames($matches[1], $this->stubNames(T_FUNCTION), 'functions');
    }

    public function testTheStubDeclaresTheClassesTheExtensionRegisters(): void
    {
        preg_match_all(
            '/#\s*define\s+(\w+)\s+("[^"]*")/',
            $this->cSource('ext/ladybug_arginfo.h'),
            $defines,
        );
        $macros = array_combine($defines[1], $defines[2]);

        // The handle classes go through a helper, the exception classes do not.
        preg_match_all(
            '/(?:\bINIT_CLASS_ENTRY\s*\(\s*ce\s*,|\bladybug_register_handle_class\s*\((?!\s*const\b))\s*("[^"]*"|\w+)/',
            $this->cSource('ext/ladybug.c'),
            $matches,
        );

        $classes = array_map(
            static fn(string $name): string => str_replace('\\\\', '\\', trim($macros[$name] ?? $name, '"')),
            $matches[1],
        );

        self::assertNames($classes, $this->stubNames(T_CLASS), 'classes');
    }

    /**
     * @param list<string> $registered
     * @param list<string> $declared
     */
    private static function assertNames(array $registered, array $declared, string $kind): void
    {
        self::assertNotEmpty($registered, "the parser found no {$kind} in the C sources");
        self::assertSame(
            [],
            array_values(array_diff($registered, $declared)),
            "{$kind} registered by the extension but missing from the stub",
        );
        self::assertSame(
            [],
            array_values(array_diff($declared, $registered)),
            "{$kind} declared by the stub but not registered by the extension",
        );
    }

    /** A C file without its block comments. */
    private function cSource(string $path): string
    {
        $source = file_get_contents(self::ROOT . '/' . $path);
        self::assertIsString($source);

        return (string) preg_replace('#/\*.*?\*/#s', '', $source);
    }

    /**
     * Fully qualified names of the classes (T_CLASS) or global functions (T_FUNCTION).
     *
     * @return list<string>
     */
    private function stubNames(int $kind): array
    {
        $source = file_get_contents(self::ROOT . '/stubs/ladybug-ext.stub.php');
        self::assertIsString($source);

        $tokens = array_values(array_filter(
            \PhpToken::tokenize($source),
            static fn(\PhpToken $token): bool => !$token->isIgnorable(),
        ));

        $namespace = '';
        $names = [];
        foreach ($tokens as $i => $token) {
            if ($token->is(T_NAMESPACE)) {
                $namespace = $tokens[$i + 1]->is('{') ? '' : $tokens[$i + 1]->text . '\\';
            } elseif ($token->is($kind) && $tokens[$i + 1]->is(T_STRING)) {
                if ($kind === T_CLASS || $namespace === '') {
                    $names[] = $namespace . $tokens[$i + 1]->text;
                }
            }
        }

        return $names;
    }
}

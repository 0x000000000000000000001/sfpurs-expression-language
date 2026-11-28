<?php

declare(strict_types=1);

namespace Sfpurs\ExpressionLanguage\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Sfpurs\ExpressionLanguage\DropIn\SfpursExpressionLanguage;
use Sfpurs\ExpressionLanguage\Engine;
use Sfpurs\ExpressionLanguage\Tests\Fixtures\FooBackedEnum;
use Sfpurs\ExpressionLanguage\Tests\Fixtures\FooEnum;
use Sfpurs\ExpressionLanguage\Tests\Fixtures\TestProvider;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TraceableAdapter;
use Symfony\Component\ExpressionLanguage\ConstantFunctionProvider;
use Symfony\Component\ExpressionLanguage\Exception\DivisionByZeroError;
use Symfony\Component\ExpressionLanguage\Exception\ExceptionInterface;
use Symfony\Component\ExpressionLanguage\Exception\LogicException;
use Symfony\Component\ExpressionLanguage\Exception\RuntimeException;
use Symfony\Component\ExpressionLanguage\Exception\TypeError;
use Symfony\Component\ExpressionLanguage\ExpressionFunction;
use Symfony\Component\ExpressionLanguage\ExpressionLanguage;
use Symfony\Component\ExpressionLanguage\ParsedExpression;
use Symfony\Component\ExpressionLanguage\Parser;
use Symfony\Component\ExpressionLanguage\SyntaxError;

/**
 * Full parity test suite mirroring Symfony 8.2's official ExpressionLanguageTest
 * against SfpursExpressionLanguage (and cross-checking compile/dump against Symfony).
 */
final class ExpressionLanguageTest extends TestCase
{
    private static function mode(): string
    {
        return \getenv('SFPURS_MODE') ?: Engine::MODE_AUTO;
    }

    private function createEl(?CacheItemPoolInterface $cache = null, iterable $providers = []): SfpursExpressionLanguage
    {
        return new SfpursExpressionLanguage($cache, $providers, self::mode());
    }

    public function testCachedParse(): void
    {
        $cacheMock = $this->createMock(CacheItemPoolInterface::class);
        $cacheItemMock = $this->createMock(CacheItemInterface::class);
        $savedParsedExpression = null;
        $el = $this->createEl($cacheMock);

        $cacheMock
            ->expects($this->once())
            ->method('getItem')
            ->with('1%20%2B%201%2F%2F')
            ->willReturn($cacheItemMock);

        $cacheItemMock
            ->expects($this->once())
            ->method('get')
            ->willReturnCallback(static function () use (&$savedParsedExpression) {
                return $savedParsedExpression;
            });

        $cacheItemMock
            ->expects($this->once())
            ->method('set')
            ->with($this->isInstanceOf(ParsedExpression::class))
            ->willReturnCallback(static function ($parsedExpression) use (&$savedParsedExpression, $cacheItemMock) {
                $savedParsedExpression = $parsedExpression;

                return $cacheItemMock;
            });

        $cacheMock
            ->expects($this->once())
            ->method('save')
            ->with($cacheItemMock)
            ->willReturn(true);

        $parsed = $el->parse('1 + 1', []);
        $this->assertSame($savedParsedExpression, $parsed);
        $this->assertSame($savedParsedExpression, $el->parse('1 + 1', []));
    }

    public function testKeepsTheLastUsedParsedExpressionsInMemory(): void
    {
        $cache = new TraceableAdapter(new ArrayAdapter());
        $el = $this->createEl($cache);

        for ($i = 0; $i < 1024; ++$i) {
            $el->parse((string) $i, []);
        }

        $el->parse('0', []);
        $el->parse('1024', []);
        $cache->clearCalls();

        $el->parse('0', []);
        $el->parse('1024', []);
        $this->assertSame([], $cache->getCalls());

        $el->parse('1', []);
        $this->assertSame(['getItem'], \array_column($cache->getCalls(), 'name'));
    }

    #[DataProvider('basicPhpFunctionProvider')]
    public function testBasicPhpFunction(string $expression, int $expected, string $compiled): void
    {
        $el = $this->createEl();
        $this->assertSame($expected, $el->evaluate($expression));
        $this->assertSame($compiled, $el->compile($expression));
    }

    public static function basicPhpFunctionProvider(): array
    {
        return [
            ['min(1,2,3)', 1, '\min(1, 2, 3)'],
            ['max(1,2,3)', 3, '\max(1, 2, 3)'],
            ['count([1, 2, 3])', 3, '\count([0 => 1, 1 => 2, 2 => 3])'],
        ];
    }

    #[IgnoreDeprecations]
    public function testConstantAndEnumBuiltins(): void
    {
        $el = $this->createEl();
        $this->assertSame(\PHP_VERSION, $el->evaluate('constant("PHP_VERSION")'));
        $this->assertSame('\constant("PHP_VERSION")', $el->compile('constant("PHP_VERSION")'));
        $this->assertSame(
            FooEnum::Foo,
            $el->evaluate('enum("Sfpurs\\\\ExpressionLanguage\\\\Tests\\\\Fixtures\\\\FooEnum::Foo")'),
        );
        $this->assertSame(
            FooBackedEnum::Bar,
            $el->evaluate('enum("Sfpurs\\\\ExpressionLanguage\\\\Tests\\\\Fixtures\\\\FooBackedEnum::Bar")'),
        );
        $this->assertSame(
            'Foo',
            $el->evaluate('enum("Sfpurs\\\\ExpressionLanguage\\\\Tests\\\\Fixtures\\\\FooBackedEnum::Bar").value'),
        );

        $compiled = $el->compile('enum("Sfpurs\\\\ExpressionLanguage\\\\Tests\\\\Fixtures\\\\FooEnum::Foo")');
        $this->assertSame(FooEnum::Foo, eval("return {$compiled};"));
    }

    #[IgnoreDeprecations]
    public function testEnumFunctionWithNonEnumThrows(): void
    {
        $this->expectException(\TypeError::class);
        $this->expectExceptionMessage('The string "PHP_VERSION" is not the name of a valid enum case.');

        $this->createEl()->evaluate('enum("PHP_VERSION")');
    }

    #[DataProvider('providerTestCases')]
    public function testProviders(iterable $providers): void
    {
        $el = $this->createEl(null, $providers);
        $this->assertSame('foo', $el->evaluate('identity("foo")'));
        $this->assertSame('"foo"', $el->compile('identity("foo")'));
        $this->assertSame('FOO', $el->evaluate('strtoupper("foo")'));
        $this->assertSame('\strtoupper("foo")', $el->compile('strtoupper("foo")'));
        $this->assertSame('foo', $el->evaluate('strtolower("FOO")'));
        $this->assertSame('\strtolower("FOO")', $el->compile('strtolower("FOO")'));
        $this->assertTrue($el->evaluate('fn_namespaced()'));
        $this->assertSame('\Sfpurs\ExpressionLanguage\Tests\Fixtures\fn_namespaced()', $el->compile('fn_namespaced()'));
    }

    public static function providerTestCases(): iterable
    {
        yield 'array' => [[new TestProvider()]];
        yield 'Traversable' => [(static function () {
            yield new TestProvider();
        })()];
    }

    #[DataProvider('shortCircuitProviderEvaluate')]
    public function testShortCircuitOperatorsEvaluate(string $expression, array $values, bool $expected): void
    {
        $this->assertSame($expected, $this->createEl()->evaluate($expression, $values));
    }

    #[DataProvider('shortCircuitProviderCompile')]
    public function testShortCircuitOperatorsCompile(string $expression, array $names, bool $expected): void
    {
        $result = null;
        eval(\sprintf('$result = %s;', $this->createEl()->compile($expression, $names)));
        $this->assertSame($expected, $result);
    }

    public static function shortCircuitProviderEvaluate(): array
    {
        $object = new class(static::fail(...)) {
            public function __construct(private \Closure $fail)
            {
            }

            public function foo(): never
            {
                ($this->fail)();
            }
        };

        return [
            ['false and object.foo()', ['object' => $object], false],
            ['false && object.foo()', ['object' => $object], false],
            ['true || object.foo()', ['object' => $object], true],
            ['true or object.foo()', ['object' => $object], true],
        ];
    }

    public static function shortCircuitProviderCompile(): array
    {
        return [
            ['false and foo', ['foo' => 'foo'], false],
            ['false && foo', ['foo' => 'foo'], false],
            ['true || foo', ['foo' => 'foo'], true],
            ['true or foo', ['foo' => 'foo'], true],
        ];
    }

    public function testShortTernaryUsesItsConditionOnce(): void
    {
        $counter = new class {
            public int $calls = 0;

            public function next(): int
            {
                return ++$this->calls;
            }
        };
        $expression = '((counter.next() ?: 0) ?: 0) ?: 0';
        $el = $this->createEl();

        $this->assertSame(1, $el->evaluate($expression, ['counter' => $counter]));

        $result = null;
        $counter->calls = 0;
        eval(\sprintf('$result = %s;', $el->compile($expression, ['counter'])));
        $this->assertSame(1, $result);
    }

    public function testCachingForOverriddenVariableNames(): void
    {
        $el = $this->createEl();
        $el->evaluate('a + b', ['a' => 1, 'b' => 1]);
        $this->assertSame('($a + $B)', $el->compile('a + b', ['a', 'B' => 'b']));
    }

    public function testCachingWithDifferentNamesOrder(): void
    {
        $cacheMock = $this->createMock(CacheItemPoolInterface::class);
        $cacheItemMock = $this->createMock(CacheItemInterface::class);
        $el = $this->createEl($cacheMock);
        $saved = null;

        $cacheMock
            ->expects($this->once())
            ->method('getItem')
            ->with('a%20%2B%20b%2F%2Fa%7CB%3Ab')
            ->willReturn($cacheItemMock);

        $cacheItemMock
            ->expects($this->once())
            ->method('get')
            ->willReturnCallback(static function () use (&$saved) {
                return $saved;
            });

        $cacheItemMock
            ->expects($this->once())
            ->method('set')
            ->with($this->isInstanceOf(ParsedExpression::class))
            ->willReturnCallback(static function ($parsed) use (&$saved, $cacheItemMock) {
                $saved = $parsed;

                return $cacheItemMock;
            });

        $cacheMock
            ->expects($this->once())
            ->method('save')
            ->with($cacheItemMock)
            ->willReturn(true);

        $this->assertSame('($a + $B)', $el->compile('a + b', ['a', 'B' => 'b']));
        $this->assertSame('($a + $B)', $el->compile('a + b', ['B' => 'b', 'a']));
    }

    public function testStrictEqualityAndOperatorCollisions(): void
    {
        $el = $this->createEl();
        $this->assertSame('(123 === $a)', $el->compile('123 === a', ['a']));
        $this->assertSame('\in_array($foo->not, [0 => $bar], true)', $el->compile('foo.not in [bar]', ['foo', 'bar']));
        $this->assertTrue($el->evaluate('foo.not in [bar]', ['foo' => (object) ['not' => 'test'], 'bar' => 'test']));
    }

    #[DataProvider('getRegisterCallbacks')]
    public function testRegisterAfterParse(callable $registerCallback): void
    {
        $this->expectException(LogicException::class);
        $el = $this->createEl();
        $el->parse('1 + 1', []);
        $registerCallback($el);
    }

    #[DataProvider('getRegisterCallbacks')]
    public function testRegisterAfterEval(callable $registerCallback): void
    {
        $this->expectException(LogicException::class);
        $el = $this->createEl();
        $el->evaluate('1 + 1');
        $registerCallback($el);
    }

    #[DataProvider('getRegisterCallbacks')]
    public function testRegisterAfterCompile(callable $registerCallback): void
    {
        $this->expectException(LogicException::class);
        $el = $this->createEl();
        $el->compile('1 + 1');
        $registerCallback($el);
    }

    public static function getRegisterCallbacks(): array
    {
        return [
            'register' => [static fn (ExpressionLanguage $el) => $el->register('fn', static fn () => '', static fn () => null)],
            'addFunction' => [static fn (ExpressionLanguage $el) => $el->addFunction(new ExpressionFunction('fn', static fn () => '', static fn () => null))],
            'registerProvider' => [static fn (ExpressionLanguage $el) => $el->registerProvider(new TestProvider())],
        ];
    }

    #[DataProvider('provideNullSafe')]
    public function testNullSafeEvaluate(string $expression, mixed $foo): void
    {
        $this->assertNull($this->createEl()->evaluate($expression, ['foo' => $foo]));
    }

    #[DataProvider('provideNullSafe')]
    public function testNullSafeCompile(string $expression, mixed $foo): void
    {
        $compiled = $this->createEl()->compile($expression, ['foo' => 'foo']);
        $this->assertSame((new ExpressionLanguage())->compile($expression, ['foo' => 'foo']), $compiled);
        $this->assertNull(eval("return {$compiled};"));
    }

    public static function provideNullSafe(): iterable
    {
        $foo = new class extends \stdClass {
            public function bar(): null
            {
                return null;
            }
        };

        yield ['foo?.bar', null];
        yield ['foo?.bar()', null];
        yield ['foo.bar?.baz', (object) ['bar' => null]];
        yield ['foo.bar?.baz()', (object) ['bar' => null]];
        yield ['foo["bar"]?.baz', ['bar' => null]];
        yield ['foo["bar"]?.baz()', ['bar' => null]];
        yield ['foo.bar()?.baz', $foo];
        yield ['foo.bar()?.baz()', $foo];
        yield ['foo?.[0]', null];
        yield ['foo?.[0].bar', null];
        yield ['foo?.bar.baz', null];
        yield ['foo?.bar["baz"]', null];
        yield ['foo?.bar["baz"]["qux"]', null];
        yield ['foo?.bar["baz"]["qux"].quux', null];
        yield ['foo?.bar["baz"]["qux"].quux()', null];
        yield ['foo?.bar().baz', null];
        yield ['foo?.bar()["baz"]', null];
        yield ['foo?.bar()["baz"]["qux"]', null];
        yield ['foo?.bar()["baz"]["qux"].quux', null];
        yield ['foo?.bar()["baz"]["qux"].quux()', null];
    }

    #[DataProvider('provideInvalidNullSafe')]
    public function testNullSafeEvaluateFails(string $expression, mixed $foo, string $message): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage($message);
        $this->createEl()->evaluate($expression, ['foo' => $foo]);
    }

    public function testNullSafeEvaluateFailsWhileAnotherFiberEvaluatesSameParsedExpression(): void
    {
        $el = $this->createEl();
        $parsed = $el->parse('foo?.bar().baz', ['foo']);
        $foo = new class {
            public function bar(): null
            {
                \Fiber::suspend();

                return null;
            }
        };

        $fiber = new \Fiber(static fn () => $el->evaluate($parsed, ['foo' => $foo]));
        $fiber->start();

        $this->assertNull($el->evaluate($parsed, ['foo' => null]));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unable to get property "baz" of non-object "foo?.bar()".');

        $fiber->resume();
    }

    public static function provideInvalidNullSafe(): iterable
    {
        yield ['foo?.bar.baz', (object) ['bar' => null], 'Unable to get property "baz" of non-object "foo?.bar".'];
        yield ['foo?.bar["baz"]', (object) ['bar' => null], 'Unable to get an item of non-array "foo?.bar".'];
        yield ['foo?.bar["baz"].qux.quux', (object) ['bar' => ['baz' => null]], 'Unable to get property "qux" of non-object "foo?.bar["baz"]".'];
        yield ['foo?.[0].bar', [null], 'Unable to get property "bar" of non-object "foo?.[0]".'];
    }

    #[DataProvider('provideNullCoalescing')]
    public function testNullCoalescingEvaluateAndCompile(string $expression, mixed $foo): void
    {
        $el = $this->createEl();
        $this->assertSame('default', $el->evaluate($expression, ['foo' => $foo]));
        $compiled = $el->compile($expression, ['foo' => 'foo']);
        $this->assertSame((new ExpressionLanguage())->compile($expression, ['foo' => 'foo']), $compiled);
        $this->assertSame('default', eval("return {$compiled};"));
    }

    public function testNullCoalescingOfAnUnknownNameInsideAnOperation(): void
    {
        $el = $this->createEl();
        $this->assertSame(1, $el->evaluate('1 + bar ?? 2'));
        $this->assertSame(1, eval(\sprintf('return %s;', $el->compile('1 + bar ?? 2'))));
    }

    public static function provideNullCoalescing(): iterable
    {
        $foo = new class extends \stdClass {
            public function bar(): null
            {
                return null;
            }
        };

        yield ['bar ?? "default"', null];
        yield ['foo.bar ?? "default"', null];
        yield ['foo.bar.baz ?? "default"', (object) ['bar' => null]];
        yield ['foo.bar ?? foo.baz ?? "default"', null];
        yield ['foo[0] ?? "default"', []];
        yield ['foo["bar"] ?? "default"', ['bar' => null]];
        yield ['foo["baz"] ?? "default"', ['bar' => null]];
        yield ['foo["bar"]["baz"] ?? "default"', ['bar' => null]];
        yield ['foo["bar"].baz ?? "default"', ['bar' => null]];
        yield ['foo.bar().baz ?? "default"', $foo];
        yield ['foo.bar.baz.bam ?? "default"', (object) ['bar' => null]];
        yield ['foo?.bar?.baz?.qux ?? "default"', (object) ['bar' => null]];
        yield ['foo[123][456][789] ?? "default"', [123 => []]];
        yield ['foo.bar ?? "default"', 'foo'];
        yield ['foo.bar ?? "default"', 123];
        yield ['foo.bar.baz ?? "default"', (object) ['bar' => 'foo']];
        yield ['foo["bar"] ?? "default"', 'foo'];
        yield ['foo[0] ?? "default"', 123];
        yield ['foo[0]["bar"] ?? "default"', ['foo']];
    }

    public function testParseDoesNotReuseAnExpressionParsedWithOtherFlags(): void
    {
        $el = $this->createEl();
        $el->parse('a + 1', [], Parser::IGNORE_UNKNOWN_VARIABLES);

        $this->expectException(SyntaxError::class);
        $this->expectExceptionMessage('Variable "a" is not valid around position 1 for expression `a + 1`.');
        $el->parse('a + 1', []);
    }

    public function testParseAlreadyParsedExpressionReturnsSameObject(): void
    {
        $el = $this->createEl();
        $parsed = $el->parse('1 + 1', []);
        $this->assertSame($parsed, $el->parse($parsed, []));
    }

    public function testCommentsIgnoredAndLinted(): void
    {
        $el = $this->createEl();
        $this->assertSame(3, $el->evaluate('1 /* foo */ + 2'));
        $this->assertSame('(1 + 2)', $el->compile('1 /* foo */ + 2'));
        foreach (['1 /* comment */ + 1', '1 /* /* comment with spaces */', '1 /** extra stars **/ + 1', "/* multi\nline */ 'foo'"] as $valid) {
            $el->lint($valid, []);
        }
        foreach (['1 + no start */', '1 /* no closing', '1 /* double closing */ */'] as $invalid) {
            try {
                $el->lint($invalid, []);
                $this->fail("Expected SyntaxError for: {$invalid}");
            } catch (SyntaxError) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /**
     * @param class-string<ExceptionInterface> $class
     */
    #[DataProvider('provideFailingExpressions')]
    public function testEvaluateThrowsAnExceptionOfTheComponent(string $expression, array $values, string $class): void
    {
        $el = $this->createEl(null, [new ConstantFunctionProvider(['PHP_VERSION'])]);

        try {
            $el->evaluate($expression, $values);
            $this->fail('An exception should have been thrown.');
        } catch (ExceptionInterface $e) {
            $this->assertSame($class, $e::class);
        }
    }

    public static function provideFailingExpressions(): iterable
    {
        yield 'syntax' => ['1 +', [], SyntaxError::class];
        yield 'unknown variable' => ['foo', [], SyntaxError::class];
        yield 'invalid regexp' => ['"a" matches foo', ['foo' => 'not a regexp'], SyntaxError::class];
        yield 'property of non-object' => ['foo.bar', ['foo' => null], RuntimeException::class];
        yield 'method of non-object' => ['foo.bar()', ['foo' => null], RuntimeException::class];
        yield 'undefined method' => ['foo.bar()', ['foo' => new \stdClass()], RuntimeException::class];
        yield 'item of non-array' => ['foo["bar"]', ['foo' => null], RuntimeException::class];
        yield 'not allowed constant' => ['constant("E_ALL")', [], RuntimeException::class];
        yield 'not allowed enum case' => ['enum("E_ALL")', [], RuntimeException::class];
        yield 'not an enum case' => ['enum("PHP_VERSION")', [], TypeError::class];
        yield 'division by zero' => ['1 / 0', [], DivisionByZeroError::class];
        yield 'modulo by zero' => ['1 % 0', [], DivisionByZeroError::class];
    }

    #[DataProvider('provideDumpedExpressions')]
    public function testCompileAndDumpParityAndEvaluation(string $expression): void
    {
        $el = $this->createEl();
        $ref = new ExpressionLanguage();
        $values = ['a' => 1, 'b' => 2, 'm' => 'v', 'n' => null, 'f' => false, 'obj' => (object) ['foo' => 'bar']];
        $names = \array_keys($values);

        // 1. Exact compile() parity against Symfony
        $compiled = $el->compile($expression, $names);
        $this->assertSame($ref->compile($expression, $names), $compiled);

        // 2. Exact dump() parity (direct Engine::dump AND decoded Node::dump)
        $refDump = $ref->parse($expression, $names)->getNodes()->dump();
        $directDump = Engine::dump($expression, $names, null, 0, self::mode());
        $nodeDump = $el->parse($expression, $names)->getNodes()->dump();
        $this->assertSame($refDump, $directDump);
        $this->assertSame($refDump, $nodeDump);

        // 3. Roundtrip evaluation parity (evaluate == eval(compile) == evaluate(dump))
        $evaluated = $el->evaluate($expression, $values);
        $this->assertSame($evaluated, $el->evaluate($directDump, $values));
        \extract($values);
        $this->assertSame($evaluated, eval("return {$compiled};"));
    }

    public static function provideDumpedExpressions(): iterable
    {
        yield ['(m ?? a) ~ "s"'];
        yield ['(m ?? f) ? 1 : 2'];
        yield ['-(n ?? 3)'];
        yield ['(n ?? a) * 2 + b'];
        yield ['(n ?? obj).foo'];
        yield ['max(n ?? a, (n ?? b) * 2)'];
        yield ['n ?? a ?? b'];
        yield ['obj?.foo ?? n'];
        yield ['(null)?.foo ?? m'];
        yield ['a - (b - a) * -(a ** b ** 2)'];
        yield ['not (f or a > b) and a in [1, 2]'];
        yield ['(f ? a : b) ~ (f ?: m)'];
        yield ['{(m ~ "k"): [a, -b], "x": obj.foo}["vk"][1]'];
        yield ['"a\tb\nc\rd\ve\ff" ~ m'];
        yield ['0.30000000000000004 - 0.3'];
        yield ['1e3 === 1000'];
    }
}

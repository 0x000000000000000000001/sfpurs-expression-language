<?php

declare(strict_types=1);

namespace Sfpurs\ExpressionLanguage\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sfpurs\ExpressionLanguage\DropIn\SfpursLexer;
use Sfpurs\ExpressionLanguage\DropIn\SfpursParser;
use Sfpurs\ExpressionLanguage\Engine;
use Symfony\Component\ExpressionLanguage\Lexer;
use Symfony\Component\ExpressionLanguage\Node;
use Symfony\Component\ExpressionLanguage\Parser;
use Symfony\Component\ExpressionLanguage\SyntaxError;

/**
 * Full parity test suite mirroring Symfony 8.2's official ParserTest
 * and cross-checking AST & variable tracking against Symfony's reference Parser.
 */
final class ParserTest extends TestCase
{
    private string $mode;

    protected function setUp(): void
    {
        $this->mode = \getenv('SFPURS_MODE') ?: Engine::MODE_AUTO;
    }

    public function testParseWithInvalidName(): void
    {
        $this->expectException(SyntaxError::class);
        $this->expectExceptionMessage('Variable "foo" is not valid around position 1 for expression `foo`.');

        $lexer = new SfpursLexer($this->mode);
        $parser = new SfpursParser([], $this->mode);
        $parser->parse($lexer->tokenize('foo'));
    }

    public function testParseWithZeroInNames(): void
    {
        $this->expectException(SyntaxError::class);
        $this->expectExceptionMessage('Variable "foo" is not valid around position 1 for expression `foo`.');

        $lexer = new SfpursLexer($this->mode);
        $parser = new SfpursParser([], $this->mode);
        $parser->parse($lexer->tokenize('foo'), [0]);
    }

    public function testParseUnknownFunctionThrows(): void
    {
        $this->expectException(SyntaxError::class);
        $this->expectExceptionMessage('The function "foo" does not exist around position 1 for expression `foo()`.');

        $lexer = new SfpursLexer($this->mode);
        $parser = new SfpursParser([], $this->mode);
        $parser->parse($lexer->tokenize('foo()'));
    }

    #[DataProvider('getParseData')]
    public function testParse(Node\Node $expectedNode, string $expression, array $names = []): void
    {
        $lexer = new SfpursLexer($this->mode);
        $parser = new SfpursParser([], $this->mode);
        $actual = $parser->parse($lexer->tokenize($expression), $names);

        $this->assertEquals($expectedNode, $actual);

        $refParser = new Parser([]);
        $this->assertEquals($refParser->parse((new Lexer())->tokenize($expression), $names), $actual);
    }

    public static function getParseData(): array
    {
        $arguments = new Node\ArgumentsNode();
        $arguments->addElement(new Node\ConstantNode('arg1'));
        $arguments->addElement(new Node\ConstantNode(2));
        $arguments->addElement(new Node\ConstantNode(true));

        $arrayNode = new Node\ArrayNode();
        $arrayNode->addElement(new Node\NameNode('bar'));

        return [
            [new Node\NameNode('a'), 'a', ['a']],
            [new Node\ConstantNode('a'), '"a"'],
            [new Node\ConstantNode(3), '3'],
            [new Node\ConstantNode(false), 'false'],
            [new Node\ConstantNode(true), 'true'],
            [new Node\ConstantNode(null), 'null'],
            [new Node\UnaryNode('-', new Node\ConstantNode(3)), '-3'],
            [new Node\BinaryNode('-', new Node\ConstantNode(3), new Node\ConstantNode(3)), '3 - 3'],
            [
                new Node\BinaryNode(
                    '*',
                    new Node\BinaryNode('-', new Node\ConstantNode(3), new Node\ConstantNode(3)),
                    new Node\ConstantNode(2),
                ),
                '(3 - 3) * 2',
            ],
            [new Node\GetAttrNode(new Node\NameNode('foo'), new Node\ConstantNode('bar', true), new Node\ArgumentsNode(), Node\GetAttrNode::PROPERTY_CALL), 'foo.bar', ['foo']],
            [new Node\GetAttrNode(new Node\NameNode('foo'), new Node\ConstantNode('bar', true), new Node\ArgumentsNode(), Node\GetAttrNode::METHOD_CALL), 'foo.bar()', ['foo']],
            [new Node\GetAttrNode(new Node\NameNode('foo'), new Node\ConstantNode('not', true), new Node\ArgumentsNode(), Node\GetAttrNode::METHOD_CALL), 'foo.not()', ['foo']],
            [new Node\GetAttrNode(new Node\NameNode('foo'), new Node\ConstantNode('bar', true), $arguments, Node\GetAttrNode::METHOD_CALL), 'foo.bar("arg1", 2, true)', ['foo']],
            [new Node\GetAttrNode(new Node\NameNode('foo'), new Node\ConstantNode(3), new Node\ArgumentsNode(), Node\GetAttrNode::ARRAY_CALL), 'foo[3]', ['foo']],
            [new Node\ConditionalNode(new Node\ConstantNode(true), new Node\ConstantNode(true), new Node\ConstantNode(false)), 'true ? true : false'],
            [new Node\BinaryNode('matches', new Node\ConstantNode('foo'), new Node\ConstantNode('/foo/')), '"foo" matches "/foo/"'],
            [new Node\BinaryNode('starts with', new Node\ConstantNode('foo'), new Node\ConstantNode('f')), '"foo" starts with "f"'],
            [new Node\BinaryNode('ends with', new Node\ConstantNode('foo'), new Node\ConstantNode('f')), '"foo" ends with "f"'],
            [new Node\BinaryNode('contains', new Node\ConstantNode('foo'), new Node\ConstantNode('f')), '"foo" contains "f"'],
            [new Node\GetAttrNode(new Node\NameNode('foo'), new Node\ConstantNode('bar', true, true), new Node\ArgumentsNode(), Node\GetAttrNode::PROPERTY_CALL), 'foo?.bar', ['foo']],
            [new Node\GetAttrNode(new Node\NameNode('foo'), new Node\ConstantNode('bar', true, true), new Node\ArgumentsNode(), Node\GetAttrNode::METHOD_CALL), 'foo?.bar()', ['foo']],
            [new Node\GetAttrNode(new Node\NameNode('foo'), new Node\ConstantNode('not', true, true), new Node\ArgumentsNode(), Node\GetAttrNode::METHOD_CALL), 'foo?.not()', ['foo']],
            [new Node\GetAttrNode(new Node\NameNode('foo'), new Node\ConstantNode(0), new Node\ArgumentsNode(), Node\GetAttrNode::ARRAY_CALL, true), 'foo?.[0]', ['foo']],
            [new Node\NullCoalesceNode(new Node\GetAttrNode(new Node\NameNode('foo'), new Node\ConstantNode('bar', true), new Node\ArgumentsNode(), Node\GetAttrNode::PROPERTY_CALL), new Node\ConstantNode('default')), 'foo.bar ?? "default"', ['foo']],
            [new Node\NullCoalesceNode(new Node\GetAttrNode(new Node\NameNode('foo'), new Node\ConstantNode('bar'), new Node\ArgumentsNode(), Node\GetAttrNode::ARRAY_CALL), new Node\ConstantNode('default')), 'foo["bar"] ?? "default"', ['foo']],
            [
                self::createGetAttrNode(
                    self::createGetAttrNode(
                        self::createGetAttrNode(
                            self::createGetAttrNode(new Node\NameNode('foo'), 'bar', Node\GetAttrNode::METHOD_CALL),
                            'foo',
                            Node\GetAttrNode::METHOD_CALL,
                        ),
                        'baz',
                        Node\GetAttrNode::PROPERTY_CALL,
                    ),
                    '3',
                    Node\GetAttrNode::ARRAY_CALL,
                ),
                'foo.bar().foo().baz[3]',
                ['foo'],
            ],
            [new Node\NameNode('foo'), 'bar', ['foo' => 'bar']],
            [
                new Node\BinaryNode(
                    'in',
                    new Node\GetAttrNode(new Node\NameNode('foo'), new Node\ConstantNode('not', true), new Node\ArgumentsNode(), Node\GetAttrNode::PROPERTY_CALL),
                    $arrayNode,
                ),
                'foo.not in [bar]',
                ['foo', 'bar'],
            ],
            [
                new Node\BinaryNode(
                    'or',
                    new Node\UnaryNode('not', new Node\NameNode('foo')),
                    new Node\GetAttrNode(new Node\NameNode('foo'), new Node\ConstantNode('not', true), new Node\ArgumentsNode(), Node\GetAttrNode::PROPERTY_CALL),
                ),
                'not foo or foo.not',
                ['foo'],
            ],
            [new Node\BinaryNode('xor', new Node\NameNode('foo'), new Node\NameNode('bar')), 'foo xor bar', ['foo', 'bar']],
            [new Node\BinaryNode('..', new Node\ConstantNode(0), new Node\ConstantNode(3)), '0..3'],
            [new Node\BinaryNode('+', new Node\ConstantNode(0), new Node\ConstantNode(0.1)), '0+.1'],
        ];
    }

    private static function createGetAttrNode(Node\Node $node, string $item, int $type): Node\GetAttrNode
    {
        return new Node\GetAttrNode($node, new Node\ConstantNode($item, Node\GetAttrNode::ARRAY_CALL !== $type), new Node\ArgumentsNode(), $type);
    }

    #[DataProvider('getInvalidPostfixData')]
    public function testParseWithInvalidPostfixData(string $expr, array $names = []): void
    {
        $this->expectException(SyntaxError::class);
        $lexer = new SfpursLexer($this->mode);
        $parser = new SfpursParser([], $this->mode);
        $parser->parse($lexer->tokenize($expr), $names);
    }

    public static function getInvalidPostfixData(): array
    {
        return [
            ['foo."#"', ['foo']],
            ['foo."bar"', ['foo']],
            ['foo.**', ['foo']],
            ['foo.123', ['foo']],
            ['foo.[0]', ['foo']],
            ['foo?.[]', ['foo']],
        ];
    }

    public function testNameProposal(): void
    {
        $this->expectException(SyntaxError::class);
        $this->expectExceptionMessage('Did you mean "baz"?');

        $lexer = new SfpursLexer($this->mode);
        $parser = new SfpursParser([], $this->mode);
        $parser->parse($lexer->tokenize('foo > bar'), ['foo', 'baz']);
    }

    public function testGetVariablesTracksCursorsAndNullCoalescedNames(): void
    {
        $lexer = new SfpursLexer($this->mode);
        $parser = new SfpursParser([], $this->mode);
        $parser->parse($lexer->tokenize('a ?? b + a'), ['a', 'b']);

        $this->assertSame(['a' => 10, 'b' => 6], $parser->getVariables());
    }

    #[DataProvider('getLintData')]
    public function testLint(string $expression, array $names, int $checks = 0, ?string $exception = null): void
    {
        if (null !== $exception) {
            $this->expectException(SyntaxError::class);
            $this->expectExceptionMessage($exception);
        }

        $lexer = new SfpursLexer($this->mode);
        $parser = new SfpursParser([], $this->mode);
        $parser->lint($lexer->tokenize($expression), $names, $checks);

        $this->expectNotToPerformAssertions();
    }

    public static function getLintData(): array
    {
        return [
            'valid expression' => ['foo["some_key"].callFunction(a ? b)', ['foo', 'a', 'b']],
            'valid expression with null safety' => ['foo["some_key"]?.callFunction(a ? b)', ['foo', 'a', 'b']],
            'allow unknown names' => ['foo.bar', [], Parser::IGNORE_UNKNOWN_VARIABLES],
            'allow unknown functions' => ['foo()', [], Parser::IGNORE_UNKNOWN_FUNCTIONS],
            'allow unknown functions and names' => ['foo(bar)', [], Parser::IGNORE_UNKNOWN_FUNCTIONS | Parser::IGNORE_UNKNOWN_VARIABLES],
            'array with trailing comma' => ['[value1, value2, value3,]', ['value1', 'value2', 'value3']],
            'hashmap with trailing comma' => ['{val1: value1, val2: value2, val3: value3,}', ['value1', 'value2', 'value3']],
            'disallow unknown names by default' => ['foo.bar', [], 0, 'Variable "foo" is not valid around position 1 for expression `foo.bar'],
            'disallow unknown functions by default' => ['foo()', [], 0, 'The function "foo" does not exist around position 1 for expression `foo()'],
            'operator collisions' => ['foo.not in [bar]', ['foo', 'bar']],
            'incorrect expression ending' => ['foo["a"] foo["b"]', ['foo'], 0, 'Unexpected token "name" of value "foo" around position 10 for expression `foo["a"] foo["b"]`.'],
            'incorrect operator' => ['foo["some_key"] // 2', ['foo'], 0, 'Unexpected token "operator" of value "/" around position 18 for expression `foo["some_key"] // 2`.'],
            'incorrect array' => ['[value1, value2 value3]', ['value1', 'value2', 'value3'], 0, 'An array element must be followed by a comma. Unexpected token "name" of value "value3" ("punctuation" expected with value ",") around position 17 for expression `[value1, value2 value3]`.'],
            'incorrect array element' => ['foo["some_key")', ['foo'], 0, 'Unclosed "[" around position 3 for expression `foo["some_key")`.'],
            'incorrect hash key' => ['{+: value1}', ['value1'], 0, 'A hash key must be a quoted string, a number, a name, or an expression enclosed in parentheses (unexpected token "operator" of value "+" around position 2 for expression `{+: value1}`.'],
            'missed array key' => ['foo[]', ['foo'], 0, 'Unexpected token "punctuation" of value "]" around position 5 for expression `foo[]`.'],
            'missed closing bracket in sub expression' => ['foo[(bar ? bar : "default"]', ['foo', 'bar'], 0, 'Unclosed "(" around position 4 for expression `foo[(bar ? bar : "default"]`.'],
            'incorrect hash following' => ['{key: foo key2: bar}', ['foo', 'bar'], 0, 'A hash value must be followed by a comma. Unexpected token "name" of value "key2" ("punctuation" expected with value ",") around position 11 for expression `{key: foo key2: bar}`.'],
            'incorrect hash assign' => ['{key => foo}', ['foo'], 0, 'Unexpected character "=" around position 5 for expression `{key => foo}`.'],
            'incorrect array as hash using' => ['[foo: foo]', ['foo'], 0, 'An array element must be followed by a comma. Unexpected token "punctuation" of value ":" ("punctuation" expected with value ",") around position 5 for expression `[foo: foo]`.'],
        ];
    }

    #[DataProvider('getDeeplyNestedExpressions')]
    public function testDeeplyNestedExpressionIsRejected(string $expression): void
    {
        $this->expectException(SyntaxError::class);
        $this->expectExceptionMessage('Expression is nested too deeply, the maximum nesting level is 256');

        $lexer = new SfpursLexer($this->mode);
        (new SfpursParser([], $this->mode))->lint($lexer->tokenize($expression), [], Parser::IGNORE_UNKNOWN_VARIABLES);
    }

    public static function getDeeplyNestedExpressions(): iterable
    {
        yield 'unary operators' => [\str_repeat('!', 300).'1'];
        yield 'signs' => [\str_repeat('-', 300).'1'];
        yield 'parentheses' => [\str_repeat('(', 300).'1'.\str_repeat(')', 300)];
        yield 'arrays' => [\str_repeat('[', 300).'1'.\str_repeat(']', 300)];
        yield 'hashes' => [\str_repeat('{a:', 300).'1'.\str_repeat('}', 300)];
        yield 'binary operators' => [\str_repeat('1+', 300).'1'];
        yield 'properties' => ['a'.\str_repeat('.b', 300)];
        yield 'array accesses' => ['a'.\str_repeat('[0]', 300)];
        yield 'ternaries' => [\str_repeat('1?', 300).'1'.\str_repeat(':1', 300)];
        yield 'short ternaries' => [\str_repeat('(', 300).'1'.\str_repeat(' ?: 1)', 300)];
        yield 'binary operators in nested parentheses' => [\str_repeat('(', 20).'1'.\str_repeat(\str_repeat(' + 1', 20).')', 20)];
        yield 'properties in nested parentheses' => [\str_repeat('(', 20).'a'.\str_repeat(\str_repeat('.b', 20).')', 20)];
    }

    public function testDeepButReasonableExpressionIsAccepted(): void
    {
        $lexer = new SfpursLexer($this->mode);
        (new SfpursParser([], $this->mode))->lint($lexer->tokenize(\str_repeat('(', 100).'a'.\str_repeat(' + 1)', 100)), ['a']);
        $this->expectNotToPerformAssertions();
    }

    public function testNestedShortTernariesAreAccepted(): void
    {
        $lexer = new SfpursLexer($this->mode);
        (new SfpursParser([], $this->mode))->lint($lexer->tokenize(\str_repeat('(', 100).'a'.\str_repeat(' ?: a)', 100)), ['a']);
        $this->expectNotToPerformAssertions();
    }

    public function testChainedTernariesWithBinaryConditionsAreAccepted(): void
    {
        $lexer = new SfpursLexer($this->mode);
        (new SfpursParser([], $this->mode))->lint($lexer->tokenize(\str_repeat('a and a and a ? 1 : ', 64).'0'), ['a']);
        $this->expectNotToPerformAssertions();
    }
}

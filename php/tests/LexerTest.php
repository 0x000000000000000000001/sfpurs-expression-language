<?php

declare(strict_types=1);

namespace Sfpurs\ExpressionLanguage\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sfpurs\ExpressionLanguage\DropIn\SfpursLexer;
use Sfpurs\ExpressionLanguage\Engine;
use Symfony\Component\ExpressionLanguage\Lexer;
use Symfony\Component\ExpressionLanguage\SyntaxError;
use Symfony\Component\ExpressionLanguage\Token;
use Symfony\Component\ExpressionLanguage\TokenStream;

/**
 * Full parity test suite mirroring Symfony 8.2's official LexerTest
 * and cross-checking directly against Symfony\Component\ExpressionLanguage\Lexer.
 */
final class LexerTest extends TestCase
{
    private SfpursLexer $lexer;
    private Lexer $referenceLexer;

    protected function setUp(): void
    {
        $mode = \getenv('SFPURS_MODE') ?: Engine::MODE_AUTO;
        $this->lexer = new SfpursLexer($mode);
        $this->referenceLexer = new Lexer();
    }

    /**
     * @param list<Token> $tokens
     */
    #[DataProvider('getTokenizeData')]
    public function testTokenize(array $tokens, string $expression): void
    {
        $tokens[] = new Token(Token::EOF_TYPE, null, \strlen($expression) + 1);
        $expected = new TokenStream($tokens, $expression);

        $actual = $this->lexer->tokenize($expression);
        $this->assertEquals($expected, $actual);
        $this->assertEquals($this->referenceLexer->tokenize($expression), $actual);
    }

    public function testTokenizeMultilineComment(): void
    {
        $expression = <<<'EXPRESSION'
            /**
             * This is 2^16, even if we could have
             * used the hexadecimal representation 0x10000. Just a
             * matter of taste! 🙂
             */
            65536 and
            /*
             This time, only one star to start the comment and that's it.
             It is valid too!
             */
            65535 /* this is 2^16 - 1 */
            EXPRESSION;

        $tokens = [
            new Token('number', 65536, 128),
            new Token('operator', 'and', 134),
            new Token('number', 65535, 225),
            new Token('end of expression', null, \strlen($expression) + 1),
        ];

        $actual = $this->lexer->tokenize($expression);
        $this->assertEquals(new TokenStream($tokens, \str_replace("\n", ' ', $expression)), $actual);
        $this->assertEquals($this->referenceLexer->tokenize($expression), $actual);
    }

    public function testTokenizeThrowsErrorWithMessage(): void
    {
        $this->expectException(SyntaxError::class);
        $this->expectExceptionMessage('Unexpected character "\'" around position 33 for expression `service(faulty.expression.example\').dummyMethod()`.');
        $this->lexer->tokenize("service(faulty.expression.example').dummyMethod()");
    }

    public function testTokenizeThrowsErrorOnUnclosedBrace(): void
    {
        $this->expectException(SyntaxError::class);
        $this->expectExceptionMessage('Unclosed "(" around position 7 for expression `service(unclosed.expression.dummyMethod()`.');
        $this->lexer->tokenize('service(unclosed.expression.dummyMethod()');
    }

    #[DataProvider('getUnclosedComments')]
    public function testTokenizeThrowsErrorOnUnclosedComment(string $expression, int $position): void
    {
        $this->expectException(SyntaxError::class);
        $this->expectExceptionMessage(\sprintf('Unclosed comment around position %d for expression `', $position));
        $this->lexer->tokenize($expression);
    }

    public static function getUnclosedComments(): iterable
    {
        yield ['1 /* 2 * 3', 2];
        yield ['1 /* 2 */ + 3 /* 4', 14];
        yield [\str_repeat('/* ', 10000), 0];
    }

    public function testTokenizeOnNotOpenedBracket(): void
    {
        $this->expectException(SyntaxError::class);
        $this->expectExceptionMessage('Unexpected ")" around position 7 for expression `service)not.opened.expression.dummyMethod()`.');
        $this->lexer->tokenize('service)not.opened.expression.dummyMethod()');
    }

    public function testTokenizeUnterminatedStringIsLinear(): void
    {
        $expression = '"'.\str_repeat('\\a', 30).'\\';

        $start = \microtime(true);
        try {
            $this->lexer->tokenize($expression);
            $this->fail('Expected a SyntaxError for the unterminated string.');
        } catch (SyntaxError) {
            // expected
        }
        $elapsed = \microtime(true) - $start;

        $this->assertLessThan(0.5, $elapsed, \sprintf('Tokenizing an unterminated string took %.3fs.', $elapsed));
    }

    public static function getTokenizeData(): array
    {
        return [
            [[new Token('name', 'a', 3)], '  a  '],
            [[new Token('name', 'a', 1)], 'a'],
            [[new Token('string', 'foo', 1)], '"foo"'],
            [[new Token('string', 'foo"bar\\baz', 1)], '"foo\"bar\\\\baz"'],
            [[new Token('number', 3, 1)], '3'],
            [[new Token('operator', '+', 1)], '+'],
            [[new Token('punctuation', '.', 1)], '.'],
            [
                [
                    new Token('punctuation', '(', 1),
                    new Token('number', 3, 2),
                    new Token('operator', '+', 4),
                    new Token('number', 5, 6),
                    new Token('punctuation', ')', 7),
                    new Token('operator', '~', 9),
                    new Token('name', 'foo', 11),
                    new Token('punctuation', '(', 14),
                    new Token('string', 'bar', 15),
                    new Token('punctuation', ')', 20),
                    new Token('punctuation', '.', 21),
                    new Token('name', 'baz', 22),
                    new Token('punctuation', '[', 25),
                    new Token('number', 4, 26),
                    new Token('punctuation', ']', 27),
                    new Token('operator', '-', 29),
                    new Token('number', 1990, 31),
                    new Token('operator', '+', 39),
                    new Token('operator', '~', 41),
                    new Token('name', 'qux', 42),
                ],
                '(3 + 5) ~ foo("bar").baz[4] - 1.99E+3 + ~qux',
            ],
            [[new Token('operator', '..', 1)], '..'],
            [
                [
                    new Token('number', 23, 1),
                    new Token('operator', '..', 3),
                    new Token('number', 26, 5),
                ],
                '23..26',
            ],
            [[new Token('string', '#foo', 1)], "'#foo'"],
            [[new Token('string', '#foo', 1)], '"#foo"'],
            [
                [
                    new Token('name', 'foo', 1),
                    new Token('punctuation', '.', 4),
                    new Token('name', 'not', 5),
                    new Token('operator', 'in', 9),
                    new Token('punctuation', '[', 12),
                    new Token('name', 'bar', 13),
                    new Token('punctuation', ']', 16),
                ],
                'foo.not in [bar]',
            ],
            [[new Token('number', 0.787, 1)], '0.787'],
            [[new Token('number', 0.1234, 1)], '.1234'],
            [[new Token('number', 188165.1178, 1)], '188_165.1_178'],
            [
                [
                    new Token('operator', '-', 1),
                    new Token('number', 7189000000.0, 2),
                ],
                '-.7_189e+10',
            ],
            [[new Token('number', 65536, 1)], '65536 /* this is 2^16 */'],
            [
                [
                    new Token('number', 2, 1),
                    new Token('operator', '*', 21),
                    new Token('number', 4, 23),
                ],
                '2 /* /* comment1 */ * 4',
            ],
            [
                [
                    new Token('string', '/* this is', 1),
                    new Token('operator', '~', 14),
                    new Token('string', 'not a comment */', 16),
                ],
                '"/* this is" ~ "not a comment */"',
            ],
            [[new Token('string', '/* this is not a comment */', 1)], '"/* this is not a comment */"'],
            [
                [
                    new Token('name', 'foo', 1),
                    new Token('operator', 'xor', 5),
                    new Token('name', 'bar', 9),
                ],
                'foo xor bar',
            ],
        ];
    }
}

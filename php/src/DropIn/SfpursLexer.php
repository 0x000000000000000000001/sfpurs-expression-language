<?php

declare(strict_types=1);

namespace Sfpurs\ExpressionLanguage\DropIn;

use Sfpurs\ExpressionLanguage\Engine;
use Sfpurs\ExpressionLanguage\WireDecoder;
use Symfony\Component\ExpressionLanguage\Lexer;
use Symfony\Component\ExpressionLanguage\TokenStream;

final class SfpursLexer extends Lexer
{
    public function __construct(
        private readonly string $mode = Engine::MODE_AUTO,
    ) {
    }

    public function tokenize(string $expression): TokenStream
    {
        return WireDecoder::decodeTokenStream(Engine::tokenizeRaw($expression, $this->mode));
    }
}

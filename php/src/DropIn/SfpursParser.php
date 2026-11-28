<?php

declare(strict_types=1);

namespace Sfpurs\ExpressionLanguage\DropIn;

use Sfpurs\ExpressionLanguage\Engine;
use Sfpurs\ExpressionLanguage\WireDecoder;
use Symfony\Component\ExpressionLanguage\Node;
use Symfony\Component\ExpressionLanguage\Parser;
use Symfony\Component\ExpressionLanguage\TokenStream;

final class SfpursParser extends Parser
{
    /** @var array<string, int|null> */
    private array $lastVariables = [];

    /** @var list<string> */
    private array $functionNames;

    /**
     * @param array<string, array<string, mixed>> $sfFunctions
     */
    public function __construct(
        private readonly array $sfFunctions,
        private readonly string $mode = Engine::MODE_AUTO,
    ) {
        parent::__construct($sfFunctions);
        $this->functionNames = \array_keys($sfFunctions);
    }

    public function parse(TokenStream $stream, array $names = [], int $flags = 0): Node\Node
    {
        $decoded = WireDecoder::decodeAst(
            Engine::parseAstRaw($stream->getExpression(), $names, $this->functionNames, $flags, $this->mode)
        );
        $this->lastVariables = $decoded['variables'];
        $this->emitFunctionDeprecations($decoded['functions']);

        return $decoded['node'];
    }

    public function lint(TokenStream $stream, array $names = [], int $flags = 0): void
    {
        $expr = $stream->getExpression();
        if ($this->hasDeprecatedFunctions()) {
            $decoded = WireDecoder::decodeAst(
                Engine::parseAstRaw($expr, $names, $this->functionNames, $flags, $this->mode)
            );
            $this->emitFunctionDeprecations($decoded['functions']);

            return;
        }

        Engine::lint($expr, $names, $this->functionNames, $flags, $this->mode);
    }

    /**
     * @return array<string, int|null>
     */
    public function getVariables(): array
    {
        return $this->lastVariables;
    }

    private function hasDeprecatedFunctions(): bool
    {
        foreach ($this->sfFunctions as $meta) {
            if (isset($meta['deprecation'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $calledFunctions
     */
    private function emitFunctionDeprecations(array $calledFunctions): void
    {
        foreach ($calledFunctions as $name) {
            if (isset($this->sfFunctions[$name]['deprecation'])) {
                \trigger_deprecation(...$this->sfFunctions[$name]['deprecation']);
            }
        }
    }
}

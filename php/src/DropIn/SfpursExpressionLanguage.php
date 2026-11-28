<?php

declare(strict_types=1);

namespace Sfpurs\ExpressionLanguage\DropIn;

use Psr\Cache\CacheItemPoolInterface;
use Sfpurs\ExpressionLanguage\Engine;
use Sfpurs\ExpressionLanguage\WireDecoder;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\ExpressionLanguage\Exception\LogicException;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\ExpressionLanguage\ExpressionLanguage;
use Symfony\Component\ExpressionLanguage\ParsedExpression;
use Symfony\Component\ExpressionLanguage\Parser;

/**
 * Drop-in replacement for Symfony's ExpressionLanguage powered by a single
 * PureScript core compiled to two targets:
 *
 *  - Native FrankenPHP Go extension (gopurs), selected automatically when loaded
 *  - Pure PHP 8.4+ fallback (phpurs), used transparently otherwise
 */
class SfpursExpressionLanguage extends ExpressionLanguage
{
    private const MAX_PARSED_EXPRESSIONS = 1024;

    private CacheItemPoolInterface $cachePool;
    private bool $hasExternalCache;
    private bool $registeringDefaults = false;
    private bool $hasCustomFunctions = false;
    private bool $locked = false;

    /** @var array<string, ParsedExpression> */
    private array $parsedCache = [];

    /**
     * @param iterable<\Symfony\Component\ExpressionLanguage\ExpressionFunctionProviderInterface> $providers
     */
    public function __construct(
        ?CacheItemPoolInterface $cache = null,
        iterable $providers = [],
        private readonly string $mode = Engine::MODE_AUTO,
    ) {
        $this->hasExternalCache = null !== $cache;
        $this->cachePool = $cache ?? new ArrayAdapter();
        parent::__construct($this->cachePool, $providers);
    }

    protected function registerFunctions(): void
    {
        $this->registeringDefaults = true;
        try {
            parent::registerFunctions();
        } finally {
            $this->registeringDefaults = false;
        }
    }

    public function register(string $name, callable $compiler, callable $evaluator): void
    {
        if ($this->locked) {
            throw new LogicException('Registering functions after calling evaluate(), compile() or parse() is not supported.');
        }

        parent::register($name, $compiler, $evaluator);

        if (!$this->registeringDefaults) {
            $this->hasCustomFunctions = true;
        }
    }

    public function compile(Expression|string $expression, array $names = []): string
    {
        $this->locked = true;

        if (
            !$this->hasExternalCache
            && !$this->hasCustomFunctions
            && !$expression instanceof ParsedExpression
            && !$this->mayInvokeDeprecatedFunction((string) $expression)
        ) {
            return Engine::compile((string) $expression, $names, null, 0, $this->mode);
        }

        return parent::compile($expression, $names);
    }

    /**
     * @param int-mask-of<Parser::IGNORE_*> $flags
     */
    public function lint(Expression|string $expression, array $names, int $flags = 0): void
    {
        if ($expression instanceof ParsedExpression) {
            return;
        }

        $expr = (string) $expression;
        $funcs = $this->hasCustomFunctions ? \array_keys($this->functions) : null;

        if ($this->mayInvokeDeprecatedFunction($expr)) {
            $decoded = WireDecoder::decodeAst(Engine::parseAstRaw($expr, $names, $funcs, $flags, $this->mode));
            $this->emitFunctionDeprecations($decoded['functions']);

            return;
        }

        Engine::lint($expr, $names, $funcs, $flags, $this->mode);
    }

    /**
     * @param int-mask-of<Parser::IGNORE_*> $flags
     */
    public function parse(Expression|string $expression, array $names, int $flags = 0): ParsedExpression
    {
        $this->locked = true;

        if ($expression instanceof ParsedExpression) {
            return $expression;
        }

        \asort($names);
        $cacheKeyItems = [];
        foreach ($names as $nameKey => $name) {
            $cacheKeyItems[] = \is_int($nameKey) ? $name : $nameKey.':'.$name;
        }

        $expr = (string) $expression;
        $key = $expr.'//'.\implode('|', $cacheKeyItems).($flags ? '//'.$flags : '');

        if (isset($this->parsedCache[$key])) {
            // Move entry to the end so the least recently used expression is evicted first.
            $parsedExpression = $this->parsedCache[$key];
            unset($this->parsedCache[$key]);

            return $this->parsedCache[$key] = $parsedExpression;
        }

        $cacheItem = $this->cachePool->getItem(\rawurlencode($key));

        if (null === $parsedExpression = $cacheItem->get()) {
            $funcs = $this->hasCustomFunctions ? \array_keys($this->functions) : null;
            $decoded = WireDecoder::decodeAst(Engine::parseAstRaw($expr, $names, $funcs, $flags, $this->mode));
            $this->emitFunctionDeprecations($decoded['functions']);

            $parsedExpression = new ParsedExpression($expr, $decoded['node']);
            $cacheItem->set($parsedExpression);
            $this->cachePool->save($cacheItem);
        }

        if (\count($this->parsedCache) >= self::MAX_PARSED_EXPRESSIONS) {
            unset($this->parsedCache[\array_key_first($this->parsedCache)]);
        }

        return $this->parsedCache[$key] = $parsedExpression;
    }

    private function mayInvokeDeprecatedFunction(string $expression): bool
    {
        foreach ($this->functions as $name => $meta) {
            if (isset($meta['deprecation']) && \str_contains($expression, $name)) {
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
            if (isset($this->functions[$name]['deprecation'])) {
                \trigger_deprecation(...$this->functions[$name]['deprecation']);
            }
        }
    }
}

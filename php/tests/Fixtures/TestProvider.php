<?php

declare(strict_types=1);

namespace Sfpurs\ExpressionLanguage\Tests\Fixtures;

use Symfony\Component\ExpressionLanguage\ExpressionFunction;
use Symfony\Component\ExpressionLanguage\ExpressionFunctionProviderInterface;

function fn_namespaced(): bool
{
    return true;
}

final class TestProvider implements ExpressionFunctionProviderInterface
{
    public function getFunctions(): array
    {
        return [
            new ExpressionFunction('identity', static fn ($input) => $input, static fn ($arguments, $input) => $input),
            ExpressionFunction::fromPhp('strtoupper'),
            ExpressionFunction::fromPhp('strtolower'),
            ExpressionFunction::fromPhp('Sfpurs\ExpressionLanguage\Tests\Fixtures\fn_namespaced', 'fn_namespaced'),
        ];
    }
}

<?php

declare(strict_types=1);

require_once \dirname(__DIR__, 3).'/vendor/autoload.php';

use Sfpurs\ExpressionLanguage\DropIn\SfpursExpressionLanguage;
use Sfpurs\ExpressionLanguage\Engine;
use Symfony\Component\ExpressionLanguage\SyntaxError;

$el = new SfpursExpressionLanguage();
$engine = Engine::resolveMode();

$handler = static function () use ($el, $engine): void {
    \header('Content-Type: application/json; charset=utf-8');

    $expr = (string) ($_GET['expr'] ?? 'user?.tier in ["gold", "platinum"] and cart.total >= 100');
    $namesParam = (string) ($_GET['names'] ?? 'user,cart');
    $names = '' === $namesParam ? [] : \array_map('trim', \explode(',', $namesParam));

    $t0 = \hrtime(true);
    try {
        $compiled = $el->compile($expr, $names);
        $elapsedUs = (\hrtime(true) - $t0) / 1e3;

        echo \json_encode([
            'engine' => $engine,
            'expression' => $expr,
            'names' => $names,
            'compiled' => $compiled,
            'duration_us' => \round($elapsedUs, 2),
        ], \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES)."\n";
    } catch (SyntaxError $e) {
        \http_response_code(400);
        echo \json_encode([
            'engine' => $engine,
            'error' => $e->getMessage(),
        ], \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES)."\n";
    }
};

// Support both FrankenPHP worker mode and standard PHP-FPM / built-in server.
if (\function_exists('frankenphp_handle_request')) {
    while (\frankenphp_handle_request($handler)) {
        \gc_collect_cycles();
    }
} else {
    $handler();
}

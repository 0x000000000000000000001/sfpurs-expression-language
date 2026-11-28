<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use Sfpurs\ExpressionLanguage\Engine;
use Symfony\Component\ExpressionLanguage\Compiler;
use Symfony\Component\ExpressionLanguage\ExpressionFunction;
use Symfony\Component\ExpressionLanguage\Lexer;
use Symfony\Component\ExpressionLanguage\Parser;

$mode = $argv[1] ?? 'all'; // all | symfony | phpurs | frankenphp
$iterations = (int) ($argv[2] ?? 2000);

$workloads = [
    'security' => [
        'expr' => 'is_granted("ROLE_ADMIN") or (user.isActive() and user.getOrganization().id === resource.ownerId and not resource.isArchived)',
        'names' => ['user', 'resource'],
        'funcs' => ['is_granted' => 'is_granted'],
    ],
    'routing' => [
        'expr' => 'request.headers.get("X-Api-Version") in ["v2", "v3"] and request.getPathInfo() matches "#^/api/v[23]/[a-z0-9-]+$#" and (request.isSecure() or env == "dev")',
        'names' => ['request', 'env'],
        'funcs' => [],
    ],
    'pricing' => [
        'expr' => '(cart.total >= 100 and user?.tier in ["gold", "platinum"]) ? (cart.total * 0.85 - (coupon?.discount ?? 0)) : (cart.total + (shipping?.fee ?? 9.99))',
        'names' => ['cart', 'user', 'coupon', 'shipping'],
        'funcs' => [],
    ],
    'complex' => [
        'expr' => '{sum: (a + b) * (c - d) + 2 ** 3 ** 2, items: [1, 2, 3, 4, 5], ok: (x ?? y ?? "fallback") starts with "fa" and not (z in [10, 20, 30])}',
        'names' => ['a', 'b', 'c', 'd', 'x', 'y', 'z'],
        'funcs' => [],
    ],
];

$sfFunctions = [
    'is_granted' => [
        'compiler' => static fn (string $role): string => "\\is_granted({$role})",
        'evaluator' => static fn (array $v, string $role): bool => true,
    ],
];

$sfLexer = new Lexer();
$sfParser = new Parser($sfFunctions);
$sfCompiler = new Compiler($sfFunctions);

function bench(string $label, int $iters, callable $fn): float
{
    // Warmup (important for Zend JIT!)
    for ($i = 0; $i < 200; ++$i) {
        $fn();
    }
    $best = \INF;
    for ($run = 0; $run < 5; ++$run) {
        $t0 = \hrtime(true);
        for ($i = 0; $i < $iters; ++$i) {
            $fn();
        }
        $dt = (\hrtime(true) - $t0) / 1e3 / $iters; // microseconds per op
        if ($dt < $best) {
            $best = $dt;
        }
    }
    return $best;
}

$modes = match ($mode) {
    'all' => \array_values(\array_filter([
        'symfony',
        'phpurs',
        Engine::hasFrankenPhpExtension() ? 'frankenphp' : null,
    ])),
    default => [$mode],
};

// Verify exact output equivalence first!
foreach ($workloads as $wName => $w) {
    $expected = $sfCompiler->reset()->compile($sfParser->parse($sfLexer->tokenize($w['expr']), $w['names']))->getSource();
    foreach ($modes as $m) {
        if ($m === 'symfony') {
            continue;
        }
        $actual = Engine::compile($w['expr'], $w['names'], $w['funcs'] ?: [], 0, $m);
        if ($actual !== $expected) {
            \fwrite(\STDERR, "MISMATCH ({$m}/{$wName}):\n  expected: {$expected}\n  actual:   {$actual}\n");
            exit(1);
        }
    }
}

echo "PHP " . \PHP_VERSION . " | SAPI=" . \PHP_SAPI . " | JIT=" . (\function_exists('opcache_get_status') ? ((\opcache_get_status(false)['jit']['enabled'] ?? false) ? 'ON' : 'OFF') : 'N/A') . " | iters={$iterations}\n";
echo \str_repeat('-', 90) . "\n";
echo \sprintf("%-22s | %14s | %14s | %14s\n", 'Benchmark (μs/op)', 'Symfony PHP', 'phpurs (PHP)', 'FrankenPHP Go');
echo \str_repeat('-', 90) . "\n";

$totals = ['symfony' => 0.0, 'phpurs' => 0.0, 'frankenphp' => 0.0];

foreach (['compile', 'lint'] as $op) {
    foreach ($workloads as $wName => $w) {
        $row = [];
        foreach ($modes as $m) {
            if ($m === 'symfony') {
                if ($op === 'compile') {
                    $row[$m] = bench("sf-{$op}-{$wName}", $iterations, static function () use ($sfLexer, $sfParser, $sfCompiler, $w): string {
                        return $sfCompiler->reset()->compile($sfParser->parse($sfLexer->tokenize($w['expr']), $w['names']))->getSource();
                    });
                } else {
                    $row[$m] = bench("sf-{$op}-{$wName}", $iterations, static function () use ($sfLexer, $sfParser, $w): void {
                        $sfParser->lint($sfLexer->tokenize($w['expr']), $w['names']);
                    });
                }
            } else {
                $funcs = $w['funcs'] ?: [];
                if ($op === 'compile') {
                    $row[$m] = bench("{$m}-{$op}-{$wName}", $iterations, static fn () => Engine::compile($w['expr'], $w['names'], $funcs, 0, $m));
                } else {
                    $row[$m] = bench("{$m}-{$op}-{$wName}", $iterations, static fn () => Engine::lint($w['expr'], $w['names'], $funcs, 0, $m));
                }
            }
            $totals[$m] += $row[$m];
        }
        $fmt = static fn (?float $v): string => $v === null ? '—' : \sprintf('%10.2f μs', $v);
        echo \sprintf(
            "%-22s | %14s | %14s | %14s\n",
            "{$op}/{$wName}",
            $fmt($row['symfony'] ?? null),
            $fmt($row['phpurs'] ?? null),
            $fmt($row['frankenphp'] ?? null),
        );
    }
}

echo \str_repeat('-', 90) . "\n";
$fmtTot = static fn (string $k) => \in_array($k, $modes, true) ? \sprintf('%10.2f μs', $totals[$k]) : '—';
echo \sprintf("%-22s | %14s | %14s | %14s\n", 'TOTAL (8 ops)', $fmtTot('symfony'), $fmtTot('phpurs'), $fmtTot('frankenphp'));
if (\in_array('symfony', $modes, true)) {
    foreach (['phpurs', 'frankenphp'] as $m) {
        if (\in_array($m, $modes, true) && $totals[$m] > 0) {
            echo \sprintf("Speedup %s vs Symfony PHP: %.2fx (%.2fx ratio)\n", $m, $totals['symfony'] / $totals[$m], $totals[$m] / $totals['symfony']);
        }
    }
}

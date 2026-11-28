<?php

declare(strict_types=1);

namespace Sfpurs\ExpressionLanguage;

use Symfony\Component\ExpressionLanguage\SyntaxError;

/**
 * Dual-target runtime bridge: dispatches to either the FrankenPHP Go extension (compiled via gopurs)
 * or the pure PHP backend (compiled via phpurs) from the exact same PureScript source.
 */
final class Engine
{
    public const MODE_AUTO = 'auto';
    public const MODE_PHPURS = 'phpurs';
    public const MODE_FRANKENPHP = 'frankenphp';

    private static bool $phpursLoaded = false;

    public static function hasFrankenPhpExtension(): bool
    {
        return \function_exists('sfpurs_el_compile');
    }

    public static function loadPhpurs(?string $bundlePath = null): void
    {
        if (self::$phpursLoaded) {
            return;
        }
        $path = $bundlePath ?? \dirname(__DIR__, 2) . '/targets/php/output/Sfpurs.ExpressionLanguage.Api/index.php';
        require_once $path;
        // phpurs emits top-level `$ffi_* = ...` vars expecting global scope; promote them when loaded inside a method.
        foreach (\get_defined_vars() as $__k => $__v) {
            if (\str_starts_with($__k, 'ffi_')) {
                $GLOBALS[$__k] = $__v;
            }
        }
        self::$phpursLoaded = true;
    }

    public static function resolveMode(string $mode = self::MODE_AUTO): string
    {
        if ($mode === self::MODE_FRANKENPHP) {
            if (!self::hasFrankenPhpExtension()) {
                throw new \RuntimeException('FrankenPHP sfpurs Go extension is not loaded.');
            }
            return self::MODE_FRANKENPHP;
        }
        if ($mode === self::MODE_AUTO && self::hasFrankenPhpExtension()) {
            return self::MODE_FRANKENPHP;
        }
        self::loadPhpurs();
        return self::MODE_PHPURS;
    }

    /**
     * Encode Symfony $names array (['a', 'B' => 'b']) into PureScript wire format.
     */
    public static function encodeNames(array $names): string
    {
        if (!$names) {
            return '';
        }
        $parts = [];
        foreach ($names as $k => $v) {
            if (!\is_string($v)) {
                continue;
            }
            $parts[] = \is_int($k) ? $v : ($k . '=' . $v);
        }
        return \implode("\n", $parts);
    }

    /**
     * Encode function list (null = Symfony defaults, [] = none, or map/list of names).
     */
    public static function encodeFunctions(?array $functions): string
    {
        if ($functions === null) {
            return '';
        }
        if (!$functions) {
            return '-';
        }
        $parts = [];
        foreach ($functions as $k => $v) {
            if (\is_int($k)) {
                $parts[] = (string) $v;
            } elseif (\is_string($v)) {
                $parts[] = $k . '=' . $v;
            } else {
                $parts[] = (string) $k;
            }
        }
        return \implode("\n", $parts);
    }

    public static function compile(string $expression, array $names = [], ?array $functions = null, int $flags = 0, string $mode = self::MODE_AUTO): string
    {
        $resolved = self::resolveMode($mode);
        $namesRaw = self::encodeNames($names);
        $funcsRaw = self::encodeFunctions($functions);

        if ($resolved === self::MODE_FRANKENPHP) {
            $wire = ($funcsRaw === '' && $flags === 0)
                ? \sfpurs_el_compile($expression, $namesRaw)
                : \sfpurs_el_compile_cfg($expression, $namesRaw, $funcsRaw, $flags);
        } else {
            $wire = ($funcsRaw === '' && $flags === 0)
                ? \Sfpurs\ExpressionLanguage\Api\majSfpurs_majExpressionmajLanguage_majApi_compilemajSimple__phpurs_exact($expression, $namesRaw)
                : \Sfpurs\ExpressionLanguage\Api\majSfpurs_majExpressionmajLanguage_majApi_compilemajWithmajConfig__phpurs_exact($expression, $namesRaw, $funcsRaw, $flags);
        }

        return self::unwrapWire($wire);
    }

    public static function lint(string $expression, array $names = [], ?array $functions = null, int $flags = 0, string $mode = self::MODE_AUTO): void
    {
        $resolved = self::resolveMode($mode);
        $namesRaw = self::encodeNames($names);
        $funcsRaw = self::encodeFunctions($functions);

        if ($resolved === self::MODE_FRANKENPHP) {
            $wire = ($funcsRaw === '')
                ? \sfpurs_el_lint($expression, $namesRaw, $flags)
                : \sfpurs_el_lint_cfg($expression, $namesRaw, $funcsRaw, $flags);
        } else {
            $wire = ($funcsRaw === '')
                ? \Sfpurs\ExpressionLanguage\Api\majSfpurs_majExpressionmajLanguage_majApi_lintmajSimple__phpurs_exact($expression, $namesRaw, $flags)
                : \Sfpurs\ExpressionLanguage\Api\majSfpurs_majExpressionmajLanguage_majApi_lintmajWithmajConfig__phpurs_exact($expression, $namesRaw, $funcsRaw, $flags);
        }

        self::unwrapWire($wire);
    }

    public static function dump(string $expression, array $names = [], ?array $functions = null, int $flags = 0, string $mode = self::MODE_AUTO): string
    {
        $resolved = self::resolveMode($mode);
        $namesRaw = self::encodeNames($names);
        $funcsRaw = self::encodeFunctions($functions);

        if ($resolved === self::MODE_FRANKENPHP) {
            $wire = ($funcsRaw === '')
                ? \sfpurs_el_dump($expression, $namesRaw, $flags)
                : \sfpurs_el_dump_cfg($expression, $namesRaw, $funcsRaw, $flags);
        } else {
            $wire = ($funcsRaw === '')
                ? \Sfpurs\ExpressionLanguage\Api\majSfpurs_majExpressionmajLanguage_majApi_dumpmajSimple__phpurs_exact($expression, $namesRaw, $flags)
                : \Sfpurs\ExpressionLanguage\Api\majSfpurs_majExpressionmajLanguage_majApi_dumpmajWithmajConfig__phpurs_exact($expression, $namesRaw, $funcsRaw, $flags);
        }

        return self::unwrapWire($wire);
    }

    public static function tokenizeRaw(string $expression, string $mode = self::MODE_AUTO): string
    {
        $resolved = self::resolveMode($mode);
        $wire = $resolved === self::MODE_FRANKENPHP
            ? \sfpurs_el_tokenize($expression)
            : \Sfpurs\ExpressionLanguage\Api\majSfpurs_majExpressionmajLanguage_majApi_tokenizemajWire__phpurs_exact($expression);

        return self::unwrapWire($wire);
    }

    public static function parseAstRaw(string $expression, array $names = [], ?array $functions = null, int $flags = 0, string $mode = self::MODE_AUTO): string
    {
        $resolved = self::resolveMode($mode);
        $namesRaw = self::encodeNames($names);
        $funcsRaw = self::encodeFunctions($functions);

        $wire = $resolved === self::MODE_FRANKENPHP
            ? \sfpurs_el_parse_ast($expression, $namesRaw, $funcsRaw, $flags)
            : \Sfpurs\ExpressionLanguage\Api\majSfpurs_majExpressionmajLanguage_majApi_parsemajAstmajWire__phpurs_exact($expression, $namesRaw, $funcsRaw, $flags);

        return self::unwrapWire($wire);
    }

    private static function unwrapWire(string $wire): string
    {
        if (\str_starts_with($wire, 'O:')) {
            return \substr($wire, 2);
        }
        $msg = \str_starts_with($wire, 'E:') ? \substr($wire, 2) : $wire;
        // Throw a Symfony SyntaxError carrying the exact pre-formatted message from PureScript.
        $e = (new \ReflectionClass(SyntaxError::class))->newInstanceWithoutConstructor();
        $prop = new \ReflectionProperty(\Exception::class, 'message');
        $prop->setValue($e, $msg);
        throw $e;
    }
}

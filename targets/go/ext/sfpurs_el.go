package sfpurs_el

/*
#include <php.h>
*/
import "C"
import (
	"unsafe"

	"github.com/dunglas/frankenphp"
	"gopurs/output/purescript"
)

// export_php:function sfpurs_el_ping(string $input): string
func sfpurs_el_ping(input *C.zend_string) unsafe.Pointer {
	return frankenphp.PHPString(
		purescript.Call_Sfpurs_ExpressionLanguage_Api_ping(
			frankenphp.GoString(unsafe.Pointer(input)),
		),
		false,
	)
}

// export_php:function sfpurs_el_compile(string $expr, string $names): string
func sfpurs_el_compile(expr *C.zend_string, names *C.zend_string) unsafe.Pointer {
	return frankenphp.PHPString(
		purescript.Call_Sfpurs_ExpressionLanguage_Api_compileSimple(
			frankenphp.GoString(unsafe.Pointer(expr)),
			frankenphp.GoString(unsafe.Pointer(names)),
		),
		false,
	)
}

// export_php:function sfpurs_el_compile_cfg(string $expr, string $names, string $funcs, int $flags): string
func sfpurs_el_compile_cfg(expr *C.zend_string, names *C.zend_string, funcs *C.zend_string, flags int64) unsafe.Pointer {
	return frankenphp.PHPString(
		purescript.Call_Sfpurs_ExpressionLanguage_Api_compileWithConfig(
			frankenphp.GoString(unsafe.Pointer(expr)),
			frankenphp.GoString(unsafe.Pointer(names)),
			frankenphp.GoString(unsafe.Pointer(funcs)),
			flags,
		),
		false,
	)
}

// export_php:function sfpurs_el_lint(string $expr, string $names, int $flags): string
func sfpurs_el_lint(expr *C.zend_string, names *C.zend_string, flags int64) unsafe.Pointer {
	return frankenphp.PHPString(
		purescript.Call_Sfpurs_ExpressionLanguage_Api_lintSimple(
			frankenphp.GoString(unsafe.Pointer(expr)),
			frankenphp.GoString(unsafe.Pointer(names)),
			flags,
		),
		false,
	)
}

// export_php:function sfpurs_el_lint_cfg(string $expr, string $names, string $funcs, int $flags): string
func sfpurs_el_lint_cfg(expr *C.zend_string, names *C.zend_string, funcs *C.zend_string, flags int64) unsafe.Pointer {
	return frankenphp.PHPString(
		purescript.Call_Sfpurs_ExpressionLanguage_Api_lintWithConfig(
			frankenphp.GoString(unsafe.Pointer(expr)),
			frankenphp.GoString(unsafe.Pointer(names)),
			frankenphp.GoString(unsafe.Pointer(funcs)),
			flags,
		),
		false,
	)
}

// export_php:function sfpurs_el_dump(string $expr, string $names, int $flags): string
func sfpurs_el_dump(expr *C.zend_string, names *C.zend_string, flags int64) unsafe.Pointer {
	return frankenphp.PHPString(
		purescript.Call_Sfpurs_ExpressionLanguage_Api_dumpSimple(
			frankenphp.GoString(unsafe.Pointer(expr)),
			frankenphp.GoString(unsafe.Pointer(names)),
			flags,
		),
		false,
	)
}

// export_php:function sfpurs_el_dump_cfg(string $expr, string $names, string $funcs, int $flags): string
func sfpurs_el_dump_cfg(expr *C.zend_string, names *C.zend_string, funcs *C.zend_string, flags int64) unsafe.Pointer {
	return frankenphp.PHPString(
		purescript.Call_Sfpurs_ExpressionLanguage_Api_dumpWithConfig(
			frankenphp.GoString(unsafe.Pointer(expr)),
			frankenphp.GoString(unsafe.Pointer(names)),
			frankenphp.GoString(unsafe.Pointer(funcs)),
			flags,
		),
		false,
	)
}

// export_php:function sfpurs_el_tokenize(string $expr): string
func sfpurs_el_tokenize(expr *C.zend_string) unsafe.Pointer {
	return frankenphp.PHPString(
		purescript.Call_Sfpurs_ExpressionLanguage_Api_tokenizeWire(
			frankenphp.GoString(unsafe.Pointer(expr)),
		),
		false,
	)
}

// export_php:function sfpurs_el_parse_ast(string $expr, string $names, string $funcs, int $flags): string
func sfpurs_el_parse_ast(expr *C.zend_string, names *C.zend_string, funcs *C.zend_string, flags int64) unsafe.Pointer {
	return frankenphp.PHPString(
		purescript.Call_Sfpurs_ExpressionLanguage_Api_parseAstWire(
			frankenphp.GoString(unsafe.Pointer(expr)),
			frankenphp.GoString(unsafe.Pointer(names)),
			frankenphp.GoString(unsafe.Pointer(funcs)),
			flags,
		),
		false,
	)
}

module Main (main) where

import Prelude
import Effect (Effect)
import Effect.Console (log)
import Sfpurs.ExpressionLanguage.Api
  ( compileSimple
  , compileWithConfig
  , dumpSimple
  , dumpWithConfig
  , lintSimple
  , lintWithConfig
  , parseAstWire
  , ping
  , tokenizeWire
  )

main :: Effect Unit
main = do
  log (ping "ready")
  log ("compile: " <> compileSimple "foo.not in [bar] and (3 + 5) * 2 == 16" "foo\nbar")
  log ("compileCfg: " <> compileWithConfig "a + b" "a\nB=b" "" 0)
  log ("lint: " <> lintSimple "foo?.bar ?? \"default\"" "foo" 0)
  log ("lintErr: " <> lintWithConfig "foo > bar" "foo\nbaz" "" 0)
  log ("dump: " <> dumpSimple "a - (b - a) * -(a ** b ** 2)" "a\nb" 0)
  log ("dumpCfg: " <> dumpWithConfig "(n ?? obj).foo" "n\nobj" "" 0)
  log ("tok: " <> tokenizeWire "(3 + 5) ~ foo(\"bar\").baz[4]")
  log ("ast: " <> parseAstWire "foo?.bar(1, 2) ?? \"x\"" "foo" "" 0)

module Sfpurs.ExpressionLanguage.Compiler
  ( FuncList(..)
  , revFuncList
  , CompileResult(..)
  , compileExpr
  , compileString
  , defaultPhpFunctions
  ) where

import Prelude
import Data.Maybe (Maybe(..))
import Sfpurs.ExpressionLanguage.Ast
  ( AttrKind(..)
  , BinOp(..)
  , Expr(..)
  , ExprList(..)
  , Literal(..)
  , PairList(..)
  , StrList(..)
  , SyntaxErr(..)
  , UnaryOp(..)
  , binOpStr
  )
import Sfpurs.ExpressionLanguage.Bytes (byteAt, byteLength, byteSlice, formatPhpFloat)
import Sfpurs.ExpressionLanguage.Dumper (dumpExpr)

data FuncList
  = FNil
  | FCons String String FuncList

revFuncList :: FuncList -> FuncList -> FuncList
revFuncList FNil acc = acc
revFuncList (FCons en pn rest) acc = revFuncList rest (FCons en pn acc)

data CompileResult
  = CompileOk String
  | CompileErr SyntaxErr

defaultPhpFunctions :: FuncList
defaultPhpFunctions =
  FCons "constant" "constant"
    ( FCons "min" "min"
        ( FCons "max" "max"
            ( FCons "count" "count"
                (FCons "enum" "__sfpurs_builtin_enum__" FNil)
            )
        )
    )

compileString :: String -> String
compileString s = "\"" <> go 0 "" <> "\""
  where
  len = byteLength s
  needsEscape b = b == 0 || b == 9 || b == 34 || b == 36 || b == 92
  go i acc
    | i >= len = acc
    | otherwise =
        let b = byteAt i s
        in case b of
          0 -> go (i + 1) (acc <> "\\000")
          9 -> go (i + 1) (acc <> "\\t")
          34 -> go (i + 1) (acc <> "\\\"")
          36 -> go (i + 1) (acc <> "\\$")
          92 -> go (i + 1) (acc <> "\\\\")
          _ ->
            let
              scan j
                | j >= len = j
                | needsEscape (byteAt j s) = j
                | otherwise = scan (j + 1)
              end = scan (i + 1)
            in
              go end (acc <> byteSlice i end s)

compileLiteral :: Literal -> String
compileLiteral = case _ of
  LitNull -> "null"
  LitBool true -> "true"
  LitBool false -> "false"
  LitInt n -> show n
  LitFloat f -> formatPhpFloat f
  LitString s -> compileString s

unaryPhpOp :: UnaryOp -> String
unaryPhpOp = case _ of
  UnNot -> "!"
  UnBang -> "!"
  UnPos -> "+"
  UnNeg -> "-"
  UnBitNot -> "~"

lookupFunc :: String -> FuncList -> String
lookupFunc name FNil = name
lookupFunc name (FCons en pn rest)
  | en == name = pn
  | otherwise = lookupFunc name rest

matchesClosurePrefix :: String
matchesClosurePrefix =
  "(static function ($regexp, $str) { set_error_handler(static fn ($t, $m) => throw new \\Symfony\\Component\\ExpressionLanguage\\SyntaxError(sprintf('Regexp \"%s\" passed to \"matches\" is not valid', $regexp).substr($m, 12))); try { return preg_match($regexp, (string) $str); } finally { restore_error_handler(); } })("

enumCompile :: String -> String
enumCompile argCode =
  "(static fn ($v) => \\constant($v) instanceof \\UnitEnum ? \\constant($v) : throw new \\Symfony\\Component\\ExpressionLanguage\\Exception\\TypeError(\\sprintf('The string \"%s\" is not the name of a valid enum case.', $v)))(" <> argCode <> ")"

checkMatches :: Expr -> Maybe SyntaxErr
checkMatches = case _ of
  EConst _ -> Nothing
  EName _ -> Nothing
  ENullCoalescedName _ -> Nothing
  EUnary _ e -> checkMatches e
  EBinary BinMatches l r ->
    case r of
      EBinary rOp _ _ | rOp /= BinConcat ->
        Just (SyntaxErr "The regex passed to \"matches\" must be a string." 0 "" Nothing SNil)
      _ -> case checkMatches l of
        Just err -> Just err
        Nothing -> checkMatches r
  EBinary _ l r ->
    case checkMatches l of
      Just err -> Just err
      Nothing -> checkMatches r
  EConditional c t e ->
    case checkMatches c of
      Just err -> Just err
      Nothing -> case checkMatches t of
        Just err -> Just err
        Nothing -> checkMatches e
  EElvis c e ->
    case checkMatches c of
      Just err -> Just err
      Nothing -> checkMatches e
  ENullCoalesce a b ->
    case checkMatches a of
      Just err -> Just err
      Nothing -> checkMatches b
  EArray pairs -> checkPairs pairs
  EFunction _ args -> checkExprs args
  EGetAttr target attr _ args _ _ ->
    case checkMatches target of
      Just err -> Just err
      Nothing -> case checkMatches attr of
        Just err -> Just err
        Nothing -> checkExprs args
  where
  checkExprs ENil = Nothing
  checkExprs (ECons e rest) = case checkMatches e of
    Just err -> Just err
    Nothing -> checkExprs rest
  checkPairs PNil = Nothing
  checkPairs (PCons k v rest) = case checkMatches k of
    Just err -> Just err
    Nothing -> case checkMatches v of
      Just err -> Just err
      Nothing -> checkPairs rest

emitExpr :: FuncList -> Expr -> String
emitExpr funcSpecs = go
  where
  go = case _ of
    EConst lit -> compileLiteral lit
    EName name -> "$" <> name
    ENullCoalescedName name -> "($" <> name <> " ?? null)"
    EUnary op e -> "(" <> unaryPhpOp op <> go e <> ")"
    EBinary BinMatches l r ->
      matchesClosurePrefix <> go r <> ", " <> go l <> ")"
    EBinary op l r ->
      case op of
        BinPow -> "pow(" <> go l <> ", " <> go r <> ")"
        BinRange -> "range(" <> go l <> ", " <> go r <> ")"
        BinIn -> "\\in_array(" <> go l <> ", " <> go r <> ", true)"
        BinNotIn -> "!\\in_array(" <> go l <> ", " <> go r <> ", true)"
        BinContains -> "str_contains(" <> go l <> ", " <> go r <> ")"
        BinStartsWith -> "str_starts_with(" <> go l <> ", " <> go r <> ")"
        BinEndsWith -> "str_ends_with(" <> go l <> ", " <> go r <> ")"
        BinConcat -> "(" <> go l <> " . " <> go r <> ")"
        BinAndWord -> "(" <> go l <> " && " <> go r <> ")"
        BinOrWord -> "(" <> go l <> " || " <> go r <> ")"
        _ -> "(" <> go l <> " " <> binOpStr op <> " " <> go r <> ")"
    EConditional c t e -> "((" <> go c <> ") ? (" <> go t <> ") : (" <> go e <> "))"
    EElvis c e -> "((" <> go c <> ") ?: (" <> go e <> "))"
    ENullCoalesce a b -> "((" <> go a <> ") ?? (" <> go b <> "))"
    EArray pairs -> "[" <> emitPairs pairs true "" <> "]"
    EFunction name args ->
      let phpName = lookupFunc name funcSpecs
      in
        if phpName == "__sfpurs_builtin_enum__" then
          case args of
            ECons a0 _ -> enumCompile (go a0)
            ENil -> enumCompile ""
        else "\\" <> phpName <> "(" <> emitArgs args true "" <> ")"
    EGetAttr target attr attrName args kind isNullSafe ->
      case kind of
        AttrProperty -> go target <> (if isNullSafe then "?->" else "->") <> attrName
        AttrMethod -> go target <> (if isNullSafe then "?->" else "->") <> attrName <> "(" <> emitArgs args true "" <> ")"
        AttrArray ->
          if isNullSafe then
            "\\Symfony\\Component\\ExpressionLanguage\\Node\\GetAttrNode::convertToArrayAccess(" <> go target <> ", " <> compileString (dumpExpr target) <> ")?->offsetGet(" <> go attr <> ")"
          else
            go target <> "[" <> go attr <> "]"

  emitPairs PNil _ acc = acc
  emitPairs (PCons k v rest) isFirst acc =
    let item = go k <> " => " <> go v
    in emitPairs rest false (if isFirst then item else acc <> ", " <> item)

  emitArgs ENil _ acc = acc
  emitArgs (ECons a rest) isFirst acc =
    let item = go a
    in emitArgs rest false (if isFirst then item else acc <> ", " <> item)

compileExpr :: FuncList -> Expr -> CompileResult
compileExpr funcSpecs root =
  case checkMatches root of
    Just err -> CompileErr err
    Nothing -> CompileOk (emitExpr funcSpecs root)

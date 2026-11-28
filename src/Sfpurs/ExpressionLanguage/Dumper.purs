module Sfpurs.ExpressionLanguage.Dumper
  ( dumpExpr
  , dumpString
  ) where

import Prelude
import Sfpurs.ExpressionLanguage.Ast
  ( AttrKind(..)
  , Expr(..)
  , ExprList(..)
  , Literal(..)
  , PairList(..)
  , binOpStr
  , unaryOpStr
  )
import Sfpurs.ExpressionLanguage.Bytes (byteAt, byteLength, byteSlice, formatPhpFloat)

dumpString :: String -> String
dumpString s = "\"" <> go 0 "" <> "\""
  where
  len = byteLength s
  needsEscape b = b == 0 || b == 9 || b == 10 || b == 11 || b == 12 || b == 13 || b == 34 || b == 92
  go i acc
    | i >= len = acc
    | otherwise =
        let b = byteAt i s
        in case b of
          0 -> go (i + 1) (acc <> "\\000")
          9 -> go (i + 1) (acc <> "\\t")
          10 -> go (i + 1) (acc <> "\\n")
          11 -> go (i + 1) (acc <> "\\v")
          12 -> go (i + 1) (acc <> "\\f")
          13 -> go (i + 1) (acc <> "\\r")
          34 -> go (i + 1) (acc <> "\\\"")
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

dumpLiteral :: Literal -> String
dumpLiteral = case _ of
  LitNull -> "null"
  LitBool true -> "true"
  LitBool false -> "false"
  LitInt n -> show n
  LitFloat f -> formatPhpFloat f
  LitString s -> dumpString s

isPlainList :: PairList -> Boolean
isPlainList pairs = go pairs 0
  where
  go PNil _ = true
  go (PCons (EConst (LitInt k)) _ rest) i | k == i = go rest (i + 1)
  go _ _ = false

isUnparenthesizedHashKey :: Expr -> Boolean
isUnparenthesizedHashKey = case _ of
  EConst (LitString _) -> true
  EConst (LitInt n) -> n >= 0
  EConst (LitFloat f) -> f >= 0.0
  _ -> false

dumpArgs :: ExprList -> String
dumpArgs args = go args true ""
  where
  go ENil _ acc = acc
  go (ECons a rest) isFirst acc =
    let item = dumpExpr a
    in go rest false (if isFirst then item else acc <> ", " <> item)

dumpListPairs :: PairList -> String
dumpListPairs pairs = go pairs true ""
  where
  go PNil _ acc = acc
  go (PCons _ v rest) isFirst acc =
    let item = dumpExpr v
    in go rest false (if isFirst then item else acc <> ", " <> item)

dumpHashPairs :: PairList -> String
dumpHashPairs pairs = go pairs true ""
  where
  go PNil _ acc = acc
  go (PCons k v rest) isFirst acc =
    let
      kStr = if isUnparenthesizedHashKey k then dumpExpr k else "(" <> dumpExpr k <> ")"
      entry = kStr <> ": " <> dumpExpr v
    in
      go rest false (if isFirst then entry else acc <> ", " <> entry)

dumpExpr :: Expr -> String
dumpExpr = case _ of
  EConst lit -> dumpLiteral lit
  EName name -> name
  ENullCoalescedName name -> name <> " ?? null"
  EUnary op e -> "(" <> unaryOpStr op <> " " <> dumpExpr e <> ")"
  EBinary op l r -> "(" <> dumpExpr l <> " " <> binOpStr op <> " " <> dumpExpr r <> ")"
  EConditional c t e -> "(" <> dumpExpr c <> " ? " <> dumpExpr t <> " : " <> dumpExpr e <> ")"
  EElvis c e -> "(" <> dumpExpr c <> " ?: " <> dumpExpr e <> ")"
  ENullCoalesce a b -> "((" <> dumpExpr a <> ") ?? (" <> dumpExpr b <> "))"
  EArray pairs ->
    if isPlainList pairs then "[" <> dumpListPairs pairs <> "]"
    else "{" <> dumpHashPairs pairs <> "}"
  EFunction name args -> name <> "(" <> dumpArgs args <> ")"
  EGetAttr target attr attrName args kind isNullSafe ->
    let
      tStr = case target of
        EConst _ -> "(" <> dumpExpr target <> ")"
        _ -> dumpExpr target
    in
      case kind of
        AttrProperty -> tStr <> (if isNullSafe then "?." else ".") <> attrName
        AttrMethod -> tStr <> (if isNullSafe then "?." else ".") <> attrName <> "(" <> dumpArgs args <> ")"
        AttrArray -> tStr <> (if isNullSafe then "?.[" else "[") <> dumpExpr attr <> "]"

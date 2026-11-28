module Sfpurs.ExpressionLanguage.Api
  ( ping
  , compileSimple
  , lintSimple
  , dumpSimple
  , tokenizeWire
  , compileWithConfig
  , lintWithConfig
  , dumpWithConfig
  , parseAstWire
  ) where

import Prelude
import Data.Maybe (Maybe(..))
import Sfpurs.ExpressionLanguage.Ast
  ( AttrKind(..)
  , Expr(..)
  , ExprList(..)
  , Literal(..)
  , NameList(..)
  , PairList(..)
  , ParseFlags
  , StrList(..)
  , Tok(..)
  , TokList(..)
  , binOpStr
  , exprListLen
  , formatSyntaxError
  , pairListLen
  , revNameList
  , unaryOpStr
  )
import Sfpurs.ExpressionLanguage.Bytes (byteAt, byteLength, byteSlice, formatPhpFloat)
import Sfpurs.ExpressionLanguage.Compiler (CompileResult(..), FuncList(..), compileExpr, defaultPhpFunctions, revFuncList)
import Sfpurs.ExpressionLanguage.Dumper (dumpExpr)
import Sfpurs.ExpressionLanguage.Lexer (LexResult(..), tokenize)
import Sfpurs.ExpressionLanguage.Parser (ParseResult(..), VarList(..), lintExpressionStr, parseExpressionStr, parseExpressionStrWithVars)

ping :: String -> String
ping input = "sfpurs-ok:" <> input

decodeNames :: String -> NameList
decodeNames raw =
  if len == 0 then NNil
  else revNameList (go 0 0 (-1) NNil) NNil
  where
  len = byteLength raw
  pushEntry start end eqIdx acc =
    if eqIdx < 0 then
      let s = byteSlice start end raw
      in NCons s s acc
    else
      NCons (byteSlice (eqIdx + 1) end raw) (byteSlice start eqIdx raw) acc
  go start i eqIdx acc
    | i >= len = pushEntry start len eqIdx acc
    | otherwise =
        let b = byteAt i raw
        in
          if b == 10 then go (i + 1) (i + 1) (-1) (pushEntry start i eqIdx acc)
          else if b == 61 && eqIdx < 0 then go start (i + 1) i acc
          else go start (i + 1) eqIdx acc

decodeFunctions :: String -> FuncList
decodeFunctions raw =
  if len == 0 then defaultPhpFunctions
  else if raw == "-" then FNil
  else revFuncList (go 0 0 (-1) FNil) FNil
  where
  len = byteLength raw
  pushEntry start end eqIdx acc =
    if eqIdx < 0 then
      let s = byteSlice start end raw
      in FCons s s acc
    else
      FCons (byteSlice start eqIdx raw) (byteSlice (eqIdx + 1) end raw) acc
  go start i eqIdx acc
    | i >= len = pushEntry start len eqIdx acc
    | otherwise =
        let b = byteAt i raw
        in
          if b == 10 then go (i + 1) (i + 1) (-1) (pushEntry start i eqIdx acc)
          else if b == 61 && eqIdx < 0 then go start (i + 1) i acc
          else go start (i + 1) eqIdx acc

funcExprNames :: FuncList -> StrList
funcExprNames FNil = SNil
funcExprNames (FCons en _ rest) = SCons en (funcExprNames rest)

okWire :: String -> String
okWire s = "O:" <> s

errWire :: String -> String
errWire s = "E:" <> s

compileSimple :: String -> String -> String
compileSimple expr namesRaw =
  compileWithConfig expr namesRaw "" 0

compileWithConfig :: String -> String -> String -> ParseFlags -> String
compileWithConfig expr namesRaw funcsRaw flags =
  let
    names = decodeNames namesRaw
    funcSpecs = decodeFunctions funcsRaw
    funcNames = funcExprNames funcSpecs
  in
    case parseExpressionStr expr names funcNames flags of
      ParseErr err -> errWire (formatSyntaxError err)
      ParseOk ast _ ->
        case compileExpr funcSpecs ast of
          CompileErr err -> errWire (formatSyntaxError err)
          CompileOk phpCode -> okWire phpCode

lintSimple :: String -> String -> ParseFlags -> String
lintSimple expr namesRaw flags =
  lintWithConfig expr namesRaw "" flags

lintWithConfig :: String -> String -> String -> ParseFlags -> String
lintWithConfig expr namesRaw funcsRaw flags =
  let
    names = decodeNames namesRaw
    funcSpecs = decodeFunctions funcsRaw
    funcNames = funcExprNames funcSpecs
  in
    case lintExpressionStr expr names funcNames flags of
      Just err -> errWire (formatSyntaxError err)
      Nothing -> "O:"

dumpSimple :: String -> String -> ParseFlags -> String
dumpSimple expr namesRaw flags =
  dumpWithConfig expr namesRaw "" flags

dumpWithConfig :: String -> String -> String -> ParseFlags -> String
dumpWithConfig expr namesRaw funcsRaw flags =
  let
    names = decodeNames namesRaw
    funcSpecs = decodeFunctions funcsRaw
    funcNames = funcExprNames funcSpecs
  in
    case parseExpressionStr expr names funcNames flags of
      ParseErr err -> errWire (formatSyntaxError err)
      ParseOk ast _ -> okWire (dumpExpr ast)

encStr :: String -> String
encStr s = show (byteLength s) <> ":" <> s

tokListLen :: TokList -> Int
tokListLen xs = go xs 0
  where
  go TNil n = n
  go (TCons _ rest) n = go rest (n + 1)

varListLen :: VarList -> Int
varListLen xs = go xs 0
  where
  go VNil n = n
  go (VCons _ _ rest) n = go rest (n + 1)

tokenizeWire :: String -> String
tokenizeWire expr =
  case tokenize expr of
    LexErr err -> errWire (formatSyntaxError err)
    LexOk tokens normExpr ->
      "O:" <> encStr normExpr <> show (tokListLen tokens) <> ";" <> emitToks tokens ""
  where
  emitToks TNil acc = acc
  emitToks (TCons tok rest) acc =
    let
      chunk = case tok of
        TEof c -> "E," <> show c <> ",N;"
        TName s c -> "N," <> show c <> ",S" <> encStr s
        TInt n c -> "D," <> show c <> ",I" <> show n <> ";"
        TFloat f c -> "D," <> show c <> ",F" <> formatPhpFloat f <> ";"
        TString s c -> "S," <> show c <> ",S" <> encStr s
        TOperator s c -> "O," <> show c <> ",S" <> encStr s
        TPunct s c -> "P," <> show c <> ",S" <> encStr s
    in
      emitToks rest (acc <> chunk)

parseAstWire :: String -> String -> String -> ParseFlags -> String
parseAstWire expr namesRaw funcsRaw flags =
  let
    names = decodeNames namesRaw
    funcSpecs = decodeFunctions funcsRaw
    funcNames = funcExprNames funcSpecs
  in
    case parseExpressionStrWithVars expr names funcNames flags of
      ParseErr err -> errWire (formatSyntaxError err)
      ParseOk ast vars ->
        "O:" <> show (varListLen vars) <> ";" <> emitVars vars "" <> emitExpr ast
  where
  emitVars VNil acc = acc
  emitVars (VCons name mbC rest) acc =
    let
      cPart = case mbC of
        Nothing -> "N;"
        Just c -> "I" <> show c <> ";"
    in
      emitVars rest (acc <> encStr name <> cPart)

  emitExpr = case _ of
    EConst lit -> case lit of
      LitNull -> "cN;"
      LitBool true -> "cT;"
      LitBool false -> "cF;"
      LitInt n -> "cI" <> show n <> ";"
      LitFloat f -> "cD" <> formatPhpFloat f <> ";"
      LitString s -> "cS" <> encStr s
    EName n -> "n" <> encStr n
    ENullCoalescedName n -> "q" <> encStr n
    EUnary op e -> "u" <> encStr (unaryOpStr op) <> emitExpr e
    EBinary op l r -> "b" <> encStr (binOpStr op) <> emitExpr l <> emitExpr r
    EConditional c t e -> "t" <> emitExpr c <> emitExpr t <> emitExpr e
    EElvis c e -> "v" <> emitExpr c <> emitExpr e
    ENullCoalesce a b -> "z" <> emitExpr a <> emitExpr b
    EArray pairs -> "a" <> show (pairListLen pairs) <> ";" <> emitPairs pairs ""
    EFunction name args -> "f" <> encStr name <> show (exprListLen args) <> ";" <> emitExprs args ""
    EGetAttr target attr attrName args kind isNullSafe ->
      let
        kTag = case kind of
          AttrProperty -> "P"
          AttrMethod -> "M"
          AttrArray -> "A"
        nsTag = if isNullSafe then "1" else "0"
        attrPart = case kind of
          AttrArray -> emitExpr attr
          _ -> encStr attrName
      in
        "g" <> kTag <> nsTag <> emitExpr target <> attrPart <> show (exprListLen args) <> ";" <> emitExprs args ""

  emitPairs PNil acc = acc
  emitPairs (PCons k v rest) acc = emitPairs rest (acc <> emitExpr k <> emitExpr v)

  emitExprs ENil acc = acc
  emitExprs (ECons e rest) acc = emitExprs rest (acc <> emitExpr e)

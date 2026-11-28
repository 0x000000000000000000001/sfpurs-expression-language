module Sfpurs.ExpressionLanguage.Parser
  ( VarList(..)
  , ParseResult(..)
  , parseExpressionStr
  , parseExpressionStrWithVars
  , lintExpressionStr
  ) where

import Prelude
import Data.Maybe (Maybe(..))
import Sfpurs.ExpressionLanguage.Ast
  ( AttrKind(..)
  , BinOp(..)
  , Expr(..)
  , ExprList(..)
  , Literal(..)
  , NameList(..)
  , PairList(..)
  , ParseFlags
  , StrList(..)
  , SyntaxErr(..)
  , Tok(..)
  , TokList(..)
  , UnaryOp(..)
  , hasFlag
  , ignoreUnknownFunctions
  , ignoreUnknownVariables
  , revExprList
  , revPairList
  , tokCursor
  , tokTypeName
  , tokValDisplay
  )
import Sfpurs.ExpressionLanguage.Bytes (byteAt, byteLength)
import Sfpurs.ExpressionLanguage.Lexer (LexResult(..), tokenize)

maxNestingLevel :: Int
maxNestingLevel = 256

data VarList
  = VNil
  | VCons String (Maybe Int) VarList

data ParseResult
  = ParseOk Expr VarList
  | ParseErr SyntaxErr

-- | Concrete unboxed parser results walking TokList directly (O(1) peek/advance, zero Array.snoc!).
data PRes
  = POk Expr TokList
  | PErr SyntaxErr

data PArgsRes
  = PArgsOk ExprList TokList
  | PArgsErr SyntaxErr

data PStep
  = PStepOk TokList
  | PStepErr SyntaxErr

data DepthList
  = DNil
  | DCons Expr Int DepthList

data ParseCtx = ParseCtx String NameList StrList ParseFlags

ctxExpr :: ParseCtx -> String
ctxExpr (ParseCtx e _ _ _) = e

mkErr :: String -> Int -> String -> SyntaxErr
mkErr message cursor expression =
  SyntaxErr message cursor expression Nothing SNil

mkErrWithProposals :: String -> Int -> String -> String -> StrList -> SyntaxErr
mkErrWithProposals message cursor expression subject proposals =
  SyntaxErr message cursor expression (Just subject) proposals

eofTok :: Tok
eofTok = TEof 1

curTok :: TokList -> Tok
curTok (TCons t _) = t
curTok TNil = eofTok

advance :: ParseCtx -> TokList -> PStep
advance ctx (TCons t rest) = case rest of
  TNil -> PStepErr (mkErr "Unexpected end of expression." (tokCursor t) (ctxExpr ctx))
  _ -> PStepOk rest
advance ctx TNil = PStepErr (mkErr "Unexpected end of expression." 1 (ctxExpr ctx))

isPunct :: Tok -> String -> Boolean
isPunct (TPunct s _) target = s == target
isPunct _ _ = false

expectPunct :: ParseCtx -> TokList -> String -> String -> PStep
expectPunct ctx ts expectedVal msg =
  let tok = curTok ts
  in
    if isPunct tok expectedVal then advance ctx ts
    else
      let
        prefix = if msg == "" then "" else msg <> ". "
        fullMsg =
          prefix
            <> "Unexpected token \""
            <> tokTypeName tok
            <> "\" of value \""
            <> tokValDisplay tok
            <> "\" (\"punctuation\" expected with value \""
            <> expectedVal
            <> "\")."
      in
        PStepErr (mkErr fullMsg (tokCursor tok) (ctxExpr ctx))

lookupName :: String -> NameList -> Maybe String
lookupName _ NNil = Nothing
lookupName target (NCons exprName compiledName rest)
  | exprName == target = Just compiledName
  | otherwise = lookupName target rest

nameListToStrList :: NameList -> StrList
nameListToStrList NNil = SNil
nameListToStrList (NCons en _ rest) = SCons en (nameListToStrList rest)

containsStr :: String -> StrList -> Boolean
containsStr _ SNil = false
containsStr target (SCons s rest)
  | s == target = true
  | otherwise = containsStr target rest

data UnaryInfo
  = NoUnary
  | UnaryHit UnaryOp Int

unaryInfo :: String -> UnaryInfo
unaryInfo = case _ of
  "not" -> UnaryHit UnNot 50
  "!" -> UnaryHit UnBang 50
  "-" -> UnaryHit UnNeg 500
  "+" -> UnaryHit UnPos 500
  "~" -> UnaryHit UnBitNot 500
  _ -> NoUnary

data BinaryInfo
  = NoBinary
  | BinaryHit BinOp Int Boolean

binaryInfo :: String -> BinaryInfo
binaryInfo = case _ of
  "or" -> BinaryHit BinOrWord 10 false
  "||" -> BinaryHit BinOrSym 10 false
  "xor" -> BinaryHit BinXor 12 false
  "and" -> BinaryHit BinAndWord 15 false
  "&&" -> BinaryHit BinAndSym 15 false
  "|" -> BinaryHit BinBitOr 16 false
  "^" -> BinaryHit BinBitXor 17 false
  "&" -> BinaryHit BinBitAnd 18 false
  "==" -> BinaryHit BinEq 20 false
  "===" -> BinaryHit BinIdentical 20 false
  "!=" -> BinaryHit BinNeq 20 false
  "!==" -> BinaryHit BinNotIdentical 20 false
  "<" -> BinaryHit BinLt 20 false
  ">" -> BinaryHit BinGt 20 false
  ">=" -> BinaryHit BinGte 20 false
  "<=" -> BinaryHit BinLte 20 false
  "not in" -> BinaryHit BinNotIn 20 false
  "in" -> BinaryHit BinIn 20 false
  "contains" -> BinaryHit BinContains 20 false
  "starts with" -> BinaryHit BinStartsWith 20 false
  "ends with" -> BinaryHit BinEndsWith 20 false
  "matches" -> BinaryHit BinMatches 20 false
  ".." -> BinaryHit BinRange 25 false
  "<<" -> BinaryHit BinShiftLeft 25 false
  ">>" -> BinaryHit BinShiftRight 25 false
  "+" -> BinaryHit BinAdd 30 false
  "-" -> BinaryHit BinSub 30 false
  "~" -> BinaryHit BinConcat 40 false
  "*" -> BinaryHit BinMul 60 false
  "/" -> BinaryHit BinDiv 60 false
  "%" -> BinaryHit BinMod 60 false
  "**" -> BinaryHit BinPow 200 true
  _ -> NoBinary

isIdentStartByte :: Int -> Boolean
isIdentStartByte b =
  (b >= 65 && b <= 90) || (b >= 97 && b <= 122) || b == 95 || b >= 127

nestingErr :: ParseCtx -> TokList -> SyntaxErr
nestingErr ctx ts =
  mkErr ("Expression is nested too deeply, the maximum nesting level is " <> show maxNestingLevel) (tokCursor (curTok ts)) (ctxExpr ctx)

parseExpr :: ParseCtx -> Int -> TokList -> Int -> PRes
parseExpr ctx minPrec ts nesting =
  let n1 = nesting + 1
  in
    if n1 > maxNestingLevel then PErr (nestingErr ctx ts)
    else
      case getPrimary ctx ts n1 of
        PErr err -> PErr err
        POk lhs ts1 ->
          case parseBinLoop ctx minPrec lhs ts1 n1 of
            PErr err -> PErr err
            POk expr ts2 ->
              if minPrec == 0 then parseConditional ctx expr ts2 n1
              else POk expr ts2

parseBinLoop :: ParseCtx -> Int -> Expr -> TokList -> Int -> PRes
parseBinLoop ctx minPrec lhs ts n =
  case curTok ts of
    TOperator opStr _ ->
      case binaryInfo opStr of
        BinaryHit op prec rightAssoc | prec >= minPrec ->
          let nNext = n + 1
          in
            if nNext > maxNestingLevel then PErr (nestingErr ctx ts)
            else
              case advance ctx ts of
                PStepErr err -> PErr err
                PStepOk tsNext ->
                  let nextPrec = if rightAssoc then prec else prec + 1
                  in
                    case parseExpr ctx nextPrec tsNext nNext of
                      PErr err -> PErr err
                      POk rhs tsAfter -> parseBinLoop ctx minPrec (EBinary op lhs rhs) tsAfter nNext
        _ -> POk lhs ts
    _ -> POk lhs ts

getPrimary :: ParseCtx -> TokList -> Int -> PRes
getPrimary ctx ts nesting =
  case curTok ts of
    TOperator opStr _ ->
      case unaryInfo opStr of
        UnaryHit op prec ->
          case advance ctx ts of
            PStepErr err -> PErr err
            PStepOk ts1 ->
              case parseExpr ctx prec ts1 nesting of
                PErr err -> PErr err
                POk inner ts2 -> parsePostfix ctx (EUnary op inner) ts2 nesting
        NoUnary -> parsePrimary ctx ts nesting
    TPunct "(" _ ->
      case advance ctx ts of
        PStepErr err -> PErr err
        PStepOk ts1 ->
          case parseExpr ctx 0 ts1 nesting of
            PErr err -> PErr err
            POk inner ts2 ->
              case expectPunct ctx ts2 ")" "An opened parenthesis is not properly closed" of
                PStepErr err -> PErr err
                PStepOk ts3 -> parsePostfix ctx inner ts3 nesting
    _ -> parsePrimary ctx ts nesting

parseConditional :: ParseCtx -> Expr -> TokList -> Int -> PRes
parseConditional ctx expr0 ts0 nesting0 =
  case parseCoalesceLoop ctx expr0 ts0 nesting0 of
    PErr err -> PErr err
    POk expr1 ts1 -> parseTernaryLoop ctx expr1 ts1 nesting0

parseCoalesceLoop :: ParseCtx -> Expr -> TokList -> Int -> PRes
parseCoalesceLoop ctx expr ts n =
  if isPunct (curTok ts) "??" then
    let nNext = n + 1
    in
      if nNext > maxNestingLevel then PErr (nestingErr ctx ts)
      else
        case advance ctx ts of
          PStepErr err -> PErr err
          PStepOk ts1 ->
            case parseExpr ctx 0 ts1 nNext of
              PErr err -> PErr err
              POk rhs ts2 -> parseCoalesceLoop ctx (ENullCoalesce expr rhs) ts2 nNext
  else
    POk expr ts

parseTernaryLoop :: ParseCtx -> Expr -> TokList -> Int -> PRes
parseTernaryLoop ctx expr ts n =
  if isPunct (curTok ts) "?" then
    let nNext = n + 1
    in
      if nNext > maxNestingLevel then PErr (nestingErr ctx ts)
      else
        case advance ctx ts of
          PStepErr err -> PErr err
          PStepOk ts1 ->
            if not (isPunct (curTok ts1) ":") then
              case parseExpr ctx 0 ts1 nNext of
                PErr err -> PErr err
                POk e2 ts2 ->
                  if isPunct (curTok ts2) ":" then
                    case advance ctx ts2 of
                      PStepErr err -> PErr err
                      PStepOk ts3 ->
                        case parseExpr ctx 0 ts3 nNext of
                          PErr err -> PErr err
                          POk e3 ts4 -> parseTernaryLoop ctx (EConditional expr e2 e3) ts4 nNext
                  else
                    parseTernaryLoop ctx (EConditional expr e2 (EConst LitNull)) ts2 nNext
            else
              case advance ctx ts1 of
                PStepErr err -> PErr err
                PStepOk ts2 ->
                  case parseExpr ctx 0 ts2 nNext of
                    PErr err -> PErr err
                    POk e3 ts3 -> parseTernaryLoop ctx (EElvis expr e3) ts3 nNext
  else
    POk expr ts

parsePrimary :: ParseCtx -> TokList -> Int -> PRes
parsePrimary ctx@(ParseCtx exprStr names functions flags) ts nesting =
  let tok = curTok ts
  in
    case tok of
      TName name cursor ->
        case advance ctx ts of
          PStepErr err -> PErr err
          PStepOk ts1 ->
            case name of
              "true" -> POk (EConst (LitBool true)) ts1
              "TRUE" -> POk (EConst (LitBool true)) ts1
              "false" -> POk (EConst (LitBool false)) ts1
              "FALSE" -> POk (EConst (LitBool false)) ts1
              "null" -> POk (EConst LitNull) ts1
              "NULL" -> POk (EConst LitNull) ts1
              _ ->
                if isPunct (curTok ts1) "(" then
                  if not (hasFlag flags ignoreUnknownFunctions) && not (containsStr name functions) then
                    PErr (mkErrWithProposals ("The function \"" <> name <> "\" does not exist.") cursor exprStr name functions)
                  else
                    case parseArguments ctx ts1 nesting of
                      PArgsErr err -> PErr err
                      PArgsOk args ts2 -> parsePostfix ctx (EFunction name args) ts2 nesting
                else
                  if not (hasFlag flags ignoreUnknownVariables) then
                    case lookupName name names of
                      Nothing ->
                        if isPunct (curTok ts1) "??" then
                          POk (ENullCoalescedName name) ts1
                        else
                          PErr (mkErrWithProposals ("Variable \"" <> name <> "\" is not valid.") cursor exprStr name (nameListToStrList names))
                      Just compiledName ->
                        parsePostfix ctx (EName compiledName) ts1 nesting
                  else
                    parsePostfix ctx (EName name) ts1 nesting
      TInt n _ ->
        case advance ctx ts of
          PStepErr err -> PErr err
          PStepOk ts1 -> POk (EConst (LitInt n)) ts1
      TFloat f _ ->
        case advance ctx ts of
          PStepErr err -> PErr err
          PStepOk ts1 -> POk (EConst (LitFloat f)) ts1
      TString s _ ->
        case advance ctx ts of
          PStepErr err -> PErr err
          PStepOk ts1 -> POk (EConst (LitString s)) ts1
      TPunct "[" _ ->
        case parseArray ctx ts nesting of
          PErr err -> PErr err
          POk arr ts1 -> parsePostfix ctx arr ts1 nesting
      TPunct "{" _ ->
        case parseHash ctx ts nesting of
          PErr err -> PErr err
          POk h ts1 -> parsePostfix ctx h ts1 nesting
      _ ->
        PErr (mkErr ("Unexpected token \"" <> tokTypeName tok <> "\" of value \"" <> tokValDisplay tok <> "\".") (tokCursor tok) exprStr)

parseArray :: ParseCtx -> TokList -> Int -> PRes
parseArray ctx ts0 nesting =
  case expectPunct ctx ts0 "[" "An array element was expected" of
    PStepErr err -> PErr err
    PStepOk ts1 -> parseArrayLoop ctx nesting true 0 PNil ts1

parseArrayLoop :: ParseCtx -> Int -> Boolean -> Int -> PairList -> TokList -> PRes
parseArrayLoop ctx nesting isFirst idx acc ts =
  if isPunct (curTok ts) "]" then
    case expectPunct ctx ts "]" "An opened array is not properly closed" of
      PStepErr err -> PErr err
      PStepOk tsEnd -> POk (EArray (revPairList acc PNil)) tsEnd
  else
    let
      step =
        if isFirst then PStepOk ts
        else expectPunct ctx ts "," "An array element must be followed by a comma"
    in
      case step of
        PStepErr err -> PErr err
        PStepOk tsAfter ->
          if not isFirst && isPunct (curTok tsAfter) "]" then
            case expectPunct ctx tsAfter "]" "An opened array is not properly closed" of
              PStepErr err -> PErr err
              PStepOk tsEnd -> POk (EArray (revPairList acc PNil)) tsEnd
          else
            case parseExpr ctx 0 tsAfter nesting of
              PErr err -> PErr err
              POk v tsNext -> parseArrayLoop ctx nesting false (idx + 1) (PCons (EConst (LitInt idx)) v acc) tsNext

parseHash :: ParseCtx -> TokList -> Int -> PRes
parseHash ctx ts0 nesting =
  case expectPunct ctx ts0 "{" "A hash element was expected" of
    PStepErr err -> PErr err
    PStepOk ts1 -> parseHashLoop ctx nesting true PNil ts1

parseHashLoop :: ParseCtx -> Int -> Boolean -> PairList -> TokList -> PRes
parseHashLoop ctx nesting isFirst acc ts =
  if isPunct (curTok ts) "}" then
    case expectPunct ctx ts "}" "An opened hash is not properly closed" of
      PStepErr err -> PErr err
      PStepOk tsEnd -> POk (EArray (revPairList acc PNil)) tsEnd
  else
    let
      step =
        if isFirst then PStepOk ts
        else expectPunct ctx ts "," "A hash value must be followed by a comma"
    in
      case step of
        PStepErr err -> PErr err
        PStepOk tsAfter ->
          if not isFirst && isPunct (curTok tsAfter) "}" then
            case expectPunct ctx tsAfter "}" "An opened hash is not properly closed" of
              PStepErr err -> PErr err
              PStepOk tsEnd -> POk (EArray (revPairList acc PNil)) tsEnd
          else
            let kt = curTok tsAfter
            in
              let
                keyRes = case kt of
                  TString s _ -> case advance ctx tsAfter of
                    PStepErr err -> PErr err
                    PStepOk tsK -> POk (EConst (LitString s)) tsK
                  TName s _ -> case advance ctx tsAfter of
                    PStepErr err -> PErr err
                    PStepOk tsK -> POk (EConst (LitString s)) tsK
                  TInt n _ -> case advance ctx tsAfter of
                    PStepErr err -> PErr err
                    PStepOk tsK -> POk (EConst (LitInt n)) tsK
                  TFloat f _ -> case advance ctx tsAfter of
                    PStepErr err -> PErr err
                    PStepOk tsK -> POk (EConst (LitFloat f)) tsK
                  TPunct "(" _ -> parseExpr ctx 0 tsAfter nesting
                  _ -> PErr (mkErr ("A hash key must be a quoted string, a number, a name, or an expression enclosed in parentheses (unexpected token \"" <> tokTypeName kt <> "\" of value \"" <> tokValDisplay kt <> "\".") (tokCursor kt) (ctxExpr ctx))
              in
                case keyRes of
                  PErr err -> PErr err
                  POk kExpr tsAfterKey ->
                    case expectPunct ctx tsAfterKey ":" "A hash key must be followed by a colon (:)" of
                      PStepErr err -> PErr err
                      PStepOk tsColon ->
                        case parseExpr ctx 0 tsColon nesting of
                          PErr err -> PErr err
                          POk vExpr tsNext -> parseHashLoop ctx nesting false (PCons kExpr vExpr acc) tsNext

parsePostfix :: ParseCtx -> Expr -> TokList -> Int -> PRes
parsePostfix ctx node ts n =
  case curTok ts of
    TPunct "." _ -> parsePostfixDot ctx node ts n false
    TPunct "?." _ -> parsePostfixDot ctx node ts n true
    TPunct "[" _ ->
      let nNext = n + 1
      in
        if nNext > maxNestingLevel then PErr (nestingErr ctx ts)
        else
          case advance ctx ts of
            PStepErr err -> PErr err
            PStepOk ts1 ->
              case parseExpr ctx 0 ts1 nNext of
                PErr err -> PErr err
                POk idxExpr ts2 ->
                  case expectPunct ctx ts2 "]" "" of
                    PStepErr err -> PErr err
                    PStepOk ts3 ->
                      parsePostfix ctx (EGetAttr node idxExpr "" ENil AttrArray false) ts3 nNext
    _ -> POk node ts

parsePostfixDot :: ParseCtx -> Expr -> TokList -> Int -> Boolean -> PRes
parsePostfixDot ctx node ts n isNullSafe =
  let nNext = n + 1
  in
    if nNext > maxNestingLevel then PErr (nestingErr ctx ts)
    else
      case advance ctx ts of
        PStepErr err -> PErr err
        PStepOk ts1 ->
          let nextTok = curTok ts1
          in
            if isPunct nextTok "[" then
              if not isNullSafe then
                PErr (mkErr "Expected name." (tokCursor nextTok) (ctxExpr ctx))
              else
                case advance ctx ts1 of
                  PStepErr err -> PErr err
                  PStepOk ts2 ->
                    case parseExpr ctx 0 ts2 nNext of
                      PErr err -> PErr err
                      POk idxExpr ts3 ->
                        case expectPunct ctx ts3 "]" "" of
                          PStepErr err -> PErr err
                          PStepOk ts4 ->
                            parsePostfix ctx (EGetAttr node idxExpr "" ENil AttrArray true) ts4 nNext
            else
              case advance ctx ts1 of
                PStepErr err -> PErr err
                PStepOk ts2 ->
                  let
                    mbAttrName = case nextTok of
                      TName s _ -> Just s
                      TOperator s _ | byteLength s > 0 && isIdentStartByte (byteAt 0 s) -> Just s
                      _ -> Nothing
                  in
                    case mbAttrName of
                      Nothing -> PErr (mkErr "Expected name." (tokCursor nextTok) (ctxExpr ctx))
                      Just attrName ->
                        if isPunct (curTok ts2) "(" then
                          case parseArguments ctx ts2 nNext of
                            PArgsErr err -> PErr err
                            PArgsOk args ts3 ->
                              parsePostfix ctx (EGetAttr node (EConst (LitString attrName)) attrName args AttrMethod isNullSafe) ts3 nNext
                        else
                          parsePostfix ctx (EGetAttr node (EConst (LitString attrName)) attrName ENil AttrProperty isNullSafe) ts2 nNext

parseArguments :: ParseCtx -> TokList -> Int -> PArgsRes
parseArguments ctx ts0 nesting =
  case expectPunct ctx ts0 "(" "A list of arguments must begin with an opening parenthesis" of
    PStepErr err -> PArgsErr err
    PStepOk ts1 -> parseArgumentsLoop ctx nesting true ENil ts1

parseArgumentsLoop :: ParseCtx -> Int -> Boolean -> ExprList -> TokList -> PArgsRes
parseArgumentsLoop ctx nesting isFirst acc ts =
  if isPunct (curTok ts) ")" then
    case expectPunct ctx ts ")" "A list of arguments must be closed by a parenthesis" of
      PStepErr err -> PArgsErr err
      PStepOk tsEnd -> PArgsOk (revExprList acc ENil) tsEnd
  else
    let
      step =
        if isFirst then PStepOk ts
        else expectPunct ctx ts "," "Arguments must be separated by a comma"
    in
      case step of
        PStepErr err -> PArgsErr err
        PStepOk tsArg ->
          case parseExpr ctx 0 tsArg nesting of
            PErr err -> PArgsErr err
            POk argExpr tsNext -> parseArgumentsLoop ctx nesting false (ECons argExpr acc) tsNext

checkDepth :: Expr -> Int -> String -> Maybe SyntaxErr
checkDepth root cursor exprStr =
  if byteLength exprStr < maxNestingLevel then Nothing
  else go (DCons root 1 DNil)
  where
  pushExprs ENil _ rest = rest
  pushExprs (ECons e tail) d rest = pushExprs tail d (DCons e d rest)

  pushPairs PNil _ rest = rest
  pushPairs (PCons k v tail) d rest = pushPairs tail d (DCons v d (DCons k d rest))

  go DNil = Nothing
  go (DCons node depth rest)
    | depth > maxNestingLevel =
        Just (mkErr ("Expression is nested too deeply, the maximum nesting level is " <> show maxNestingLevel) cursor exprStr)
    | otherwise =
        let d1 = depth + 1
        in
          case node of
            EConst _ -> go rest
            EName _ -> go rest
            ENullCoalescedName _ -> go rest
            EUnary _ e -> go (DCons e d1 rest)
            EBinary _ l r -> go (DCons l d1 (DCons r d1 rest))
            EConditional c t e -> go (DCons c d1 (DCons t d1 (DCons e d1 rest)))
            EElvis c e -> go (DCons c d1 (DCons e d1 rest))
            ENullCoalesce a b -> go (DCons a d1 (DCons b d1 rest))
            EArray pairs -> go (pushPairs pairs d1 rest)
            EFunction _ args ->
              if d1 > maxNestingLevel then
                Just (mkErr ("Expression is nested too deeply, the maximum nesting level is " <> show maxNestingLevel) cursor exprStr)
              else
                go (pushExprs args (d1 + 1) rest)
            EGetAttr target attr _ args _ _ ->
              let s1 = DCons target d1 (DCons attr d1 rest)
              in
                case args of
                  ENil -> go s1
                  _ ->
                    if d1 > maxNestingLevel then
                      Just (mkErr ("Expression is nested too deeply, the maximum nesting level is " <> show maxNestingLevel) cursor exprStr)
                    else
                      go (pushExprs args (d1 + 1) s1)

collectVariables :: TokList -> VarList
collectVariables toks = go false toks VNil
  where
  isKeyword = case _ of
    "true" -> true
    "TRUE" -> true
    "false" -> true
    "FALSE" -> true
    "null" -> true
    "NULL" -> true
    _ -> false

  recordVar name mbCur VNil = VCons name mbCur VNil
  recordVar name mbCur (VCons n existing rest)
    | n == name = case existing of
        Nothing -> case mbCur of
          Just _ -> VCons n mbCur rest
          Nothing -> VCons n existing rest
        Just _ -> VCons n existing rest
    | otherwise = VCons n existing (recordVar name mbCur rest)

  go _ TNil acc = acc
  go prevIsDot (TCons tok rest) acc =
    case tok of
      TPunct "." _ -> go true rest acc
      TPunct "?." _ -> go true rest acc
      TName name cursor | not prevIsDot && not (isKeyword name) ->
        let
          nextTok = curTok rest
          nextIsCall = isPunct nextTok "("
          nextIsColon = isPunct nextTok ":"
          nextIsCoalesce = isPunct nextTok "??"
        in
          if nextIsCall || nextIsColon then go false rest acc
          else go false rest (recordVar name (if nextIsCoalesce then Nothing else Just cursor) acc)
      _ -> go false rest acc

parseCore :: String -> NameList -> StrList -> ParseFlags -> Boolean -> ParseResult
parseCore rawExpr names functions flags withVars =
  case tokenize rawExpr of
    LexErr err -> ParseErr err
    LexOk tokens expr ->
      let ctx = ParseCtx expr names functions flags
      in
        case parseExpr ctx 0 tokens 0 of
          PErr err -> ParseErr err
          POk ast rest ->
            let tok = curTok rest
            in
              case tok of
                TEof eofCur ->
                  case checkDepth ast eofCur expr of
                    Just err -> ParseErr err
                    Nothing ->
                      ParseOk ast (if withVars then collectVariables tokens else VNil)
                _ ->
                  ParseErr (mkErr ("Unexpected token \"" <> tokTypeName tok <> "\" of value \"" <> tokValDisplay tok <> "\".") (tokCursor tok) expr)

parseExpressionStr :: String -> NameList -> StrList -> ParseFlags -> ParseResult
parseExpressionStr rawExpr names functions flags =
  parseCore rawExpr names functions flags false

parseExpressionStrWithVars :: String -> NameList -> StrList -> ParseFlags -> ParseResult
parseExpressionStrWithVars rawExpr names functions flags =
  parseCore rawExpr names functions flags true

lintExpressionStr :: String -> NameList -> StrList -> ParseFlags -> Maybe SyntaxErr
lintExpressionStr rawExpr names functions flags =
  case parseCore rawExpr names functions flags false of
    ParseErr err -> Just err
    ParseOk _ _ -> Nothing

module Sfpurs.ExpressionLanguage.Ast
  ( Tok(..)
  , TokList(..)
  , revTokList
  , tokCursor
  , tokTypeName
  , tokValDisplay
  , Literal(..)
  , UnaryOp(..)
  , unaryOpStr
  , BinOp(..)
  , binOpStr
  , AttrKind(..)
  , Expr(..)
  , ExprList(..)
  , revExprList
  , exprListLen
  , PairList(..)
  , revPairList
  , pairListLen
  , SyntaxErr(..)
  , formatSyntaxError
  , NameList(..)
  , revNameList
  , StrList(..)
  , revStrList
  , ParseFlags
  , ignoreUnknownVariables
  , ignoreUnknownFunctions
  , hasFlag
  ) where

import Prelude
import Data.Int.Bits ((.&.))
import Data.Maybe (Maybe(..))
import Sfpurs.ExpressionLanguage.Bytes (formatPhpFloat)
import Sfpurs.ExpressionLanguage.Levenshtein (findBestProposal)

-- | Flat unboxed Token ADT.
data Tok
  = TEof Int
  | TName String Int
  | TInt Int Int
  | TFloat Number Int
  | TString String Int
  | TOperator String Int
  | TPunct String Int

data TokList
  = TNil
  | TCons Tok TokList

revTokList :: TokList -> TokList -> TokList
revTokList TNil acc = acc
revTokList (TCons t rest) acc = revTokList rest (TCons t acc)

tokCursor :: Tok -> Int
tokCursor = case _ of
  TEof c -> c
  TName _ c -> c
  TInt _ c -> c
  TFloat _ c -> c
  TString _ c -> c
  TOperator _ c -> c
  TPunct _ c -> c

tokTypeName :: Tok -> String
tokTypeName = case _ of
  TEof _ -> "end of expression"
  TName _ _ -> "name"
  TInt _ _ -> "number"
  TFloat _ _ -> "number"
  TString _ _ -> "string"
  TOperator _ _ -> "operator"
  TPunct _ _ -> "punctuation"

tokValDisplay :: Tok -> String
tokValDisplay = case _ of
  TEof _ -> ""
  TName s _ -> s
  TInt n _ -> show n
  TFloat f _ -> formatPhpFloat f
  TString s _ -> s
  TOperator s _ -> s
  TPunct s _ -> s

data Literal
  = LitNull
  | LitBool Boolean
  | LitInt Int
  | LitFloat Number
  | LitString String

data UnaryOp
  = UnNot
  | UnBang
  | UnPos
  | UnNeg
  | UnBitNot

unaryOpStr :: UnaryOp -> String
unaryOpStr = case _ of
  UnNot -> "not"
  UnBang -> "!"
  UnPos -> "+"
  UnNeg -> "-"
  UnBitNot -> "~"

data BinOp
  = BinOrWord
  | BinOrSym
  | BinXor
  | BinAndWord
  | BinAndSym
  | BinBitOr
  | BinBitXor
  | BinBitAnd
  | BinEq
  | BinIdentical
  | BinNeq
  | BinNotIdentical
  | BinLt
  | BinGt
  | BinGte
  | BinLte
  | BinNotIn
  | BinIn
  | BinContains
  | BinStartsWith
  | BinEndsWith
  | BinMatches
  | BinRange
  | BinShiftLeft
  | BinShiftRight
  | BinAdd
  | BinSub
  | BinConcat
  | BinMul
  | BinDiv
  | BinMod
  | BinPow

derive instance eqBinOp :: Eq BinOp

binOpStr :: BinOp -> String
binOpStr = case _ of
  BinOrWord -> "or"
  BinOrSym -> "||"
  BinXor -> "xor"
  BinAndWord -> "and"
  BinAndSym -> "&&"
  BinBitOr -> "|"
  BinBitXor -> "^"
  BinBitAnd -> "&"
  BinEq -> "=="
  BinIdentical -> "==="
  BinNeq -> "!="
  BinNotIdentical -> "!=="
  BinLt -> "<"
  BinGt -> ">"
  BinGte -> ">="
  BinLte -> "<="
  BinNotIn -> "not in"
  BinIn -> "in"
  BinContains -> "contains"
  BinStartsWith -> "starts with"
  BinEndsWith -> "ends with"
  BinMatches -> "matches"
  BinRange -> ".."
  BinShiftLeft -> "<<"
  BinShiftRight -> ">>"
  BinAdd -> "+"
  BinSub -> "-"
  BinConcat -> "~"
  BinMul -> "*"
  BinDiv -> "/"
  BinMod -> "%"
  BinPow -> "**"

data AttrKind
  = AttrProperty
  | AttrMethod
  | AttrArray

derive instance eqAttrKind :: Eq AttrKind

data ExprList
  = ENil
  | ECons Expr ExprList

revExprList :: ExprList -> ExprList -> ExprList
revExprList ENil acc = acc
revExprList (ECons e rest) acc = revExprList rest (ECons e acc)

exprListLen :: ExprList -> Int
exprListLen xs = go xs 0
  where
  go ENil n = n
  go (ECons _ rest) n = go rest (n + 1)

data PairList
  = PNil
  | PCons Expr Expr PairList

revPairList :: PairList -> PairList -> PairList
revPairList PNil acc = acc
revPairList (PCons k v rest) acc = revPairList rest (PCons k v acc)

pairListLen :: PairList -> Int
pairListLen xs = go xs 0
  where
  go PNil n = n
  go (PCons _ _ rest) n = go rest (n + 1)

data Expr
  = EConst Literal
  | EName String
  | ENullCoalescedName String
  | EUnary UnaryOp Expr
  | EBinary BinOp Expr Expr
  | EConditional Expr Expr Expr
  | EElvis Expr Expr
  | ENullCoalesce Expr Expr
  | EArray PairList
  | EFunction String ExprList
  | EGetAttr Expr Expr String ExprList AttrKind Boolean

data NameList
  = NNil
  | NCons String String NameList

revNameList :: NameList -> NameList -> NameList
revNameList NNil acc = acc
revNameList (NCons e c rest) acc = revNameList rest (NCons e c acc)

data StrList
  = SNil
  | SCons String StrList

revStrList :: StrList -> StrList -> StrList
revStrList SNil acc = acc
revStrList (SCons s rest) acc = revStrList rest (SCons s acc)

data SyntaxErr = SyntaxErr String Int String (Maybe String) StrList

type ParseFlags = Int

ignoreUnknownVariables :: ParseFlags
ignoreUnknownVariables = 1

ignoreUnknownFunctions :: ParseFlags
ignoreUnknownFunctions = 2

hasFlag :: ParseFlags -> ParseFlags -> Boolean
hasFlag flags flag = (flags .&. flag) /= 0

strListToArray :: StrList -> Array String
strListToArray xs = go xs []
  where
  go SNil acc = acc
  go (SCons s rest) acc = go rest (arrSnoc s acc)

foreign import arrSnoc :: String -> Array String -> Array String

formatSyntaxError :: SyntaxErr -> String
formatSyntaxError (SyntaxErr message cursor expression subject proposals) =
  let
    trimmed = rtrimDots message
    base = trimmed <> " around position " <> show cursor
    withExpr =
      if expression == "" then base <> "."
      else base <> " for expression `" <> expression <> "`."
    suggestion = case subject of
      Nothing -> ""
      Just subj -> case findBestProposal subj (strListToArray proposals) of
        Nothing -> ""
        Just guess -> " Did you mean \"" <> guess <> "\"?"
  in
    withExpr <> suggestion

foreign import rtrimDots :: String -> String

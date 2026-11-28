module Sfpurs.ExpressionLanguage.Lexer
  ( LexResult(..)
  , tokenize
  ) where

import Prelude
import Data.Maybe (Maybe(..))
import Sfpurs.ExpressionLanguage.Ast (StrList(..), SyntaxErr(..), Tok(..), TokList(..), revTokList)
import Sfpurs.ExpressionLanguage.Bytes (byteAt, byteLength, byteSlice, byteToCharStr, indexOfFrom, isInt64String, normalizeWs, parseFloatRaw, parseInt64)

data LexResult
  = LexOk TokList String
  | LexErr SyntaxErr

data BracketList
  = BNil
  | BCons Int Int BracketList

isDigit :: Int -> Boolean
isDigit b = b >= 48 && b <= 57

isIdentStart :: Int -> Boolean
isIdentStart b =
  (b >= 65 && b <= 90)
    || (b >= 97 && b <= 122)
    || b == 95
    || b >= 127

isIdentCont :: Int -> Boolean
isIdentCont b = isIdentStart b || isDigit b

isWordBoundary :: Int -> Boolean
isWordBoundary b = b == 32 || b == 40

scanLnum :: String -> Int -> Int -> Int
scanLnum expr len start =
  if start >= len || not (isDigit (byteAt start expr)) then -1
  else go (start + 1)
  where
  go i
    | i >= len = i
    | isDigit (byteAt i expr) = go (i + 1)
    | byteAt i expr == 95 && (i + 1) < len && isDigit (byteAt (i + 1) expr) = go (i + 2)
    | otherwise = i

matchNumberEnd :: String -> Int -> Int -> Int
matchNumberEnd expr len cursor =
  let
    b0 = byteAt cursor expr
    baseEnd =
      if b0 == 46 then
        scanLnum expr len (cursor + 1)
      else if isDigit b0 then
        let
          intEnd = scanLnum expr len cursor
        in
          if intEnd < len && byteAt intEnd expr == 46 && byteAt (intEnd + 1) expr /= 46 then
            let fracEnd = scanLnum expr len (intEnd + 1)
            in if fracEnd > 0 then fracEnd else intEnd + 1
          else intEnd
      else -1
  in
    if baseEnd < 0 then -1
    else
      let eb = byteAt baseEnd expr
      in
        if eb == 101 || eb == 69 then
          let
            sb = byteAt (baseEnd + 1) expr
            expStart = if sb == 43 || sb == 45 then baseEnd + 2 else baseEnd + 1
            expEnd = scanLnum expr len expStart
          in
            if expEnd > 0 then expEnd else baseEnd
        else baseEnd

parseNumberTok :: String -> Int -> Int -> Int -> Tok
parseNumberTok expr start end tokCur =
  scan start false false
  where
  scan i hasFloat hasUnder
    | i >= end =
        let
          cleaned =
            if hasUnder then stripUnderscores expr start end ""
            else byteSlice start end expr
        in
          if hasFloat || not (isInt64String cleaned) then TFloat (parseFloatRaw cleaned) tokCur
          else TInt (parseInt64 cleaned) tokCur
    | otherwise =
        let b = byteAt i expr
        in
          if b == 95 then scan (i + 1) hasFloat true
          else scan (i + 1) (hasFloat || b == 46 || b == 101 || b == 69) hasUnder

  stripUnderscores s i e acc
    | i >= e = acc
    | otherwise =
        let b = byteAt i s
        in
          if b == 95 then stripUnderscores s (i + 1) e acc
          else stripUnderscores s (i + 1) e (acc <> byteToCharStr b)

findStringEnd :: String -> Int -> Int -> Int -> Int
findStringEnd expr len quote start = go start
  where
  go i
    | i >= len = -1
    | otherwise =
        let b = byteAt i expr
        in
          if b == quote then i
          else if b == 92 then
            if (i + 1) >= len then -1 else go (i + 2)
          else go (i + 1)

hexVal :: Int -> Int
hexVal b
  | b >= 48 && b <= 57 = b - 48
  | b >= 65 && b <= 70 = b - 55
  | b >= 97 && b <= 102 = b - 87
  | otherwise = -1

isOctal :: Int -> Boolean
isOctal b = b >= 48 && b <= 55

stripCSlashes :: String -> Int -> Int -> String
stripCSlashes expr start end =
  let firstBs = indexOfFrom "\\" start expr
  in
    if firstBs < 0 || firstBs >= end then byteSlice start end expr
    else go start ""
  where
  go i acc
    | i >= end = acc
    | otherwise =
        let b = byteAt i expr
        in
          if b /= 92 || (i + 1) >= end then
            let
              scanPlain j
                | j >= end = j
                | byteAt j expr == 92 = j
                | otherwise = scanPlain (j + 1)
              runEnd = scanPlain (i + 1)
            in
              go runEnd (acc <> byteSlice i runEnd expr)
          else
            let n = byteAt (i + 1) expr
            in case n of
              110 -> go (i + 2) (acc <> "\n")
              114 -> go (i + 2) (acc <> "\r")
              116 -> go (i + 2) (acc <> "\t")
              118 -> go (i + 2) (acc <> byteToCharStr 11)
              102 -> go (i + 2) (acc <> byteToCharStr 12)
              97 -> go (i + 2) (acc <> byteToCharStr 7)
              98 -> go (i + 2) (acc <> byteToCharStr 8)
              120 ->
                let h1 = if (i + 2) < end then hexVal (byteAt (i + 2) expr) else -1
                in
                  if h1 < 0 then go (i + 2) (acc <> "x")
                  else
                    let h2 = if (i + 3) < end then hexVal (byteAt (i + 3) expr) else -1
                    in if h2 < 0 then go (i + 3) (acc <> byteToCharStr h1)
                       else go (i + 4) (acc <> byteToCharStr (h1 * 16 + h2))
              _ ->
                if isOctal n then
                  let
                    d1 = n - 48
                    b2 = if (i + 2) < end then byteAt (i + 2) expr else -1
                  in
                    if not (isOctal b2) then go (i + 2) (acc <> byteToCharStr d1)
                    else
                      let
                        d2 = b2 - 48
                        b3 = if (i + 3) < end then byteAt (i + 3) expr else -1
                      in
                        if not (isOctal b3) then go (i + 3) (acc <> byteToCharStr (d1 * 8 + d2))
                        else go (i + 4) (acc <> byteToCharStr (d1 * 64 + d2 * 8 + (b3 - 48)))
                else go (i + 2) (acc <> byteToCharStr n)

matchWordOp :: String -> Int -> Int -> String -> Int -> Boolean
matchWordOp expr len cursor word wlen =
  cursor + wlen < len
    && isWordBoundary (byteAt (cursor + wlen) expr)
    && byteSlice cursor (cursor + wlen) expr == word

data OpMatch
  = NoOp
  | OpHit String Int

matchOperator :: String -> Int -> Int -> Int -> OpMatch
matchOperator expr len cursor b0 =
  let
    prevOk = cursor == 0 || isWordBoundary (byteAt (cursor - 1) expr)
  in
    if prevOk && b0 >= 97 && b0 <= 122 then
      if b0 == 115 && matchWordOp expr len cursor "starts with" 11 then OpHit "starts with" 11
      else if b0 == 101 && matchWordOp expr len cursor "ends with" 9 then OpHit "ends with" 9
      else if b0 == 99 && matchWordOp expr len cursor "contains" 8 then OpHit "contains" 8
      else if b0 == 109 && matchWordOp expr len cursor "matches" 7 then OpHit "matches" 7
      else if b0 == 110 && matchWordOp expr len cursor "not in" 6 then OpHit "not in" 6
      else if b0 == 110 && matchWordOp expr len cursor "not" 3 then OpHit "not" 3
      else if b0 == 120 && matchWordOp expr len cursor "xor" 3 then OpHit "xor" 3
      else if b0 == 97 && matchWordOp expr len cursor "and" 3 then OpHit "and" 3
      else if b0 == 111 && matchWordOp expr len cursor "or" 2 then OpHit "or" 2
      else if b0 == 105 && matchWordOp expr len cursor "in" 2 then OpHit "in" 2
      else NoOp
    else
      case b0 of
        61 ->
          if byteAt (cursor + 1) expr == 61 then
            if byteAt (cursor + 2) expr == 61 then OpHit "===" 3 else OpHit "==" 2
          else NoOp
        33 ->
          if byteAt (cursor + 1) expr == 61 then
            if byteAt (cursor + 2) expr == 61 then OpHit "!==" 3 else OpHit "!=" 2
          else OpHit "!" 1
        124 -> if byteAt (cursor + 1) expr == 124 then OpHit "||" 2 else OpHit "|" 1
        38 -> if byteAt (cursor + 1) expr == 38 then OpHit "&&" 2 else OpHit "&" 1
        62 ->
          let b1 = byteAt (cursor + 1) expr
          in if b1 == 61 then OpHit ">=" 2 else if b1 == 62 then OpHit ">>" 2 else OpHit ">" 1
        60 ->
          let b1 = byteAt (cursor + 1) expr
          in if b1 == 61 then OpHit "<=" 2 else if b1 == 60 then OpHit "<<" 2 else OpHit "<" 1
        46 -> if byteAt (cursor + 1) expr == 46 then OpHit ".." 2 else NoOp
        42 -> if byteAt (cursor + 1) expr == 42 then OpHit "**" 2 else OpHit "*" 1
        94 -> OpHit "^" 1
        43 -> OpHit "+" 1
        45 -> OpHit "-" 1
        126 -> OpHit "~" 1
        47 -> OpHit "/" 1
        37 -> OpHit "%" 1
        _ -> NoOp

matchingClose :: Int -> Int
matchingClose b
  | b == 40 = 41
  | b == 91 = 93
  | b == 123 = 125
  | otherwise = -1

scanIdentEnd :: String -> Int -> Int -> Int
scanIdentEnd expr len start = go (start + 1)
  where
  go i
    | i < len && isIdentCont (byteAt i expr) = go (i + 1)
    | otherwise = i

mkErr :: String -> Int -> String -> SyntaxErr
mkErr message cursor expression =
  SyntaxErr message cursor expression Nothing SNil

-- | O(N) zero-array-copy pure tail-recursive byte scanner!
tokenize :: String -> LexResult
tokenize rawExpr =
  let expr = normalizeWs rawExpr
  in lexLoop expr (byteLength expr) 0 TNil BNil

lexLoop :: String -> Int -> Int -> TokList -> BracketList -> LexResult
lexLoop expr len cursor toks brackets
  | cursor >= len =
      case brackets of
        BCons openByte bCur _ ->
          LexErr (mkErr ("Unclosed \"" <> byteToCharStr openByte <> "\".") bCur expr)
        BNil ->
          LexOk (revTokList (TCons (TEof (cursor + 1)) toks) TNil) expr
  | otherwise =
      let b = byteAt cursor expr
      in
        if b == 32 then lexLoop expr len (cursor + 1) toks brackets
        else if (b >= 48 && b <= 57) || (b == 46 && isDigit (byteAt (cursor + 1) expr)) then
          let numEnd = matchNumberEnd expr len cursor
          in lexLoop expr len numEnd (TCons (parseNumberTok expr cursor numEnd (cursor + 1)) toks) brackets
        else if b == 40 || b == 91 || b == 123 then
          lexLoop expr len (cursor + 1) (TCons (TPunct (byteToCharStr b) (cursor + 1)) toks) (BCons b cursor brackets)
        else if b == 41 || b == 93 || b == 125 then
          case brackets of
            BNil ->
              LexErr (mkErr ("Unexpected \"" <> byteToCharStr b <> "\".") cursor expr)
            BCons openByte bCur restB ->
              if b /= matchingClose openByte then
                LexErr (mkErr ("Unclosed \"" <> byteToCharStr openByte <> "\".") bCur expr)
              else
                lexLoop expr len (cursor + 1) (TCons (TPunct (byteToCharStr b) (cursor + 1)) toks) restB
        else if b == 34 || b == 39 then
          let strEnd = findStringEnd expr len b (cursor + 1)
          in
            if strEnd >= 0 then
              lexLoop expr len (strEnd + 1) (TCons (TString (stripCSlashes expr (cursor + 1) strEnd) (cursor + 1)) toks) brackets
            else
              LexErr (mkErr ("Unexpected character \"" <> byteToCharStr b <> "\".") cursor expr)
        else if b == 47 && byteAt (cursor + 1) expr == 42 then
          let commentEnd = indexOfFrom "*/" (cursor + 2) expr
          in
            if commentEnd < 0 then
              LexErr (mkErr "Unclosed comment." cursor expr)
            else
              lexLoop expr len (commentEnd + 2) toks brackets
        else
          case matchOperator expr len cursor b of
            OpHit op opLen ->
              lexLoop expr len (cursor + opLen) (TCons (TOperator op (cursor + 1)) toks) brackets
            NoOp ->
              if b == 63 && byteAt (cursor + 1) expr == 46 then
                lexLoop expr len (cursor + 2) (TCons (TPunct "?." (cursor + 1)) toks) brackets
              else if b == 63 && byteAt (cursor + 1) expr == 63 then
                lexLoop expr len (cursor + 2) (TCons (TPunct "??" (cursor + 1)) toks) brackets
              else if b == 46 || b == 44 || b == 63 || b == 58 then
                lexLoop expr len (cursor + 1) (TCons (TPunct (byteToCharStr b) (cursor + 1)) toks) brackets
              else if isIdentStart b then
                let identEnd = scanIdentEnd expr len cursor
                in lexLoop expr len identEnd (TCons (TName (byteSlice cursor identEnd expr) (cursor + 1)) toks) brackets
              else
                LexErr (mkErr ("Unexpected character \"" <> byteToCharStr b <> "\".") cursor expr)

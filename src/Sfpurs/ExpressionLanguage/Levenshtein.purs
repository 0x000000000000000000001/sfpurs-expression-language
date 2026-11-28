module Sfpurs.ExpressionLanguage.Levenshtein
  ( levenshtein
  , findBestProposal
  ) where

import Prelude
import Control.Monad.ST as ST
import Data.Array as Array
import Data.Array.ST as STArray
import Data.Maybe (Maybe(..), fromMaybe)
import Sfpurs.ExpressionLanguage.Bytes (byteAt, byteLength)

-- | Exact byte-level Levenshtein distance matching PHP levenshtein($a, $b).
levenshtein :: String -> String -> Int
levenshtein a b =
  let
    la = byteLength a
    lb = byteLength b
  in
    if la == 0 then lb
    else if lb == 0 then la
    else ST.run do
      prev <- STArray.unsafeThaw (Array.range 0 lb)
      curr <- STArray.unsafeThaw (Array.replicate (lb + 1) 0)
      let
        outerLoop i
          | i >= la = STArray.peek lb prev <#> fromMaybe 0
          | otherwise = do
              _ <- STArray.poke 0 (i + 1) curr
              let ca = byteAt i a
              let
                innerLoop j
                  | j >= lb = pure unit
                  | otherwise = do
                      let cb = byteAt j b
                      let cost = if ca == cb then 0 else 1
                      del <- STArray.peek (j + 1) prev <#> fromMaybe 0
                      ins <- STArray.peek j curr <#> fromMaybe 0
                      sub <- STArray.peek j prev <#> fromMaybe 0
                      let m1 = min (del + 1) (ins + 1)
                      let m2 = min m1 (sub + cost)
                      _ <- STArray.poke (j + 1) m2 curr
                      innerLoop (j + 1)
              innerLoop 0
              let
                copyLoop k
                  | k > lb = pure unit
                  | otherwise = do
                      v <- STArray.peek k curr <#> fromMaybe 0
                      _ <- STArray.poke k v prev
                      copyLoop (k + 1)
              copyLoop 0
              outerLoop (i + 1)
      outerLoop 0

-- | Matches Symfony SyntaxError proposal logic: best candidate with distance < 3.
findBestProposal :: String -> Array String -> Maybe String
findBestProposal subject proposals =
  let
    len = Array.length proposals
    go i bestScore bestGuess
      | i >= len = if bestScore < 3 then bestGuess else Nothing
      | otherwise =
          case Array.index proposals i of
            Nothing -> if bestScore < 3 then bestGuess else Nothing
            Just prop ->
              let d = levenshtein subject prop
              in if d < bestScore then go (i + 1) d (Just prop)
                 else go (i + 1) bestScore bestGuess
  in
    go 0 1000000 Nothing

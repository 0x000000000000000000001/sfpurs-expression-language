module Sfpurs.ExpressionLanguage.Bytes
  ( byteLength
  , byteAt
  , byteSlice
  , indexOfFrom
  , normalizeWs
  , joinStrings
  , parseFloatRaw
  , formatPhpFloat
  , parseInt64
  , isInt64String
  , byteToCharStr
  ) where

-- | O(1) UTF-8 byte length (matches PHP strlen).
foreign import byteLength :: String -> Int

-- | O(1) unsigned byte value (0..255) at byte offset, or -1 if out of bounds.
foreign import byteAt :: Int -> String -> Int

-- | O(n) byte substring from start (inclusive) to end (exclusive).
foreign import byteSlice :: Int -> Int -> String -> String

-- | Find needle starting at byte offset; returns byte offset or -1 if not found.
foreign import indexOfFrom :: String -> Int -> String -> Int

-- | Replace \r, \n, \t, \v, \f with ASCII space (0x20), matching Symfony Lexer.
foreign import normalizeWs :: String -> String

-- | Linear-time string concatenation (implode / strings.Join).
foreign import joinStrings :: Array String -> String

-- | Parse a numeric literal (without underscores) as IEEE-754 float64.
foreign import parseFloatRaw :: String -> Number

-- | Format a float64 identically to PHP var_export($float, true).
foreign import formatPhpFloat :: Number -> String

-- | Parse a base-10 integer string (without underscores) into 64-bit Int.
foreign import parseInt64 :: String -> Int

-- | Check whether a base-10 digit string fits in a signed 64-bit integer.
foreign import isInt64String :: String -> Boolean

-- | Convert a single byte (0..255) into a 1-byte string.
foreign import byteToCharStr :: Int -> String

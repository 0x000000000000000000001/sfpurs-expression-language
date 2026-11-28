<?php

$exports['byteLength'] = function (string $s): int {
    return \strlen($s);
};

$exports['byteAt'] = function (int $i, string $s): int {
    return ($i >= 0 && $i < \strlen($s)) ? \ord($s[$i]) : -1;
};

$exports['byteSlice'] = function (int $start, int $end, string $s): string {
    if ($end <= $start) {
        return '';
    }
    return \substr($s, $start, $end - $start);
};

$exports['indexOfFrom'] = function (string $needle, int $from, string $s): int {
    if ($from < 0 || $from > \strlen($s)) {
        return -1;
    }
    $pos = \strpos($s, $needle, $from);
    return $pos === false ? -1 : $pos;
};

$exports['normalizeWs'] = function (string $s): string {
    return \str_replace(["\r", "\n", "\t", "\v", "\f"], ' ', $s);
};

$exports['joinStrings'] = function (array $parts): string {
    return \implode('', $parts);
};

$exports['parseFloatRaw'] = function (string $s): float {
    return (float) $s;
};

$exports['formatPhpFloat'] = function (float $n): string {
    return \var_export($n, true);
};

$exports['parseInt64'] = function (string $s): int {
    return (int) $s;
};

$exports['isInt64String'] = function (string $s): bool {
    return \is_int(0 + $s);
};

$exports['byteToCharStr'] = function (int $b): string {
    return \chr($b & 0xFF);
};

return $exports;

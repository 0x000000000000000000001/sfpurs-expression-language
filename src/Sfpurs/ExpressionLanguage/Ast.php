<?php

$exports['rtrimDots'] = function (string $s): string {
    return \rtrim($s, '.');
};

$exports['arrSnoc'] = function (string $s, array $a): array {
    $a[] = $s;
    return $a;
};

return $exports;

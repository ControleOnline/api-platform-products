<?php

namespace ControleOnline\Service\Inventory;

/** Parses the operator input of products:data:fix (api-platform-products#118). */
final class DataFixInput
{
    /** "<product>:<code>" with an 8-14 digit barcode. @return array{0:int,1:string}|null */
    public static function barcode(string $value): ?array
    {
        return preg_match('/^(\d+):(\d{8,14})$/', trim($value), $m) ? [(int) $m[1], $m[2]] : null;
    }

    /** "<product>:<inventory>:<quantity>". @return array{0:int,1:int,2:int}|null */
    public static function stock(string $value): ?array
    {
        return preg_match('/^(\d+):(\d+):(\d+)$/', trim($value), $m) ? [(int) $m[1], (int) $m[2], (int) $m[3]] : null;
    }

    /** "<product>:<new name>" (1-255 chars). @return array{0:int,1:string}|null */
    public static function name(string $value): ?array
    {
        if (!preg_match('/^(\d+):(.+)$/s', trim($value), $m)) {
            return null;
        }
        $name = trim($m[2]);

        return $name !== '' && mb_strlen($name) <= 255 ? [(int) $m[1], $name] : null;
    }
}

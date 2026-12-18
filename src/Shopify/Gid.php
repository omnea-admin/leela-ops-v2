<?php

namespace Leela\Ops\Shopify;

use Leela\Support\ValidationError;

/** Shopify global ids: gid://shopify/<Type>/<number>. */
final class Gid
{
    private const RE = '~^gid://shopify/([A-Za-z]+)/([1-9][0-9]*)$~';

    public static function is(mixed $value, ?string $type = null): bool
    {
        if (! is_string($value) || ! preg_match(self::RE, $value, $m)) {
            return false;
        }

        return $type === null || $m[1] === $type;
    }

    public static function type(string $gid): ?string
    {
        return preg_match(self::RE, $gid, $m) ? $m[1] : null;
    }

    /** From a REST payload id (number or numeric string), or null when it is not one. */
    public static function from(string $type, mixed $id): ?string
    {
        $text = is_int($id) ? (string) $id : (is_string($id) ? trim($id) : '');
        if (self::is($text, $type)) {
            return $text;
        }

        return preg_match('/^[1-9][0-9]*$/', $text) ? "gid://shopify/$type/$text" : null;
    }

    public static function assert(string $type, mixed $value): string
    {
        if (! self::is($value, $type)) {
            throw new ValidationError("Not a Shopify $type id: ".json_encode($value), 'shopify_gid', 'invalid_gid');
        }

        return $value;
    }
}

<?php

namespace App\Domain\Signing\Services;

use InvalidArgumentException;
use Normalizer;

/**
 * JSON canónico para firmar (subconjunto de RFC 8785): llaves ordenadas, texto en NFC, sin espacios, sin floats
 * (cantidades y dosis van como texto para que la firma no dependa de cómo se imprime un número).
 */
final class CanonicalJson
{
    public const PREFIX = 'HIS-DOC|v1|';

    public static function encode(array $data): string
    {
        return json_encode(self::normalize($data), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    public static function signable(array $data): string
    {
        return self::PREFIX.self::encode($data);
    }

    private static function normalize(mixed $v): mixed
    {
        if (is_array($v)) {
            if (array_is_list($v)) {
                return array_map([self::class, 'normalize'], $v);
            }
            ksort($v, SORT_STRING);

            return array_map([self::class, 'normalize'], $v);
        }
        if (is_float($v)) {
            throw new InvalidArgumentException('CanonicalJson no admite números con decimales; usa texto.');
        }
        if (is_string($v)) {
            return Normalizer::normalize($v, Normalizer::FORM_C) ?: $v;
        }

        return $v;
    }
}

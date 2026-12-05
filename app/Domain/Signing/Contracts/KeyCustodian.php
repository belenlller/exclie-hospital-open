<?php

namespace App\Domain\Signing\Contracts;

/** Envuelve/desenvuelve la llave de datos (DEK) del sobre de la e.firma. */
interface KeyCustodian
{
    /** @return array{0:string,1:string} [dek envuelta, referencia de la KEK] */
    public function wrap(#[\SensitiveParameter] string $dek): array;

    public function unwrap(string $wrapped, string $kekRef): string;
}

<?php

namespace App\Support\Manuals;

/**
 * Un manual (cuadernillo) de la zona «Entrenamiento», ya leído de su `manual.json`.
 *
 * Es un objeto de solo lectura: el contenido no se edita desde el sistema, se edita en el
 * repo. Ver `resources/manuales/README.md` para el porqué de esa decisión y para el esquema
 * completo del archivo.
 */
final class Manual
{
    /** Extensiones de captura admitidas (mismas que reconoce `generar-manual.py`). */
    public const MIME = [
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'webp' => 'image/webp',
        'svg' => 'image/svg+xml',
    ];

    /** Audiencia: lo ven los perfiles listados (más el administrador). */
    public const AUDIENCIA_PERFIL = 'perfil';

    /** Audiencia: lo ve CUALQUIER usuario autenticado (la hojita del checador). */
    public const AUDIENCIA_TODOS = 'todos';

    /**
     * @param  array<int, string>  $perfiles  slugs de `access_profiles`
     * @param  array<int, array>  $capitulos
     */
    public function __construct(
        public readonly string $slug,
        public readonly string $dir,
        public readonly string $titulo,
        public readonly string $subtitulo,
        public readonly string $audiencia,
        public readonly array $perfiles,
        public readonly string $resumen,
        public readonly array $flujo,
        public readonly string $version,
        public readonly bool $ejemplo,
        public readonly array $capitulos,
    ) {}

    /** ¿Es la hojita transversal que ve todo el mundo? */
    public function esTransversal(): bool
    {
        return $this->audiencia === self::AUDIENCIA_TODOS;
    }

    /** Ruta absoluta del PDF ya generado y commiteado (puede no existir todavía). */
    public function pdfPath(): string
    {
        return $this->dir . '/MANUAL-' . $this->slug . '.pdf';
    }

    public function pdfExists(): bool
    {
        return is_file($this->pdfPath());
    }

    /** Nombre con el que se descarga: legible para quien lo guarda en su computadora. */
    public function pdfFileName(): string
    {
        return 'MANUAL-' . $this->slug . '.pdf';
    }

    /**
     * Ruta de una captura, o null.
     *
     * 🔴 Solo se resuelven archivos DECLARADOS en `manual.json`. No se concatena lo que
     * venga en la URL con el directorio: un `..%2f..%2f.env` no llegaría a ninguna parte
     * porque el nombre pedido tiene que coincidir, carácter por carácter, con el de algún
     * capítulo. Es una lista blanca, no un saneamiento.
     */
    public function capturaPath(string $archivo): ?string
    {
        if ($archivo !== '' && in_array($archivo, $this->capturasDeclaradas(), true)) {
            $ruta = $this->dir . '/capturas/' . $archivo;

            return is_file($ruta) ? $ruta : null;
        }

        return null;
    }

    /** Tipo MIME de una captura declarada (para servirla sin adivinar). */
    public static function mimeDe(string $archivo): ?string
    {
        return self::MIME[strtolower(pathinfo($archivo, PATHINFO_EXTENSION))] ?? null;
    }

    /** Capturas declaradas que SÍ existen en disco (para validar en pruebas). */
    public function capturasDeclaradas(): array
    {
        $archivos = [];
        foreach ($this->capitulos as $cap) {
            $archivos[] = $cap['captura'] ?? null;
            // Los QR de los enlaces (p. ej. la guía de la demostración) también son capturas declaradas.
            foreach ($cap['enlaces'] ?? [] as $enlace) {
                $archivos[] = $enlace['qr'] ?? null;
            }
        }

        return array_values(array_filter($archivos));
    }

    /**
     * Forma que consume la pantalla. Los capítulos salen numerados desde el servidor:
     * el buscador tiene que poder decir «capítulo 3» y que la pantalla enseñe ese mismo 3.
     */
    public function toArray(bool $conCapitulos = true): array
    {
        $base = [
            'slug' => $this->slug,
            'titulo' => $this->titulo,
            'subtitulo' => $this->subtitulo,
            'audiencia' => $this->audiencia,
            'transversal' => $this->esTransversal(),
            'perfiles' => $this->perfiles,
            'resumen' => $this->resumen,
            'flujo' => $this->flujo,
            'version' => $this->version,
            'ejemplo' => $this->ejemplo,
            'capitulos_total' => count($this->capitulos),
            'pdf_disponible' => $this->pdfExists(),
            'url_web' => '/entrenamiento/' . $this->slug,
            'url_pdf' => '/entrenamiento/' . $this->slug . '/pdf',
        ];

        if (! $conCapitulos) {
            return $base;
        }

        $base['capitulos'] = [];
        foreach ($this->capitulos as $i => $cap) {
            $base['capitulos'][] = [
                'id' => $cap['id'] ?? 'cap-' . str_pad((string) ($i + 1), 2, '0', STR_PAD_LEFT),
                'numero' => $i + 1,
                'titulo' => $cap['titulo'] ?? '',
                'ruta' => $cap['ruta'] ?? '',
                'descripcion' => $cap['descripcion'] ?? '',
                'pasos' => array_values($cap['pasos'] ?? []),
                'captura' => ($cap['captura'] ?? null)
                    ? '/entrenamiento/' . $this->slug . '/captura/' . $cap['captura']
                    : null,
                'captura_pie' => $cap['captura_pie'] ?? '',
                'si_algo_sale_mal' => array_values($cap['si_algo_sale_mal'] ?? []),
                // Opcionales: tabla simple {columnas, filas} y enlaces {titulo, url, qr, nota} con su QR.
                'tabla' => isset($cap['tabla']['columnas']) ? [
                    'columnas' => array_values($cap['tabla']['columnas']),
                    'filas' => array_values($cap['tabla']['filas'] ?? []),
                ] : null,
                'enlaces' => array_values(array_map(fn ($e) => [
                    'titulo' => $e['titulo'] ?? '',
                    'url' => $e['url'] ?? '',
                    'nota' => $e['nota'] ?? '',
                    'qr' => ! empty($e['qr']) ? '/entrenamiento/' . $this->slug . '/captura/' . $e['qr'] : null,
                ], $cap['enlaces'] ?? [])),
            ];
        }

        return $base;
    }
}

<?php
declare(strict_types=1);

namespace App\Services;

use RuntimeException;

/**
 * Recepción de archivos subidos con una sola política para todo el CRM.
 *
 * Antes había 9 manejadores de subida con 4 políticas distintas: unos
 * revisaban el tipo real del archivo y otros solo la extensión, uno no tenía
 * límite de tamaño y otro guardaba fuera de uploads/. Esto los reemplaza.
 *
 * Reglas:
 *   - Extensión en lista blanca Y tipo MIME real (finfo) coherente con ella.
 *     Un .pdf que por dentro es un ejecutable se rechaza.
 *   - Tamaño máximo (15 MB por omisión).
 *   - Nombre en disco generado aquí: nunca se usa el nombre que manda el
 *     navegador (puede traer rutas, caracteres raros o colisionar).
 *   - Siempre dentro de ROOT/uploads/.
 */
final class Subidas
{
    public const MAX_BYTES = 15 * 1024 * 1024;

    /** Tipos permitidos por extensión. */
    private const MIME = [
        'pdf'  => ['application/pdf'],
        'jpg'  => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'png'  => ['image/png'],
        'webp' => ['image/webp'],
    ];

    /**
     * Valida y mueve un archivo de $_FILES a uploads/<carpeta>/.
     *
     * @param  array<string,mixed> $archivo     Entrada de $_FILES.
     * @param  string              $carpeta     Relativa a uploads/, p. ej. "pagos/15".
     * @param  string              $prefijo     Inicio del nombre en disco.
     * @param  list<string>        $extensiones Subconjunto de pdf, jpg, jpeg, png, webp.
     * @return array{nombre_archivo:string, nombre_original:string, ruta:string, ruta_absoluta:string}
     *         ruta: relativa a la raíz del proyecto ("uploads/pagos/15/…").
     *
     * @throws RuntimeException con un mensaje apto para mostrar al usuario.
     */
    public static function guardar(
        array $archivo,
        string $carpeta,
        string $prefijo,
        array $extensiones = ['pdf', 'jpg', 'jpeg', 'png'],
        int $maxBytes = self::MAX_BYTES,
    ): array {
        if (($archivo['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string) ($archivo['tmp_name'] ?? ''))) {
            throw new RuntimeException('No se recibió el archivo. Intenta subirlo de nuevo.');
        }

        $original = (string) ($archivo['name'] ?? '');
        $ext      = strtolower(pathinfo($original, PATHINFO_EXTENSION));

        if (!in_array($ext, $extensiones, true) || !isset(self::MIME[$ext])) {
            throw new RuntimeException('Formato no permitido. Usa: ' . strtoupper(implode(', ', $extensiones)) . '.');
        }

        if ((int) ($archivo['size'] ?? 0) <= 0 || (int) $archivo['size'] > $maxBytes) {
            throw new RuntimeException('El archivo supera el máximo de ' . rtrim(rtrim(number_format($maxBytes / 1048576, 1), '0'), '.') . ' MB.');
        }

        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file((string) $archivo['tmp_name']);
        if (!in_array($mime, self::MIME[$ext], true)) {
            throw new RuntimeException('El contenido del archivo no corresponde a un ' . strtoupper($ext) . '.');
        }

        $carpeta = trim(str_replace(['..', '\\'], ['', '/'], $carpeta), '/');
        $dir     = ROOT . '/uploads/' . $carpeta;

        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new RuntimeException('No se pudo preparar la carpeta del archivo.');
        }

        $prefijo = preg_replace('/[^a-z0-9_-]+/i', '_', $prefijo) ?: 'archivo';
        $nombre  = $prefijo . '_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.' . $ext;

        if (!move_uploaded_file((string) $archivo['tmp_name'], $dir . '/' . $nombre)) {
            throw new RuntimeException('No se pudo guardar el archivo.');
        }

        return [
            'nombre_archivo'  => $nombre,
            'nombre_original' => mb_substr(basename($original), 0, 250),
            'ruta'            => 'uploads/' . $carpeta . '/' . $nombre,
            'ruta_absoluta'   => $dir . '/' . $nombre,
        ];
    }
}

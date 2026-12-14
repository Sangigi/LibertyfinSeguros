<?php
declare(strict_types=1);

namespace App\Support;

use App\Models\EmpresaModel;
use App\Security\Tenant;

/**
 * Remitente y buzón de avisos de la empresa activa.
 *
 * Antes los avisos de leads iban a una dirección escrita en el código
 * (el correo de la marca anterior) sin importar de qué empresa era el lead. Ahora:
 *
 *   avisos()  correo_contacto de la empresa (tabla empresas); si no tiene,
 *             CONTACT_EMAIL de .env.php. Vacío = no se manda copia.
 *   nombre()  nombre de la empresa; si no hay contexto, el del producto.
 */
final class CorreoEmpresa
{
    /** @var array<int, array<string, mixed>|null> */
    private static array $cache = [];

    public static function avisos(): string
    {
        $correo = (string) (self::empresa()['correo_contacto'] ?? '');

        if (filter_var($correo, FILTER_VALIDATE_EMAIL)) {
            return $correo;
        }

        $global = contacto('correo');

        return filter_var($global, FILTER_VALIDATE_EMAIL) ? $global : '';
    }

    public static function nombre(): string
    {
        $nombre = trim((string) (self::empresa()['nombre'] ?? ''));

        return $nombre !== '' ? $nombre : CRM_MARCA;
    }

    /** @return array<string, mixed> */
    private static function empresa(): array
    {
        $id = Tenant::id();

        if ($id === null) {
            return [];
        }

        if (!array_key_exists($id, self::$cache)) {
            try {
                self::$cache[$id] = (new EmpresaModel())->find($id, ['id', 'nombre', 'correo_contacto']);
            } catch (\Throwable $e) {
                error_log('[CorreoEmpresa] ' . $e->getMessage());
                self::$cache[$id] = null;
            }
        }

        return self::$cache[$id] ?? [];
    }
}

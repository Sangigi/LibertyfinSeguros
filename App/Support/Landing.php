<?php
declare(strict_types=1);

namespace App\Support;

/**
 * Configuración de la conexión con la landing de Libertyfin y con el POS.
 *
 * La landing (libertyfin.com.mx) es la puerta de entrada comercial: ahí se
 * registran las agencias, entran con el inicio de sesión único y pagan. Habla
 * con el CRM igual que con Escuelas (SACI): SSO con código de un solo uso y
 * una API firmada con un secreto compartido.
 *
 *   LANDING_URL            raíz de la landing, con diagonal final.
 *   LANDING_CLIENTE        cómo se presenta la landing ('libertyfin').
 *   LANDING_SECRETO        secreto compartido con includes/seguros-config.php
 *                          de la landing (mínimo 32 caracteres; vacío = apagado).
 *   LANDING_VOLVER         direcciones a las que el SSO puede regresar,
 *                          separadas por coma. La landing manda la POSICIÓN
 *                          (v=0, v=1…), nunca la dirección.
 *   LANDING_COOKIE_DOMINIO dominio para el aviso lf_seguros (".libertyfin.com.mx");
 *                          vacío = no se deja aviso.
 *   COBRO_SECRETO          secreto con el que el POS firma "ya pagaron".
 *                          Distinto del de la landing: cada quien solo puede
 *                          hacer lo suyo.
 */
final class Landing
{
    public const SECRETO_MIN = 32;

    /** Ventana para la marca de tiempo de las peticiones firmadas, en segundos. */
    public const VENTANA_FIRMA = 300;

    public static function url(string $ruta = ''): string
    {
        $base = rtrim((string) (getenv('LANDING_URL') ?: 'https://libertyfin.com.mx/'), '/') . '/';
        return $base . ltrim($ruta, '/');
    }

    /**
     * El inicio de sesión único (/acceso/) con el diseño de Seguros. $aviso es
     * uno de los que conoce la landing: salio, vencida, entrada, clave,
     * inactiva, error. '' si la landing no está conectada: entonces el login
     * es el de aquí.
     */
    public static function acceso(string $aviso = ''): string
    {
        if (!self::activa()) {
            return '';
        }
        return self::url('acceso/?' . http_build_query(array_filter(['s' => 'seguros', 'aviso' => $aviso])));
    }

    /** Origen de la landing (https://libertyfin.com.mx), para la política de contenido. */
    public static function origen(): string
    {
        $u = parse_url(self::url());
        return isset($u['scheme'], $u['host'])
            ? $u['scheme'] . '://' . $u['host'] . (isset($u['port']) ? ':' . $u['port'] : '')
            : '';
    }

    public static function cliente(): string
    {
        return (string) (getenv('LANDING_CLIENTE') ?: 'libertyfin');
    }

    public static function secreto(): string
    {
        return (string) (getenv('LANDING_SECRETO') ?: '');
    }

    public static function cobroSecreto(): string
    {
        return (string) (getenv('COBRO_SECRETO') ?: '');
    }

    public static function activa(): bool
    {
        return strlen(self::secreto()) >= self::SECRETO_MIN;
    }

    public static function cobrosActivos(): bool
    {
        return strlen(self::cobroSecreto()) >= self::SECRETO_MIN;
    }

    /** @return list<string> */
    public static function volver(): array
    {
        $lista = array_map('trim', explode(',', (string) (getenv('LANDING_VOLVER') ?: '')));
        return array_values(array_filter($lista, static fn(string $u): bool => preg_match('#^https?://#i', $u) === 1));
    }

    public static function volverEn(int $indice): ?string
    {
        return self::volver()[$indice] ?? null;
    }

    public static function cookieDominio(): string
    {
        return (string) (getenv('LANDING_COOKIE_DOMINIO') ?: '');
    }

    /**
     * ¿La firma corresponde a esos datos y la marca de tiempo es reciente?
     * hash_equals: comparar con === tarda distinto según cuánto coincida.
     */
    public static function firmaValida(string $secreto, string $mensaje, string $firma, int $ts): bool
    {
        if (strlen($secreto) < self::SECRETO_MIN || $firma === '') {
            return false;
        }
        if (abs(time() - $ts) > self::VENTANA_FIRMA) {
            return false;
        }
        return hash_equals(hash_hmac('sha256', $mensaje, $secreto), $firma);
    }

    /**
     * Deja (o borra) el aviso "hay sesión en Seguros" para todo el dominio.
     * La landing lo usa para el salto silencioso: si lo ve y no tiene la
     * sesión de Seguros, pregunta sin formulario. No lleva datos: es un 1.
     */
    public static function avisoSesion(bool $hay): void
    {
        $dominio = self::cookieDominio();
        if ($dominio === '' || headers_sent()) {
            return;
        }
        setcookie('lf_seguros', $hay ? '1' : '', [
            'expires'  => $hay ? time() + 30 * 86400 : time() - 3600,
            'path'     => '/',
            'domain'   => $dominio,
            'secure'   => true,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }
}

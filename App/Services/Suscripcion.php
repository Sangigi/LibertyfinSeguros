<?php
declare(strict_types=1);

namespace App\Services;

use App\Security\Roles;
use App\Security\SessionManager;
use Database\Connection;
use DateTimeImmutable;
use PDO;

/**
 * El plan de cada agencia: prueba, pagado, vencido.
 *
 * Hay UN solo plan (PLAN_NOMBRE, PLAN_PRECIO al mes MÁS IVA, como todos los
 * precios de Libertyfin; pagando anual, PLAN_MESES_GRATIS_ANUAL meses gratis).
 * Lo que se cobra (monto) ya lleva el IVA. Una agencia que se
 * registra en la landing nace con PRUEBA_DIAS de prueba gratis; después paga
 * por meses. Las fechas son inclusivas: "hasta el 15" cubre todo el día 15.
 *
 *   prueba            dentro de la prueba gratis y sin pagos vigentes
 *   activa            con pagos que cubren hoy
 *   vencida           tuvo prueba o pagos y ya se acabaron → SOLO LECTURA
 *   sin_vencimiento   ninguna fecha puesta (empresas anteriores al cambio, o
 *                     de cortesía): funciona sin límite
 *
 * Solo lectura quiere decir: entran y ven todo, pero no pueden capturar. El
 * bloqueo vive en el front controller (public/index.php), que es por donde
 * pasa todo POST del sistema.
 */
final class Suscripcion
{
    public const PRUEBA          = 'prueba';
    public const ACTIVA          = 'activa';
    public const VENCIDA         = 'vencida';
    public const SIN_VENCIMIENTO = 'sin_vencimiento';

    public const ETIQUETAS = [
        self::PRUEBA          => 'En prueba',
        self::ACTIVA          => 'Pagada',
        self::VENCIDA         => 'Vencida (solo lectura)',
        self::SIN_VENCIMIENTO => 'Sin vencimiento',
    ];

    public const CLAVE_PLAN = 'seguros';

    /** @var array<int,array<string,mixed>> */
    private static array $cache = [];

    // ── El plan ───────────────────────────────────────────────────────────────

    public static function precio(): float
    {
        $p = (float) (getenv('PLAN_PRECIO') ?: 799);
        return $p > 0 ? round($p, 2) : 799.0;
    }

    public static function nombrePlan(): string
    {
        return (string) (getenv('PLAN_NOMBRE') ?: 'Libertyfin Seguros');
    }

    public static function diasPrueba(): int
    {
        $d = (int) (getenv('PRUEBA_DIAS') ?: 14);
        return max(1, min(90, $d));
    }

    /** Meses que no se cobran al pagar el año completo (la landing dice "2 meses gratis"). */
    public static function mesesGratisAnual(): int
    {
        $m = getenv('PLAN_MESES_GRATIS_ANUAL');
        return max(0, min(6, $m === false || $m === '' ? 2 : (int) $m));
    }

    /** Tasa de IVA en % que se suma al precio (PLAN_IVA; 0 = el precio ya lo incluye). */
    public static function iva(): float
    {
        $i = getenv('PLAN_IVA');
        return max(0.0, min(30.0, $i === false || $i === '' ? 16.0 : (float) $i));
    }

    /** Tope de usuarios de una agencia (0 = sin tope). */
    public static function maxUsuarios(): int
    {
        return max(0, (int) (getenv('PLAN_MAX_USUARIOS') ?: 0));
    }

    /**
     * Lo que se puede pagar de una vez. 'monto' es lo que se cobra, con IVA.
     *
     * @return array<string,array{meses:int,subtotal:float,iva:float,monto:float,nombre:string}>
     */
    public static function periodos(): array
    {
        $precio = self::precio();
        $tasa   = self::iva() / 100;
        $linea  = static function (int $meses, float $subtotal, string $nombre) use ($tasa): array {
            $subtotal = round($subtotal, 2);
            $iva      = round($subtotal * $tasa, 2);
            return ['meses' => $meses, 'subtotal' => $subtotal, 'iva' => $iva, 'monto' => round($subtotal + $iva, 2), 'nombre' => $nombre];
        };

        return [
            'mensual' => $linea(1, $precio, self::nombrePlan() . ' · mensual'),
            'anual'   => $linea(12, $precio * (12 - self::mesesGratisAnual()), self::nombrePlan() . ' · anual'),
        ];
    }

    /** @return array<string,mixed> para planes_publicos y el resumen */
    public static function plan(): array
    {
        return [
            'clave'              => self::CLAVE_PLAN,
            'nombre'             => self::nombrePlan(),
            'precio'             => self::precio(),          // al mes, SIN IVA (como lo enseña la landing)
            'iva'                => self::iva(),
            'meses_gratis_anual' => self::mesesGratisAnual(),
            'prueba_dias'        => self::diasPrueba(),
            'periodos'           => self::periodos(),
        ];
    }

    // ── Estado de una agencia ─────────────────────────────────────────────────

    /**
     * @param array<string,mixed> $empresa fila de `empresas` (al menos prueba_hasta y pagado_hasta)
     * @return array{estado:string,etiqueta:string,vence:?string,dias:?int,en_prueba:bool,prueba_hasta:?string,pagado_hasta:?string}
     */
    public static function estadoDe(array $empresa, ?DateTimeImmutable $hoy = null): array
    {
        $hoy    = ($hoy ?? new DateTimeImmutable('today'))->setTime(0, 0);
        $prueba = self::fecha($empresa['prueba_hasta'] ?? null);
        $pagado = self::fecha($empresa['pagado_hasta'] ?? null);

        if ($pagado !== null && $pagado >= $hoy) {
            $estado = self::ACTIVA;
            $vence  = $pagado;
        } elseif ($prueba !== null && $prueba >= $hoy) {
            $estado = self::PRUEBA;
            $vence  = $prueba;
        } elseif ($prueba !== null || $pagado !== null) {
            $estado = self::VENCIDA;
            $vence  = max(array_filter([$prueba, $pagado]));
        } else {
            $estado = self::SIN_VENCIMIENTO;
            $vence  = null;
        }

        return [
            'estado'       => $estado,
            'etiqueta'     => self::ETIQUETAS[$estado],
            'vence'        => $vence?->format('Y-m-d'),
            // Días que le quedan contando hoy: el último día es "1 día".
            'dias'         => ($vence !== null && $vence >= $hoy) ? (int) $hoy->diff($vence)->days + 1 : null,
            'en_prueba'    => $estado === self::PRUEBA,
            'prueba_hasta' => $prueba?->format('Y-m-d'),
            'pagado_hasta' => $pagado?->format('Y-m-d'),
        ];
    }

    /** @return array<string,mixed>|null fila de la empresa con su estado ya calculado */
    public static function deEmpresa(int $empresaId, bool $fresca = false): ?array
    {
        if (!$fresca && isset(self::$cache[$empresaId])) {
            return self::$cache[$empresaId];
        }

        // tenant-ok: la propia fila de empresas, por id
        $stmt = Connection::getConnection()->prepare(
            'SELECT id, nombre, correo_contacto, telefono, contacto_nombre, activo,
                    prueba_hasta, pagado_hasta, origen, ref_distribuidor, creado_en
             FROM empresas WHERE id = ? LIMIT 1'
        );
        $stmt->execute([$empresaId]);
        $fila = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($fila === false) {
            return null;
        }

        $fila['suscripcion'] = self::estadoDe($fila);

        return self::$cache[$empresaId] = $fila;
    }

    public static function soloLectura(?int $empresaId): bool
    {
        if ($empresaId === null || $empresaId <= 0) {
            return false;
        }
        try {
            $e = self::deEmpresa($empresaId);
        } catch (\Throwable $ex) {
            // Sin la columna (migración 011 pendiente) o sin base: no se bloquea.
            error_log('[Suscripcion] ' . $ex->getMessage());
            return false;
        }

        return $e !== null && $e['suscripcion']['estado'] === self::VENCIDA;
    }

    /**
     * ¿La sesión actual tiene prohibido escribir? El propietario nunca: puede
     * entrar a una agencia vencida a revisarla o corregirla.
     */
    public static function bloqueaEscritura(): bool
    {
        if (!SessionManager::isAuthenticated() || SessionManager::getRole() === Roles::PROPIETARIO) {
            return false;
        }

        return self::soloLectura(SessionManager::getEmpresaId());
    }

    /**
     * Corta la petición de una agencia vencida con un mensaje claro: JSON
     * para las pantallas que hablan por fetch, HTML para los formularios.
     */
    public static function rechazarEscritura(): never
    {
        http_response_code(402);

        $empresa = self::deEmpresa((int) SessionManager::getEmpresaId());
        $vence   = $empresa['suscripcion']['vence'] ?? null;
        $cuando  = $vence ? ' el ' . date('d/m/Y', strtotime($vence)) : '';
        $msg     = 'Tu plan venció' . $cuando . '. Puedes consultar tu información, pero para capturar '
                 . 'o modificar necesitas renovar.';
        $pagar   = \App\Support\Landing::url('acceso/seguros/?ir=pagar');
        $esDueno = SessionManager::getRole() === Roles::SUPERADMIN;

        $esJson = str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'json')
            || isset($_SERVER['HTTP_X_CSRF_TOKEN'])
            || ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest'
            || str_contains((string) ($_SERVER['CONTENT_TYPE'] ?? ''), 'json')
            || isset($_POST['accion']);

        if ($esJson) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode([
                'ok' => false, 'success' => false, 'solo_lectura' => true,
                'msg' => $msg, 'error' => $msg, 'pagar' => $esDueno ? $pagar : null,
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }

        header('Content-Type: text/html; charset=utf-8');
        $accion = $esDueno
            ? '<a href="' . htmlspecialchars($pagar) . '" style="display:inline-block;margin-top:12px;padding:10px 18px;background:#111110;color:#fff;text-decoration:none">Renovar mi plan</a>'
            : '<p>Pide a la persona que administra tu agencia que renueve el plan.</p>';
        echo '<!DOCTYPE html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
           . '<title>Plan vencido</title>'
           . '<div style="font-family:system-ui,sans-serif;max-width:520px;margin:12vh auto;padding:0 20px;line-height:1.6">'
           . '<h1 style="font-size:22px">Modo de solo lectura</h1><p>' . htmlspecialchars($msg) . '</p>'
           . $accion
           . '<p style="margin-top:24px"><a href="/" style="color:#555">Ir al inicio</a></p></div>';
        exit;
    }

    /** Fin de la prueba para una agencia que se registra hoy. */
    public static function finDePruebaNueva(?DateTimeImmutable $hoy = null): string
    {
        $hoy = ($hoy ?? new DateTimeImmutable('today'))->setTime(0, 0);
        return $hoy->modify('+' . (self::diasPrueba() - 1) . ' days')->format('Y-m-d');
    }

    // ── Pagos ─────────────────────────────────────────────────────────────────

    /**
     * Aplica un pago: suma $meses a partir de donde termine lo que ya tiene
     * (si paga durante la prueba, no pierde los días que le quedaban).
     *
     * @param array{cobro_id?:?int,origen:string,metodo?:?string,periodo?:?string,monto?:?float,referencia?:?string,registrado_por?:?int,nota?:?string} $d
     * @return array{pago_id:int,cubre_desde:string,cubre_hasta:string}
     */
    public static function aplicarPago(PDO $db, int $empresaId, int $meses, array $d, ?DateTimeImmutable $hoy = null): array
    {
        if ($meses < 1 || $meses > 36) {
            throw new \InvalidArgumentException('Meses fuera de rango.');
        }

        $hoy   = ($hoy ?? new DateTimeImmutable('today'))->setTime(0, 0);
        $mysql = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $propia = !$db->inTransaction();

        if ($propia) {
            $db->beginTransaction();
        }

        try {
            // FOR UPDATE: dos pagos al mismo tiempo no pueden partir de la misma fecha.
            // tenant-ok: la propia fila de empresas, por id
            $stmt = $db->prepare(
                'SELECT prueba_hasta, pagado_hasta FROM empresas WHERE id = ?' . ($mysql ? ' FOR UPDATE' : '')
            );
            $stmt->execute([$empresaId]);
            $e = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($e === false) {
                throw new \RuntimeException('La empresa no existe.');
            }

            $desde = $hoy;
            foreach (['pagado_hasta', 'prueba_hasta'] as $col) {
                $f = self::fecha($e[$col] ?? null);
                if ($f !== null && $f >= $desde) {
                    $desde = $f->modify('+1 day');
                }
            }
            $hasta = self::sumarMeses($desde, $meses)->modify('-1 day');

            $ins = $db->prepare(
                'INSERT INTO suscripcion_pagos
                    (empresa_id, cobro_id, origen, metodo, periodo, meses, monto, referencia,
                     cubre_desde, cubre_hasta, pagado_en, registrado_por, nota)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $ins->execute([
                $empresaId,
                $d['cobro_id'] ?? null,
                (string) $d['origen'],
                $d['metodo'] ?? null,
                $d['periodo'] ?? null,
                $meses,
                isset($d['monto']) ? round((float) $d['monto'], 2) : null,
                isset($d['referencia']) ? mb_substr((string) $d['referencia'], 0, 60) : null,
                $desde->format('Y-m-d'),
                $hasta->format('Y-m-d'),
                date('Y-m-d H:i:s'),
                $d['registrado_por'] ?? null,
                isset($d['nota']) ? mb_substr((string) $d['nota'], 0, 255) : null,
            ]);
            $pagoId = (int) $db->lastInsertId();

            // tenant-ok: la propia fila de empresas, por id
            $db->prepare('UPDATE empresas SET pagado_hasta = ?, aviso_suscripcion = NULL WHERE id = ?')
               ->execute([$hasta->format('Y-m-d'), $empresaId]);

            if ($propia) {
                $db->commit();
            }
        } catch (\Throwable $ex) {
            if ($propia && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $ex;
        }

        unset(self::$cache[$empresaId]);

        return ['pago_id' => $pagoId, 'cubre_desde' => $desde->format('Y-m-d'), 'cubre_hasta' => $hasta->format('Y-m-d')];
    }

    /** Pone la prueba hasta $hasta (Y-m-d). La usa el propietario desde su panel. */
    public static function fijarPrueba(PDO $db, int $empresaId, string $hasta): bool
    {
        $f = self::fecha($hasta);
        if ($f === null) {
            return false;
        }
        // tenant-ok: la propia fila de empresas, por id
        $ok = $db->prepare('UPDATE empresas SET prueba_hasta = ?, aviso_suscripcion = NULL WHERE id = ?')
                 ->execute([$f->format('Y-m-d'), $empresaId]);
        unset(self::$cache[$empresaId]);
        return $ok;
    }

    /** @return list<array<string,mixed>> los pagos de una agencia, del más reciente al más viejo */
    public static function pagosDe(int $empresaId, int $limite = 24): array
    {
        // tenant-ok: pagos de la suscripción, filtrados por la empresa pedida
        $stmt = Connection::getConnection()->prepare(
            'SELECT id, cobro_id, origen, metodo, periodo, meses, monto, referencia,
                    cubre_desde, cubre_hasta, pagado_en
             FROM suscripcion_pagos WHERE empresa_id = ?
             ORDER BY pagado_en DESC, id DESC LIMIT ' . max(1, min(200, $limite))
        );
        $stmt->execute([$empresaId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    // ── Fechas ────────────────────────────────────────────────────────────────

    /**
     * Suma meses sin el brinco de PHP: 31 de enero + 1 mes es 28 (o 29) de
     * febrero, no 3 de marzo.
     */
    public static function sumarMeses(DateTimeImmutable $d, int $meses): DateTimeImmutable
    {
        $y = (int) $d->format('Y');
        $m = (int) $d->format('n') + $meses;
        $y += intdiv($m - 1, 12);
        $m  = (($m - 1) % 12) + 1;
        $ultimo = (int) (new DateTimeImmutable(sprintf('%04d-%02d-01', $y, $m)))->format('t');
        $dia = min((int) $d->format('j'), $ultimo);

        return new DateTimeImmutable(sprintf('%04d-%02d-%02d', $y, $m, $dia));
    }

    private static function fecha(mixed $v): ?DateTimeImmutable
    {
        if ($v === null || $v === '' || !preg_match('/^\d{4}-\d{2}-\d{2}/', (string) $v)) {
            return null;
        }
        $f = DateTimeImmutable::createFromFormat('!Y-m-d', substr((string) $v, 0, 10));
        return $f === false ? null : $f;
    }

    /** Para pruebas: olvida lo leído en esta petición. */
    public static function olvidar(): void
    {
        self::$cache = [];
    }
}

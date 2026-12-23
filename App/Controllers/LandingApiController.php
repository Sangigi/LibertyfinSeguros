<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Models\AgentModel;
use App\Security\RateLimiter;
use App\Security\SecurityLogger;
use App\Services\AltaAgencia;
use App\Services\BienvenidaCorreo;
use App\Services\CuentaLanding;
use App\Services\LoginService;
use App\Services\Suscripcion;
use App\Support\Landing;
use Database\Connection;
use PDO;

/**
 * POST /api/landing?action=…  — la API que usa la landing de Libertyfin.
 *
 * Mismo contrato que Escuelas (SACI), para que la landing trate a Seguros
 * igual: JSON de entrada y de salida, siempre con 'success'.
 *
 * SIN SESIÓN, FIRMADAS con LANDING_SECRETO (hmac sha256, marca de tiempo de
 * ±5 minutos):
 *   planes_publicos    el plan y su precio (no lleva firma: es público)
 *   registro_landing   prueba gratis          firma: cliente.correo.ts
 *   cuenta_login       login único de /acceso firma: cliente.correo.ts
 *   cuenta_elegir      la agencia elegida     firma: cliente.codigo.ts
 *   sso_canjear        código SSO → token     firma: cliente.codigo.ts
 *
 * CON TOKEN DE CUENTA (Authorization: Bearer …):
 *   cuenta_resumen     agencia, plan, vencimiento y pagos
 *   cuenta_cobro       orden de cobro para pagar con el POS (solo el administrador)
 *   cuenta_entrada     código de un minuto para entrar al CRM sin contraseña
 *   cuenta_cerrar      revoca el token
 *
 * FIRMADA con COBRO_SECRETO (la llama el POS, no la landing):
 *   cobro_confirmar    "ya pagaron": aplica los meses  firma: cobro.id.token.referencia.monto.ts
 */
final class LandingApiController
{
    private const MAX_FALLOS_CORREO = 5;
    private const MAX_FALLOS_IP     = 30;
    private const VENTANA           = 900;

    /** Órdenes de cobro por agencia en un día: más que esto es un bucle o un abuso. */
    private const MAX_COBROS_DIA = 15;

    public static function handle(): void
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');

        $accion = (string) ($_GET['action'] ?? '');
        $datos  = json_decode((string) file_get_contents('php://input'), true);
        $datos  = is_array($datos) ? $datos : [];

        try {
            match ($accion) {
                'planes_publicos'  => self::planesPublicos(),
                'registro_landing' => self::registro($datos),
                'cuenta_login'     => self::login($datos),
                'cuenta_elegir'    => self::canjear($datos, CuentaLanding::ELEGIR),
                'sso_canjear'      => self::canjear($datos, CuentaLanding::SSO),
                'cuenta_resumen'   => self::resumen(),
                'cuenta_cobro'     => self::cobro($datos),
                'cuenta_entrada'   => self::entrada(),
                'cuenta_cerrar'    => self::cerrar(),
                'cobro_confirmar'  => self::confirmarCobro($datos),
                default            => self::responder(404, ['success' => false, 'error' => 'Acción desconocida.']),
            };
        } catch (\Throwable $e) {
            error_log('[LandingApi] ' . $accion . ': ' . $e->getMessage());
            self::responder(500, ['success' => false, 'error' => 'Error interno. Intenta en un momento.']);
        }
    }

    // ── Públicas ──────────────────────────────────────────────────────────────

    private static function planesPublicos(): never
    {
        self::responder(200, [
            'success'     => true,
            'planes'      => [Suscripcion::plan()],
            'prueba_dias' => Suscripcion::diasPrueba(),
        ]);
    }

    private static function registro(array $d): never
    {
        $correo = mb_strtolower(trim((string) ($d['contacto_email'] ?? '')));
        self::exigirFirma(Landing::secreto(), Landing::cliente() . '.' . $correo, $d);

        $r = AltaAgencia::registrar([
            'nombre'   => (string) ($d['contacto_nombre'] ?? ''),
            'correo'   => $correo,
            'telefono' => (string) ($d['contacto_tel'] ?? ''),
            'agencia'  => (string) ($d['agencia'] ?? $d['colegio'] ?? ''),
            'ref'      => (string) ($d['ref'] ?? ''),
        ], self::ipVisitante($d));

        self::responder($r['success'] ? 200 : (($r['codigo'] ?? '') === 'tope' ? 429 : 422), $r);
    }

    private static function login(array $d): never
    {
        $correo = mb_strtolower(trim((string) ($d['email'] ?? '')));
        self::exigirFirma(Landing::secreto(), Landing::cliente() . '.' . $correo, $d);

        $ip = self::ipVisitante($d);

        if (RateLimiter::tooManyAttempts('*landing*', $ip, self::MAX_FALLOS_IP, self::VENTANA)
            || RateLimiter::tooManyAttempts('landing:' . $correo, $ip, self::MAX_FALLOS_CORREO, self::VENTANA)) {
            self::responder(429, ['success' => false, 'error' => 'Demasiados intentos. Espera unos minutos.', 'codigo' => 'tope']);
        }

        $r = (new LoginService(new AgentModel()))->intentar($correo, (string) ($d['password'] ?? ''));

        $agente = $r['estado'] === 'ok' ? CuentaLanding::agente((int) $r['agente']['id']) : null;

        // La contraseña abrió varias cuentas. Desde la landing solo cuentan
        // las de agencia (el propietario no entra por aquí): si queda una, es
        // esa; si quedan varias agencias, la landing pregunta a cuál y la
        // pide con cuenta_elegir (un código por agencia, de un solo uso).
        if ($r['estado'] === 'elegir_empresa') {
            $deAgencia = [];
            foreach ($r['cuentas'] as $c) {
                $a = CuentaLanding::agente((int) $c['id']);
                if ($a !== null && CuentaLanding::puedeEntrar($a)) {
                    $deAgencia[] = $a;
                }
            }
            if (count($deAgencia) > 1) {
                RateLimiter::clear('landing:' . $correo, $ip);
                self::responder(409, [
                    'success' => false,
                    'codigo'  => 'varias',
                    'error'   => 'Tu correo tiene cuenta en varias agencias. Entra directo en ' . url('/?local=1') . '.',
                    'cuentas' => array_map(static fn(array $a): array => [
                        'codigo' => CuentaLanding::emitirCodigo((int) $a['id'], CuentaLanding::ELEGIR, Landing::cliente(), !empty($d['recordar'])),
                        'nombre' => (string) $a['empresa_nombre'],
                        'rol'    => \App\Security\Roles::etiqueta((string) $a['rol']),
                    ], $deAgencia),
                ]);
            }
            $agente = $deAgencia[0] ?? null;
        }

        if ($agente === null || !CuentaLanding::puedeEntrar($agente)) {
            RateLimiter::hit('landing:' . $correo, $ip, self::VENTANA);
            RateLimiter::hit('*landing*', $ip, self::VENTANA);
            SecurityLogger::log('landing_login_fallido', ['estado' => $r['estado']]);
            self::responder(401, [
                'success' => false,
                'codigo'  => $r['estado'] === 'inactivo' ? 'inactivo' : 'invalido',
                'error'   => $r['estado'] === 'inactivo'
                    ? 'Tu cuenta o tu agencia están desactivadas.'
                    : 'Correo o contraseña incorrectos.',
            ]);
        }

        RateLimiter::clear('landing:' . $correo, $ip);
        SecurityLogger::log('landing_login_ok', ['agente_id' => (int) $agente['id']]);

        $t = CuentaLanding::emitirToken((int) $agente['id'], Landing::cliente(), !empty($d['recordar']));
        self::responder(200, self::cuenta($agente, $t));
    }

    /** Un código de un solo uso ('sso' o 'elegir') por el token de esa cuenta. */
    private static function canjear(array $d, string $tipo): never
    {
        $codigo = (string) ($d['codigo'] ?? '');
        self::exigirFirma(Landing::secreto(), Landing::cliente() . '.' . $codigo, $d);

        $canje  = CuentaLanding::canjearCodigo($codigo, $tipo, Landing::cliente());
        $agente = $canje ? CuentaLanding::agente($canje['agente_id']) : null;

        if ($agente === null || !CuentaLanding::puedeEntrar($agente)) {
            self::responder(401, ['success' => false, 'error' => 'La entrada ya no es válida. Vuelve a intentarlo.']);
        }

        $t = CuentaLanding::emitirToken((int) $agente['id'], Landing::cliente(), $canje['recordar']);
        self::responder(200, self::cuenta($agente, $t));
    }

    // ── Con token de cuenta ───────────────────────────────────────────────────

    private static function resumen(): never
    {
        $agente  = self::exigirToken();
        $empresa = Suscripcion::deEmpresa((int) $agente['empresa_id'], true);
        $dueno   = CuentaLanding::esDueno($agente);

        self::responder(200, [
            'success'     => true,
            'es_dueno'    => $dueno,
            'user'        => self::usuario($agente),
            'empresa'     => ['id' => (int) $empresa['id'], 'nombre' => (string) $empresa['nombre']],
            'plan'        => Suscripcion::plan() + ['estado' => $empresa['suscripcion']['estado']],
            'suscripcion' => $empresa['suscripcion'],
            'pagos'       => $dueno ? Suscripcion::pagosDe((int) $empresa['id']) : [],
        ]);
    }

    private static function cobro(array $d): never
    {
        $agente = self::exigirToken();

        if (!CuentaLanding::esDueno($agente)) {
            self::responder(403, ['success' => false, 'error' => 'Solo quien administra la agencia puede pagar el plan.']);
        }

        $periodo  = (string) ($d['periodo'] ?? 'mensual');
        $periodos = Suscripcion::periodos();
        if (!isset($periodos[$periodo])) {
            self::responder(422, ['success' => false, 'error' => 'Elige un periodo válido.']);
        }

        $empresaId = (int) $agente['empresa_id'];
        $p   = $periodos[$periodo];
        $db  = Connection::getConnection();

        // Una orden pendiente igual y reciente se reutiliza: recargar la página
        // de pago no debe dejar una fila nueva cada vez.
        // tenant-ok: órdenes de cobro de la agencia del token
        $previa = $db->prepare(
            "SELECT id, token FROM suscripcion_cobros
              WHERE empresa_id = ? AND periodo = ? AND monto = ? AND estado = 'por_pagar' AND creado_en > ?
              ORDER BY id DESC LIMIT 1"
        );
        $previa->execute([$empresaId, $periodo, $p['monto'], date('Y-m-d H:i:s', time() - 2 * 86400)]);
        $fila = $previa->fetch(PDO::FETCH_ASSOC);

        if ($fila === false) {
            $hoy = $db->prepare('SELECT COUNT(*) FROM suscripcion_cobros WHERE empresa_id = ? AND creado_en > ?');
            $hoy->execute([$empresaId, date('Y-m-d H:i:s', time() - 86400)]);
            if ((int) $hoy->fetchColumn() >= self::MAX_COBROS_DIA) {
                self::responder(429, ['success' => false, 'error' => 'Demasiados intentos de pago hoy. Escríbenos y te ayudamos.']);
            }

            $token = bin2hex(random_bytes(16));
            $db->prepare(
                'INSERT INTO suscripcion_cobros (empresa_id, token, periodo, meses, monto, estado, solicitado_por, creado_en)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([$empresaId, $token, $periodo, $p['meses'], $p['monto'], 'por_pagar', (int) $agente['id'], date('Y-m-d H:i:s')]);
            $fila = ['id' => (int) $db->lastInsertId(), 'token' => $token];
        }

        self::responder(200, [
            'success' => true,
            'cobro'   => [
                'id'          => (int) $fila['id'],
                'token'       => (string) $fila['token'],
                'periodo'     => $periodo,
                'meses'       => $p['meses'],
                'monto'       => $p['monto'],
                'descripcion' => $p['nombre'],
                'correo'      => (string) $agente['correo'],
                'contacto'    => trim($agente['nombre'] . ' ' . $agente['apellido']),
                'empresa'     => (string) $agente['empresa_nombre'],
            ],
        ]);
    }

    private static function entrada(): never
    {
        $agente = self::exigirToken();
        $codigo = CuentaLanding::emitirCodigo((int) $agente['id'], CuentaLanding::ENTRADA, Landing::cliente(), $agente['token_recordar']);

        self::responder(200, ['success' => true, 'codigo' => $codigo, 'url' => url('/entrar') . '#c=' . $codigo]);
    }

    private static function cerrar(): never
    {
        CuentaLanding::revocarToken(self::bearer());
        self::responder(200, ['success' => true]);
    }

    // ── Del POS ───────────────────────────────────────────────────────────────

    private static function confirmarCobro(array $d): never
    {
        $id    = (int) ($d['cobro_id'] ?? 0);
        $token = (string) ($d['token'] ?? '');
        $ref   = mb_substr(trim((string) ($d['referencia'] ?? '')), 0, 60);
        $monto = round((float) ($d['monto'] ?? 0), 2);

        self::exigirFirma(
            Landing::cobroSecreto(),
            'cobro.' . $id . '.' . $token . '.' . $ref . '.' . number_format($monto, 2, '.', ''),
            $d
        );

        $db = Connection::getConnection();
        // tenant-ok: la orden se identifica por id + token secreto
        $sel = $db->prepare('SELECT * FROM suscripcion_cobros WHERE id = ? LIMIT 1');
        $sel->execute([$id]);
        $c = $sel->fetch(PDO::FETCH_ASSOC);

        if ($c === false || !hash_equals((string) $c['token'], $token)) {
            self::responder(404, ['success' => false, 'error' => 'Orden de cobro desconocida.']);
        }

        if ($c['estado'] === 'pagado') {
            // El POS reintenta: la segunda vez se contesta lo mismo, sin aplicar nada.
            self::responder(200, ['success' => true, 'ya_aplicado' => true] + self::pagoDeCobro($db, $id));
        }
        if ($c['estado'] !== 'por_pagar') {
            self::responder(409, ['success' => false, 'error' => 'La orden de cobro está ' . $c['estado'] . '.']);
        }
        if ($monto + 0.01 < (float) $c['monto']) {
            error_log(sprintf('[LandingApi] cobro #%d: pagaron %.2f de %.2f · ref %s · revisar a mano', $id, $monto, (float) $c['monto'], $ref));
            self::responder(422, ['success' => false, 'codigo' => 'monto', 'error' => 'El monto pagado no cubre la orden.']);
        }

        $db->beginTransaction();
        try {
            $upd = $db->prepare(
                "UPDATE suscripcion_cobros SET estado = 'pagado', pagado_en = ?, referencia = ?, metodo = ?
                  WHERE id = ? AND estado = 'por_pagar'"
            );
            $upd->execute([date('Y-m-d H:i:s'), $ref, mb_substr((string) ($d['metodo'] ?? ''), 0, 16) ?: null, $id]);

            if ($upd->rowCount() !== 1) {
                // Otra llamada ganó: ya está aplicado.
                $db->rollBack();
                self::responder(200, ['success' => true, 'ya_aplicado' => true] + self::pagoDeCobro($db, $id));
            }

            $pago = Suscripcion::aplicarPago($db, (int) $c['empresa_id'], (int) $c['meses'], [
                'cobro_id'   => $id,
                'origen'     => 'pos',
                'metodo'     => mb_substr((string) ($d['metodo'] ?? ''), 0, 16) ?: null,
                'periodo'    => (string) $c['periodo'],
                'monto'      => $monto,
                'referencia' => $ref,
            ]);
            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }

        SecurityLogger::log('suscripcion_pago', ['empresa_id' => (int) $c['empresa_id'], 'cobro_id' => $id, 'hasta' => $pago['cubre_hasta']]);
        self::recibo((int) $c['empresa_id'], (int) ($c['solicitado_por'] ?? 0), $pago + ['monto' => $monto, 'referencia' => $ref]);

        self::responder(200, ['success' => true, 'cubre_desde' => $pago['cubre_desde'], 'cubre_hasta' => $pago['cubre_hasta']]);
    }

    /** @return array{cubre_desde?:string,cubre_hasta?:string} */
    private static function pagoDeCobro(PDO $db, int $cobroId): array
    {
        $s = $db->prepare('SELECT cubre_desde, cubre_hasta FROM suscripcion_pagos WHERE cobro_id = ? LIMIT 1');
        $s->execute([$cobroId]);
        $f = $s->fetch(PDO::FETCH_ASSOC);
        return $f ? ['cubre_desde' => (string) $f['cubre_desde'], 'cubre_hasta' => (string) $f['cubre_hasta']] : [];
    }

    private static function recibo(int $empresaId, int $agenteId, array $pago): void
    {
        try {
            $empresa = Suscripcion::deEmpresa($empresaId, true);
            $agente  = $agenteId > 0 ? CuentaLanding::agente($agenteId) : null;
            $correo  = (string) ($agente['correo'] ?? $empresa['correo_contacto'] ?? '');
            if (filter_var($correo, FILTER_VALIDATE_EMAIL)) {
                BienvenidaCorreo::recibo(
                    $empresaId,
                    $correo,
                    trim((string) ($agente['nombre'] ?? $empresa['contacto_nombre'] ?? '')),
                    (string) ($empresa['nombre'] ?? ''),
                    $pago
                );
            }
        } catch (\Throwable $e) {
            // El pago ya quedó aplicado: que falle el recibo no lo deshace.
            error_log('[LandingApi] recibo: ' . $e->getMessage());
        }
    }

    // ── Piezas ────────────────────────────────────────────────────────────────

    /** @return array<string,mixed> la forma de SACI: success, user (con token), es_dueno, sesion */
    private static function cuenta(array $agente, array $t): array
    {
        return [
            'success'  => true,
            'user'     => ['token' => $t['token']] + self::usuario($agente),
            'es_dueno' => CuentaLanding::esDueno($agente),
            'sesion'   => ['recordar' => $t['recordar'], 'expira' => $t['expira']],
        ];
    }

    /** @return array<string,mixed> */
    private static function usuario(array $agente): array
    {
        return [
            'id'         => (int) $agente['id'],
            'nombre'     => trim($agente['nombre'] . ' ' . $agente['apellido']),
            'email'      => (string) $agente['correo'],
            'rol'        => (string) $agente['rol'],
            'empresa_id' => (int) $agente['empresa_id'],
            'empresa'    => (string) $agente['empresa_nombre'],
        ];
    }

    private static function exigirFirma(string $secreto, string $base, array $d): void
    {
        if (strlen($secreto) < Landing::SECRETO_MIN) {
            self::responder(503, ['success' => false, 'error' => 'La conexión con Libertyfin no está configurada.']);
        }
        if (($d['cliente'] ?? Landing::cliente()) !== Landing::cliente()) {
            self::responder(403, ['success' => false, 'error' => 'Cliente desconocido.']);
        }

        $ts = (int) ($d['ts'] ?? 0);
        if (!Landing::firmaValida($secreto, $base . '.' . $ts, (string) ($d['firma'] ?? ''), $ts)) {
            SecurityLogger::log('landing_firma_invalida', ['accion' => (string) ($_GET['action'] ?? '')]);
            self::responder(403, ['success' => false, 'error' => 'Firma inválida.']);
        }
    }

    /** @return array<string,mixed> el agente del token, o responde 401 */
    private static function exigirToken(): array
    {
        $agente = Landing::activa() ? CuentaLanding::agenteDeToken(self::bearer(), Landing::cliente()) : null;
        if ($agente === null) {
            self::responder(401, ['success' => false, 'error' => 'Tu sesión terminó. Vuelve a entrar.']);
        }
        return $agente;
    }

    private static function bearer(): string
    {
        $h = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
        if ($h === '' && function_exists('getallheaders')) {
            foreach ((array) getallheaders() as $k => $v) {
                if (strcasecmp((string) $k, 'Authorization') === 0) {
                    $h = (string) $v;
                }
            }
        }
        return preg_match('/^Bearer\s+([a-f0-9]{64})$/i', trim($h), $m) ? strtolower($m[1]) : '';
    }

    /**
     * La IP de quien está en la landing (la manda firmada la landing). Si no
     * viene, la de la conexión, que es la del servidor de la landing.
     */
    private static function ipVisitante(array $d): string
    {
        $ip = (string) ($d['ip'] ?? '');
        return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : SecurityLogger::clientIp();
    }

    private static function responder(int $codigo, array $cuerpo): never
    {
        http_response_code($codigo);
        echo json_encode($cuerpo, JSON_UNESCAPED_UNICODE);
        exit;
    }
}

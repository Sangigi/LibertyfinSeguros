<?php
declare(strict_types=1);

namespace App\Services;

/**
 * Correos del ciclo de la suscripción: bienvenida con la prueba, recibo de
 * pago y avisos de vencimiento. También el de "¿Olvidaste tu contraseña?".
 *
 * La bienvenida sale en el momento (como InvitacionCorreo): la landing está
 * esperando para decirle a la persona si el correo salió. Los demás van por
 * la cola (MailQueue).
 */
final class BienvenidaCorreo
{
    /** Bienvenida a la prueba gratis, con el enlace para crear la contraseña. */
    public static function prueba(string $correo, string $nombre, string $agencia, string $enlace, string $pruebaHasta): bool
    {
        try {
            $mail = MailService::buildMailer();
            $mail->addAddress($correo, $nombre);
            $mail->Subject = 'Tu prueba de ' . Suscripcion::nombrePlan() . ' está lista';
            $mail->Body    = self::marco(
                self::saludo($nombre)
                . '<p>Ya creamos la cuenta de <strong>' . self::h($agencia) . '</strong> en ' . self::h(Suscripcion::nombrePlan())
                . '. Tienes ' . Suscripcion::diasPrueba() . ' días de prueba gratis, hasta el <strong>'
                . self::h(self::fecha($pruebaHasta)) . '</strong>, con todo incluido.</p>'
                . '<p>Para entrar, crea tu contraseña aquí:</p>'
                . self::boton($enlace, 'Crear mi contraseña')
                . '<p style="font-size:13px;color:#475569">El enlace sirve una sola vez y vence en '
                . \App\Models\InvitacionModel::VIGENCIA_DIAS . ' días. Si no te registraste, ignora este correo.</p>'
                . '<p style="font-size:12px;color:#94a3b8;word-break:break-all">' . self::h($enlace) . '</p>'
            );
            $mail->AltBody = "Ya creamos la cuenta de {$agencia}. Tu prueba gratis dura hasta el "
                . self::fecha($pruebaHasta) . ".\n\nCrea tu contraseña aquí:\n{$enlace}\n";
            $mail->send();
            return true;
        } catch (\Throwable $e) {
            // Sin el enlace en el log: lleva el token en claro.
            error_log('[BienvenidaCorreo] No se pudo enviar a ' . $correo . ': ' . $e->getMessage());
            return false;
        }
    }

    /** Recibo de un pago aplicado. */
    public static function recibo(int $empresaId, string $correo, string $nombre, string $agencia, array $pago): void
    {
        $monto = isset($pago['monto']) ? '$' . number_format((float) $pago['monto'], 2) : '—';
        $cuerpo = self::marco(
            self::saludo($nombre)
            . '<p>Recibimos tu pago de <strong>' . self::h($monto) . '</strong> por ' . self::h(Suscripcion::nombrePlan())
            . ' para <strong>' . self::h($agencia) . '</strong>.</p>'
            . '<p>Tu plan queda cubierto del ' . self::h(self::fecha((string) $pago['cubre_desde']))
            . ' al <strong>' . self::h(self::fecha((string) $pago['cubre_hasta'])) . '</strong>.</p>'
            . (!empty($pago['referencia']) ? '<p style="font-size:13px;color:#475569">Referencia: ' . self::h((string) $pago['referencia']) . '</p>' : '')
            . '<p>¡Gracias!</p>'
        );
        MailQueue::push($correo, $nombre, 'Recibimos tu pago · ' . Suscripcion::nombrePlan(), $cuerpo, null, 3, $empresaId);
    }

    /**
     * Aviso de vencimiento.
     * $tipo: 'prueba_pronto' | 'prueba_vencida' | 'plan_pronto' | 'plan_vencido'
     */
    public static function aviso(int $empresaId, string $correo, string $nombre, string $agencia, string $tipo, string $vence, string $pagar): void
    {
        $fecha   = self::h(self::fecha($vence));
        $agencia = self::h($agencia);
        [$asunto, $texto] = match ($tipo) {
            'prueba_pronto'  => ['Tu prueba termina pronto', "Tu prueba gratis de <strong>{$agencia}</strong> termina el <strong>{$fecha}</strong>. Contrata tu plan para seguir capturando sin interrupciones."],
            'prueba_vencida' => ['Tu prueba terminó', "La prueba gratis de <strong>{$agencia}</strong> terminó el {$fecha}. Tu información sigue ahí y puedes consultarla, pero para capturar necesitas contratar tu plan."],
            'plan_pronto'    => ['Tu plan vence pronto', "El plan de <strong>{$agencia}</strong> vence el <strong>{$fecha}</strong>. Renuévalo para seguir capturando sin interrupciones."],
            default          => ['Tu plan venció', "El plan de <strong>{$agencia}</strong> venció el {$fecha}. Tu información sigue ahí y puedes consultarla, pero para capturar necesitas renovarlo."],
        };
        $cuerpo = self::marco(self::saludo($nombre) . '<p>' . $texto . '</p>' . self::boton($pagar, 'Ir a mi cuenta'));
        MailQueue::push($correo, $nombre, $asunto . ' · ' . Suscripcion::nombrePlan(), $cuerpo, null, 3, $empresaId);
    }

    /**
     * "¿Olvidaste tu contraseña?": el enlace para crear una nueva. Sale en el
     * momento, como la bienvenida. Nunca se escribe el enlace en el log.
     */
    public static function recuperar(string $correo, string $nombre, string $enlace, int $minutos): bool
    {
        try {
            $mail = MailService::buildMailer();
            $mail->addAddress($correo, $nombre);
            $mail->Subject = 'Crea una contraseña nueva · ' . Suscripcion::nombrePlan();
            $mail->Body    = self::marco(
                self::saludo($nombre)
                . '<p>Pediste crear una contraseña nueva para entrar a ' . self::h(Suscripcion::nombrePlan()) . '.</p>'
                . self::boton($enlace, 'Crear contraseña nueva')
                . '<p style="font-size:13px;color:#475569">El enlace sirve una sola vez y vence en ' . $minutos
                . ' minutos. Si no lo pediste tú, ignora este correo: tu contraseña no cambia.</p>'
                . '<p style="font-size:12px;color:#94a3b8;word-break:break-all">' . self::h($enlace) . '</p>'
            );
            $mail->AltBody = "Pediste crear una contraseña nueva para entrar a " . Suscripcion::nombrePlan()
                . ".\n\nCréala aquí (sirve una vez y vence en {$minutos} minutos):\n{$enlace}\n\n"
                . "Si no lo pediste tú, ignora este correo: tu contraseña no cambia.\n";
            $mail->send();
            return true;
        } catch (\Throwable $e) {
            error_log('[BienvenidaCorreo] No se pudo enviar la recuperación a ' . $correo . ': ' . $e->getMessage());
            return false;
        }
    }

    // ── Piezas ────────────────────────────────────────────────────────────────

    private static function marco(string $html): string
    {
        return '<div style="font-family:Arial,Helvetica,sans-serif;max-width:520px;margin:0 auto;color:#0f172a;line-height:1.55">'
            . $html . '</div>';
    }

    private static function saludo(string $nombre): string
    {
        return '<p>' . ($nombre !== '' ? 'Hola, ' . self::h($nombre) . ':' : 'Hola:') . '</p>';
    }

    private static function boton(string $url, string $texto): string
    {
        return '<p style="margin:28px 0"><a href="' . self::h($url) . '" style="background:#0f172a;color:#ffffff;'
            . 'padding:12px 22px;border-radius:8px;text-decoration:none;font-weight:bold">' . self::h($texto) . '</a></p>';
    }

    private static function fecha(string $ymd): string
    {
        $t = strtotime($ymd);
        return $t ? date('d/m/Y', $t) : $ymd;
    }

    private static function h(string $v): string
    {
        return htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
    }
}

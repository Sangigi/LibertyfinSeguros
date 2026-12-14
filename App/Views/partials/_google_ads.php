<?php
/**
 * Partial: etiqueta de Google Ads (gtag.js) para las páginas públicas.
 *
 * Solo se imprime si GOOGLE_ADS_ID está en .env.php (p. ej. AW-123456789).
 *
 * La conversión ya NO se dispara al cargar la página: antes cada visita
 * (incluso a Términos o al Aviso de privacidad) se contaba como "Compra".
 * Ahora la registra window.crmRegistrarConversion(), que los formularios
 * llaman solo cuando el lead se guardó correctamente.
 * Etiqueta de la conversión: GOOGLE_ADS_CONVERSION_LABEL.
 */
$adsId    = (string) (getenv('GOOGLE_ADS_ID') ?: '');
$adsLabel = (string) (getenv('GOOGLE_ADS_CONVERSION_LABEL') ?: '');
$adsNonce = \App\Security\SessionManager::nonce();
?>
<?php if ($adsId !== ''): ?>
<script async src="https://www.googletagmanager.com/gtag/js?id=<?= e(urlencode($adsId)) ?>" nonce="<?= $adsNonce ?>"></script>
<script nonce="<?= $adsNonce ?>">
  window.dataLayer = window.dataLayer || [];
  function gtag(){ dataLayer.push(arguments); }
  gtag('js', new Date());
  gtag('config', <?= json_encode($adsId) ?>);
  window.crmRegistrarConversion = function () {
    <?php if ($adsLabel !== ''): ?>
    gtag('event', 'conversion', { send_to: <?= json_encode($adsId . '/' . $adsLabel) ?>, value: 1.0, currency: 'MXN' });
    <?php endif; ?>
  };
</script>
<?php else: ?>
<script nonce="<?= $adsNonce ?>">window.crmRegistrarConversion = function () {};</script>
<?php endif; ?>

<?php
declare(strict_types=1);

/** Cierre común de las pantallas de acceso (ver _acceso_arriba.php). */
?>
        </div>
        <a class="acc-volver" href="<?= htmlspecialchars(\App\Support\Landing::url(), ENT_QUOTES, 'UTF-8') ?>">← Volver al inicio</a>
        <p class="acc-pie">© <?= date('Y') ?> Libertyfin · Todos los derechos reservados · <a href="/aviso-privacidad">Aviso de privacidad</a></p>
    </div>
</main>
<script src="<?= asset_url('js/login.js') ?>"></script>
</body>
</html>

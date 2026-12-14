<!-- Speed Dial -->
    <div class="speed-dial-container">

    <div id="dialHint" class="speed-dial-hint">
        ¿Necesitas ayuda para elegir tu seguro?
    </div>

    <!-- BOTÓN FLOTANTE -->
    <button
        id="dialBtn"
        class="speed-dial-btn"
        aria-label="Contacto rápido"
        aria-expanded="false"
    >
        <img
            src="<?= asset_url('images/icono_chat.png') ?>"
            alt="Contacto"
            class="speed-dial-image"
        >
    </button>

    <!-- CARD BLANCA -->
    <div id="dialMenu" class="speed-dial-card" aria-hidden="true">

        <!-- Banner -->
        <div class="speed-dial-banner">
            <img src="<?= asset_url('images/banner_chat.jpeg') ?>" alt="Protege tu futuro">
        </div>

        <!-- Contenido -->
        <div class="speed-dial-content">
            <p class="speed-dial-title">
                Habla con un asesor
            </p>

            <ul class="speed-dial-list">
                <li>
                    <a href="https://wa.me/<?= e(contacto('whatsapp')) ?>"
                       class="dial-whatsapp"
                       target="_blank"
                       rel="noopener">
                        WhatsApp
                    </a>
                </li>
                <li>
                    <a href="tel:<?= e(contacto('tel')) ?>"
                       class="dial-phone">
                        Llamada telefónica
                    </a>
                </li>
            </ul>
        </div>

    </div><!-- /#dialMenu -->

</div><!-- /.speed-dial-container -->
 
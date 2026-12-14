<?php
/**
 * Footer Component
 * Compartido entre todas las landings
 */
?>
<footer class="footer">
    <div class="footer-container">
        <div class="footer-grid">
            <!-- Logo y descripción -->
            <div class="footer-brand">
                <a href="/" class="footer-logo">
                    <img src="<?= asset_url('images/logo_blanco.png') ?>" alt="CRM Seguros" loading="lazy" style="height:48px;width:auto;">
                </a>
                <p class="footer-description">
                    Tu aliado en protección y seguridad. Ofrecemos los mejores seguros para ti y tu familia.
                </p>
                <div class="footer-social">
                    <a href="#" class="social-link" aria-label="Facebook">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="currentColor">
                            <path d="M18 2h-3a5 5 0 0 0-5 5v3H7v4h3v8h4v-8h3l1-4h-4V7a1 1 0 0 1 1-1h3z"/>
                        </svg>
                    </a>
                    <a href="#" class="social-link" aria-label="Instagram">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <rect x="2" y="2" width="20" height="20" rx="5" ry="5"/>
                            <path d="M16 11.37A4 4 0 1 1 12.63 8 4 4 0 0 1 16 11.37z"/>
                            <line x1="17.5" y1="6.5" x2="17.51" y2="6.5"/>
                        </svg>
                    </a>
                    <a href="#" class="social-link" aria-label="LinkedIn">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="currentColor">
                            <path d="M16 8a6 6 0 0 1 6 6v7h-4v-7a2 2 0 0 0-2-2 2 2 0 0 0-2 2v7h-4v-7a6 6 0 0 1 6-6z"/>
                            <rect x="2" y="9" width="4" height="12"/>
                            <circle cx="4" cy="4" r="2"/>
                        </svg>
                    </a>
                    <a href="#" class="social-link" aria-label="Twitter">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="currentColor">
                            <path d="M23 3a10.9 10.9 0 0 1-3.14 1.53 4.48 4.48 0 0 0-7.86 3v1A10.66 10.66 0 0 1 3 4s-4 9 5 13a11.64 11.64 0 0 1-7 2c9 5 20 0 20-11.5a4.5 4.5 0 0 0-.08-.83A7.72 7.72 0 0 0 23 3z"/>
                        </svg>
                    </a>
                </div>
            </div>
            
            <!-- Seguros -->
            <div class="footer-links">
                <h4 class="footer-title">Seguros</h4>
                <ul class="footer-list">
                    <li><a href="/seguros/autos">Seguro de Auto</a></li>
                    <li><a href="/seguros/vida">Seguro de Vida</a></li>
                    <li><a href="/seguros/gmm">Gastos Médicos Mayores</a></li>
                </ul>
            </div>
            
            <!-- Compañía -->
            <div class="footer-links">
                <h4 class="footer-title">Compañía</h4>
                <ul class="footer-list">
                    <li><a href="/nosotros">Nosotros</a></li>
                    <li><a href="/contacto">Contacto</a></li>
                    <li><a href="/blog">Blog</a></li>
                    <li><a href="/faq">Preguntas Frecuentes</a></li>
                </ul>
            </div>
            
            <!-- Legal -->
            <div class="footer-links">
                <h4 class="footer-title">Legal</h4>
                <ul class="footer-list">
                    <li><a href="/privacidad">Aviso de Privacidad</a></li>
                    <li><a href="/terminos">Términos y Condiciones</a></li>
                    <li><a href="/cookies">Política de Cookies</a></li>
                </ul>
            </div>
            
            <!-- Contacto -->
            <div class="footer-contact">
                <h4 class="footer-title">Contacto</h4>
                <ul class="footer-list">
                    <li>
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72 12.84 12.84 0 0 0 .7 2.81 2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45 12.84 12.84 0 0 0 2.81.7A2 2 0 0 1 22 16.92z"/>
                        </svg>
                        <a href="tel:<?= e(contacto('tel')) ?>"><?= e(contacto('telefono')) ?></a>
                    </li>
                    <li>
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"/>
                            <polyline points="22,6 12,13 2,6"/>
                        </svg>
                        <a href="mailto:contacto@seguros.com">contacto@seguros.com</a>
                    </li>
                    <li>
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"/>
                            <circle cx="12" cy="10" r="3"/>
                        </svg>
                        <span>Ciudad de México, México</span>
                    </li>
                </ul>
            </div>
        </div>
        
        <div class="footer-bottom">
            <p>@CRM Seguros. Todos los derechos reservados.</p>
            <p class="footer-legal">Agente de seguros registrado ante la CNSF</p>
        </div>
    </div>
</footer>

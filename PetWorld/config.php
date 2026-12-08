<?php
/**
 * config.php — Configuración central del proyecto PetWorld
 * Incluye: credenciales BD, PayPal, SMTP para correo, constantes.
 * Cárgalo con: require_once __DIR__ . '/config.php';
 */

// ============================ Base de datos ============================
$DB_HOST     = '127.0.0.1';
$DB_PUERTO   = '3306';
$DB_NAME     = 'petworld';
$DB_USER     = 'root';
$DB_PASSWORD = '';

// ============================ PayPal API ============================
// 1) Entra a https://developer.paypal.com → Apps & Credentials → modo SANDBOX
// 2) Crea (o usa) una app tipo "Merchant" y copia su Client ID y Secret
// 3) Pégalos aquí. Mientras tengan "PEGA_AQUI" el checkout mostrará un aviso
//    en vez del botón de PayPal (la Transferencia sigue funcionando).
//
//define('PAYPAL_CLIENT_ID',     'PEGA_AQUI_TU_CLIENT_ID');
//define('PAYPAL_CLIENT_SECRET', 'PEGA_AQUI_TU_SECRET');
//define('PAYPAL_MODE',          'sandbox');   // 'sandbox' (pruebas) o 'live' (producción)
//define('PAYPAL_CURRENCY',      'MXN');


define('PAYPAL_CLIENT_ID',     'AfwzQx4eJDBqtxtKT7ruV0e-aTLcEV9jrUS_AeUeUZ8Wsu69IJlhO_X0ABeYkvkKwN2dI8lzJkweqbTr');
define('PAYPAL_CLIENT_SECRET', 'EJpnnnFVk4dXp3kvIZ4O7zMSDi_M9KDtEFFleyU6y4LEnJYxaKDGgJMy-s0chtJ9U6Fjd1y-zrSoZ7rb');
define('PAYPAL_MODE',          'sandbox');   // 'sandbox' (pruebas) o 'live' (producción)
define('PAYPAL_CURRENCY',      'MXN');
// Verificación del certificado SSL en las llamadas cURL a PayPal.
// En XAMPP/Windows sandbox suele fallar con "SSL certificate problem" si php.ini
// no tiene curl.cainfo, por eso en sandbox queda en false.
// EN PRODUCCIÓN (live) SIEMPRE debe ser true.
define('PAYPAL_SSL_VERIFY', PAYPAL_MODE === 'live');

// URL base de la API REST de PayPal
define('PAYPAL_API_BASE',
    PAYPAL_MODE === 'live'
        ? 'https://api-m.paypal.com'
        : 'https://api-m.sandbox.paypal.com'
);

// ============================ Correo (SMTP) ============================
// Para desarrollo local con XAMPP puedes usar la función mail() de PHP.
// Para enviar correos reales, configura SMTP con una cuenta de Gmail/App Password.
define('SMTP_HOST',     'smtp.gmail.com');
define('SMTP_USER',     'tu_correo@gmail.com');
define('SMTP_PASSWORD', 'tu_app_password_de_16_caracteres');  // https://myaccount.google.com/apppasswords
define('SMTP_PORT',     587);
define('SMTP_FROM',     'hcase1027@gmail.com');
define('SMTP_FROM_NAME','Tienda PetWorld');
define('SMTP_USAR_PHPMAILER', false);  // false = usar mail() nativo; true = PHPMailer+SMTP

// ============================ Tienda ============================
define('NOMBRE_TIENDA',  'PetWorld');
define('TIENDA_URL',     'http://localhost/PetWorld');   // sin barra final
define('MONEDA',         'MXN');
define('SIMBOLO_MONEDA', '$');
define('ENVIO_COSTO',    99);     // costo de envío base
define('ENVIO_GRATIS_DESDE', 599); // envío gratis a partir de este monto

// Datos bancarios para pago por Transferencia
define('BANCO_NOMBRE',   'Banco PetWorld');
define('BANCO_CLABE',    '012 345 6789 0123 4567');
define('BANCO_TITULAR',  'PetWorld S.A. de C.V.');
define('BANCO_REFERENCIA_PREFIJO', 'PW');

// ============================ Sesion / seguridad ============================
$ES_LOCAL = in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true);
define('ES_LOCAL', $ES_LOCAL);

// En un servidor real no se muestran errores de PHP al visitante (solo van al log)
if (!ES_LOCAL) {
    ini_set('display_errors', '0');
}

// Cabeceras de seguridad básicas
if (!headers_sent()) {
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: strict-origin-when-cross-origin');
}

// session_name corto para no chocar con otros proyectos en localhost
if (session_status() === PHP_SESSION_NONE) {
    session_name('PETWORLD_SID');
    ini_set('session.use_strict_mode', '1');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,      // JavaScript no puede leer la cookie de sesión
        'samesite' => 'Lax',     // el navegador no la envía en peticiones cruzadas
    ]);
    session_start();
}

// ---------- Protección CSRF (formularios que modifican datos) ----------
function csrf_token(): string {
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf'];
}
function csrf_field(): string {
    return '<input type="hidden" name="csrf" value="' . htmlspecialchars(csrf_token()) . '">';
}
function csrf_verificar(): bool {
    return !empty($_SESSION['csrf']) && isset($_POST['csrf'])
        && hash_equals($_SESSION['csrf'], (string)$_POST['csrf']);
}

// Genera / recupera un session_id estable para favoritos de invitados
if (empty($_SESSION['guest_sid'])) {
    $_SESSION['guest_sid'] = bin2hex(random_bytes(16));
}
define('GUEST_SID', $_SESSION['guest_sid']);

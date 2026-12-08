<?php
/** api/paypal_crear_orden.php
 *  Recibe (FormData) los datos del cliente. Valida todo en el servidor, calcula el
 *  total desde la BD y crea la Order en PayPal (intent CAPTURE).
 *  Guarda en sesión la orden pendiente para verificarla al capturar.
 *  Responde JSON: {ok:true, orderID:"..."} | {ok:false, error:"..."}
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../conexion.php';
require_once __DIR__ . '/../includes/funciones.php';
require_once __DIR__ . '/../includes/paypal.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    paypal_json(['ok' => false, 'error' => 'Método no permitido'], 405);
}
if (!paypal_configurado()) {
    paypal_json(['ok' => false, 'error' => 'PayPal sin configurar. Edita config.php con el Client ID y Secret de tu app Sandbox.'], 500);
}

// ---------- 1) Validar datos del cliente ----------
$nombre    = trim($_POST['nombre']    ?? '');
$email     = trim($_POST['email']     ?? '');
$telefono  = trim($_POST['telefono']  ?? '');
$direccion = trim($_POST['direccion'] ?? '');

if ($nombre === '' || $direccion === '') {
    paypal_json(['ok' => false, 'error' => 'Completa nombre y dirección de envío.'], 400);
}
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    paypal_json(['ok' => false, 'error' => 'Escribe un correo electrónico válido.'], 400);
}

// ---------- 2) Carrito, stock y total (desde la BD) ----------
cart_init();
$calc = paypal_calcular_carrito();
if ((float)$calc['total'] <= 0) {
    paypal_json(['ok' => false, 'error' => 'El carrito está vacío.'], 400);
}
$errStock = cart_verificar_stock();
if ($errStock !== null) {
    paypal_json(['ok' => false, 'error' => $errStock], 409);
}

// ---------- 3) Token ----------
$token = paypal_token();
if ($token === '') {
    paypal_json(['ok' => false, 'error' => 'No se pudo autenticar con PayPal. Revisa Client ID/Secret y que sean de Sandbox (ver logs/paypal.log).'], 502);
}

// ---------- 4) Crear la orden ----------
$cur = PAYPAL_CURRENCY;
$body = [
    'intent' => 'CAPTURE',
    'purchase_units' => [[
        'reference_id' => 'PW-' . substr(session_id(), 0, 8),
        'description'  => 'Compra en ' . NOMBRE_TIENDA,
        'amount' => [
            'currency_code' => $cur,
            'value'         => $calc['total'],
            'breakdown'     => [
                'item_total' => ['currency_code' => $cur, 'value' => $calc['subtotal']],
                'shipping'   => ['currency_code' => $cur, 'value' => $calc['envio']],
            ],
        ],
        'items' => $calc['items'],
    ]],
    'application_context' => [
        'brand_name'          => NOMBRE_TIENDA,
        'user_action'         => 'PAY_NOW',
        'shipping_preference' => 'NO_SHIPPING',   // la dirección se pidió en nuestro formulario
        'locale'              => 'es-MX',
    ],
];

$r = paypal_request('POST', '/v2/checkout/orders', $body, $token,
    ['PayPal-Request-Id: pw-' . bin2hex(random_bytes(12))]);

$orderID = $r['data']['id'] ?? '';
if ($r['http'] < 200 || $r['http'] >= 300 || $orderID === '') {
    paypal_log('CREATE ORDER FALLÓ http=' . $r['http'] . ' curl=' . $r['curl_error'] . ' resp=' . substr($r['raw'], 0, 600));
    paypal_json(['ok' => false, 'error' => 'PayPal no pudo crear la orden (HTTP ' . $r['http'] . '). Detalle en logs/paypal.log'], 502);
}

// ---------- 5) Recordar la orden pendiente (se verifica al capturar) ----------
$_SESSION['paypal_pending'] = [
    'order_id' => $orderID,
    'total'    => $calc['total'],
    'hash'     => $calc['hash'],
    'cliente'  => ['nombre' => $nombre, 'email' => $email, 'telefono' => $telefono, 'direccion' => $direccion],
];

paypal_json(['ok' => true, 'orderID' => $orderID]);

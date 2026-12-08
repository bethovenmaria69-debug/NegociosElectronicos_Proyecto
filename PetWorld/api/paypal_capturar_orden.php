<?php
/** api/paypal_capturar_orden.php
 *  Recibe orderID (aprobado por el cliente en PayPal).
 *  1) Verifica que sea la orden creada en ESTA sesión y que el carrito no haya cambiado.
 *  2) Captura el pago en PayPal y comprueba estado, monto y moneda.
 *  3) Crea el pedido (Pagado), descuenta stock, envía correo y vacía el carrito.
 *  Es idempotente: si el orderID ya generó pedido, devuelve ese mismo pedido.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../conexion.php';
require_once __DIR__ . '/../includes/funciones.php';
require_once __DIR__ . '/../includes/correo.php';
require_once __DIR__ . '/../includes/paypal.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    paypal_json(['ok' => false, 'error' => 'Método no permitido'], 405);
}
if (!paypal_configurado()) {
    paypal_json(['ok' => false, 'error' => 'PayPal sin configurar.'], 500);
}

$orderID = trim($_POST['orderID'] ?? '');
if ($orderID === '') {
    paypal_json(['ok' => false, 'error' => 'Falta orderID'], 400);
}

// ---------- 0) Idempotencia: ¿ya existe pedido con esta orden? ----------
$st = $conexion->prepare('SELECT codigo_seguimiento FROM pedidos WHERE paypal_order_id = ? LIMIT 1');
$st->execute([$orderID]);
if ($cod = $st->fetchColumn()) {
    paypal_json(['ok' => true, 'codigo' => $cod, 'redirect' => 'pedidos_ok.php?codigo=' . urlencode($cod)]);
}

// ---------- 1) La orden debe ser la creada en esta sesión ----------
cart_init();
$pend = $_SESSION['paypal_pending'] ?? null;
if (!$pend || ($pend['order_id'] ?? '') !== $orderID) {
    paypal_log("CAPTURE rechazado: orderID $orderID no coincide con la sesión");
    paypal_json(['ok' => false, 'error' => 'Esta orden no corresponde a tu sesión. Vuelve a intentar el pago.'], 409);
}

// El carrito no debe haber cambiado entre crear y capturar (evita cobrar un monto distinto)
$calc = paypal_calcular_carrito();
if ($calc['hash'] !== $pend['hash']) {
    paypal_json(['ok' => false, 'error' => 'Tu carrito cambió mientras pagabas. No se realizó ningún cobro; revisa el carrito e inténtalo de nuevo.'], 409);
}
$errStock = cart_verificar_stock();
if ($errStock !== null) {
    paypal_json(['ok' => false, 'error' => $errStock], 409);
}

// ---------- 2) Capturar ----------
$token = paypal_token();
if ($token === '') {
    paypal_json(['ok' => false, 'error' => 'No se pudo autenticar con PayPal.'], 502);
}

$r = paypal_request('POST', '/v2/checkout/orders/' . rawurlencode($orderID) . '/capture', [], $token,
    ['PayPal-Request-Id: pw-cap-' . $orderID, 'Prefer: return=representation']);

if ($r['http'] < 200 || $r['http'] >= 300) {
    $issue = $r['data']['details'][0]['issue'] ?? '';
    paypal_log("CAPTURE FALLÓ order=$orderID http={$r['http']} issue=$issue resp=" . substr($r['raw'], 0, 600));
    // Tarjeta/cuenta rechazada → el cliente puede elegir otro medio de pago sin recrear la orden
    if ($issue === 'INSTRUMENT_DECLINED') {
        paypal_json(['ok' => false, 'restart' => true, 'error' => 'PayPal rechazó el medio de pago. Elige otro e inténtalo de nuevo.'], 422);
    }
    paypal_json(['ok' => false, 'error' => 'No se pudo completar el pago (HTTP ' . $r['http'] . '). No se creó el pedido.'], 502);
}

$cap       = $r['data']['purchase_units'][0]['payments']['captures'][0] ?? [];
$capStatus = $cap['status'] ?? '';
$capId     = $cap['id'] ?? '';
$capValue  = $cap['amount']['value'] ?? '';
$capCur    = $cap['amount']['currency_code'] ?? '';

if (($r['data']['status'] ?? '') !== 'COMPLETED' || !in_array($capStatus, ['COMPLETED', 'PENDING'], true)) {
    paypal_log("CAPTURE estado inesperado order=$orderID status=" . ($r['data']['status'] ?? '?') . " cap=$capStatus");
    paypal_json(['ok' => false, 'error' => 'El pago no se completó (estado: ' . $capStatus . ').'], 402);
}

// El monto realmente cobrado debe ser el que calculó el servidor
if (abs((float)$capValue - (float)$pend['total']) > 0.001 || $capCur !== PAYPAL_CURRENCY) {
    paypal_log("MONTO NO COINCIDE order=$orderID capture=$capId cobrado=$capValue $capCur esperado={$pend['total']} " . PAYPAL_CURRENCY);
    paypal_json(['ok' => false, 'error' => 'El monto cobrado no coincide con tu pedido. Contacta a la tienda con la referencia ' . $orderID . '.'], 409);
}

// ---------- 3) Crear pedido ----------
$c = $pend['cliente'];
$res = crear_pedido([
    'nombre'          => $c['nombre'],
    'email'           => $c['email'],
    'telefono'        => $c['telefono'],
    'direccion'       => $c['direccion'],
    'metodo_pago'     => 'PayPal',
    'paypal_order_id' => $orderID,
    'estado_pago'     => $capStatus === 'COMPLETED' ? 'Pagado' : 'Pendiente',
    'usuario_id'      => null,
]);

if (!$res['ok']) {
    // Carrera: otra petición idéntica ya creó el pedido de esta orden → no reembolsar, devolver ese pedido
    $st = $conexion->prepare('SELECT codigo_seguimiento FROM pedidos WHERE paypal_order_id = ? LIMIT 1');
    $st->execute([$orderID]);
    if ($cod = $st->fetchColumn()) {
        paypal_json(['ok' => true, 'codigo' => $cod, 'redirect' => 'pedidos_ok.php?codigo=' . urlencode($cod)]);
    }
    // El dinero ya se cobró pero el pedido no se guardó → intentamos reembolsar automáticamente
    paypal_log("PEDIDO FALLÓ tras capturar order=$orderID capture=$capId error={$res['error']}");
    $refundOk = false;
    if ($capId !== '') {
        $rf = paypal_request('POST', '/v2/payments/captures/' . rawurlencode($capId) . '/refund', [], $token,
            ['PayPal-Request-Id: pw-ref-' . $capId]);
        $refundOk = $rf['http'] >= 200 && $rf['http'] < 300;
        paypal_log("REEMBOLSO capture=$capId http={$rf['http']} " . ($refundOk ? 'OK' : substr($rf['raw'], 0, 300)));
    }
    paypal_json(['ok' => false, 'error' => $res['error'] . ($refundOk
        ? ' Tu pago fue reembolsado automáticamente.'
        : ' Contacta a la tienda con la referencia ' . $orderID . '.')], 500);
}

// ---------- 4) Correo (si falla no debe romper la compra) ----------
try {
    enviar_correo_pedido((int)$res['pedido_id']);
} catch (Throwable $e) {
    paypal_log('Correo falló pedido=' . $res['pedido_id'] . ': ' . $e->getMessage());
}

// ---------- 5) Limpiar y responder ----------
cart_clear();
unset($_SESSION['paypal_pending']);

paypal_json([
    'ok'        => true,
    'pedido_id' => $res['pedido_id'],
    'codigo'    => $res['codigo'],
    'redirect'  => 'pedidos_ok.php?codigo=' . urlencode($res['codigo']),
]);

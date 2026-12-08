<?php
/**
 * includes/paypal.php — Helpers compartidos para la API REST de PayPal (Orders v2)
 * Lo usan api/paypal_crear_orden.php y api/paypal_capturar_orden.php
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/funciones.php';

/** ¿Ya se pusieron credenciales reales en config.php? */
function paypal_configurado(): bool {
    foreach ([PAYPAL_CLIENT_ID, PAYPAL_CLIENT_SECRET] as $v) {
        if ($v === '' || stripos($v, 'PEGA_AQUI') !== false
            || stripos($v, 'YOUR_') !== false || stripos($v, '_HERE') !== false) {
            return false;
        }
    }
    return true;
}

/** Guarda un error en logs/paypal.log (carpeta protegida con .htaccess). */
function paypal_log(string $msg): void {
    $dir = __DIR__ . '/../logs';
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    @file_put_contents($dir . '/paypal.log', '[' . date('Y-m-d H:i:s') . '] ' . $msg . PHP_EOL, FILE_APPEND);
}

/** Responde JSON y termina. */
function paypal_json(array $data, int $http = 200): void {
    http_response_code($http);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

/**
 * Llamada genérica a la API de PayPal.
 * @return array ['http'=>int, 'data'=>array, 'raw'=>string, 'curl_error'=>string]
 */
function paypal_request(string $method, string $path, ?array $body = null, ?string $token = null, array $headers = []): array {
    $ch = curl_init();
    $h  = array_merge(['Accept: application/json'], $headers);
    if ($token !== null) $h[] = 'Authorization: Bearer ' . $token;
    if ($body !== null)  $h[] = 'Content-Type: application/json';

    curl_setopt_array($ch, [
        CURLOPT_URL            => PAYPAL_API_BASE . $path,
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_HTTPHEADER     => $h,
        CURLOPT_SSL_VERIFYPEER => PAYPAL_SSL_VERIFY,
        CURLOPT_SSL_VERIFYHOST => PAYPAL_SSL_VERIFY ? 2 : 0,
    ]);
    if ($body !== null) {
        // '{}' cuando el arreglo está vacío (capture exige un objeto JSON, no [])
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body ? json_encode($body, JSON_UNESCAPED_UNICODE) : '{}');
    }
    $raw  = curl_exec($ch);
    $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);

    $data = is_string($raw) ? json_decode($raw, true) : null;
    return ['http' => $http, 'data' => is_array($data) ? $data : [], 'raw' => (string)$raw, 'curl_error' => $err];
}

/** Obtiene el access token (OAuth2 client_credentials). Devuelve '' si falla. */
function paypal_token(): string {
    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL            => PAYPAL_API_BASE . '/v1/oauth2/token',
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => 'grant_type=client_credentials',
        CURLOPT_USERPWD        => PAYPAL_CLIENT_ID . ':' . PAYPAL_CLIENT_SECRET,
        CURLOPT_HTTPHEADER     => ['Accept: application/json', 'Accept-Language: en_US'],
        CURLOPT_SSL_VERIFYPEER => PAYPAL_SSL_VERIFY,
        CURLOPT_SSL_VERIFYHOST => PAYPAL_SSL_VERIFY ? 2 : 0,
    ]);
    $raw  = curl_exec($ch);
    $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);

    $d = json_decode((string)$raw, true);
    if ($http !== 200 || empty($d['access_token'])) {
        paypal_log("TOKEN FALLÓ http=$http curl='$err' resp=" . substr((string)$raw, 0, 300));
        return '';
    }
    return $d['access_token'];
}

/**
 * Calcula, EN EL SERVIDOR y a partir de la BD, lo que el cliente debe pagar.
 * Nunca se confía en montos que mande el navegador.
 * @return array ['items'=>[...PayPal items], 'subtotal'=>'0.00', 'envio'=>'0.00', 'total'=>'0.00', 'hash'=>string]
 */
function paypal_calcular_carrito(): array {
    $items = cart_items();
    $ppItems = [];
    $subCent = 0;
    $firma   = [];
    foreach ($items as $it) {
        $cant     = max(1, (int)($_SESSION['carrito'][$it['id']] ?? 1));
        $precio   = (int)round(((float)$it['precio']) * 100);
        $subCent += $precio * $cant;
        $firma[]  = $it['id'] . 'x' . $cant . '@' . $precio;
        $ppItems[] = [
            'name'        => mb_substr($it['nombre'], 0, 127),
            'quantity'    => (string)$cant,
            'unit_amount' => ['currency_code' => PAYPAL_CURRENCY, 'value' => number_format($precio / 100, 2, '.', '')],
        ];
    }
    $envioCent = ($subCent === 0 || $subCent >= ENVIO_GRATIS_DESDE * 100) ? 0 : (int)round(ENVIO_COSTO * 100);
    $totalCent = $subCent + $envioCent;
    return [
        'items'    => $ppItems,
        'subtotal' => number_format($subCent / 100, 2, '.', ''),
        'envio'    => number_format($envioCent / 100, 2, '.', ''),
        'total'    => number_format($totalCent / 100, 2, '.', ''),
        'hash'     => md5(implode('|', $firma) . '|' . $totalCent),
    ];
}

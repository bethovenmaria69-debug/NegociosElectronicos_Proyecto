<?php
/** admin/login.php — Acceso al panel admin */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../conexion.php';

if (!empty($_SESSION['admin_id'])) {
    header('Location: index.php'); exit;
}

$error = '';

// --- Límite de intentos por IP: 5 fallos → bloqueo de 10 minutos ---
const LOGIN_MAX_FALLOS = 5;
const LOGIN_BLOQUEO_SEG = 600;
$ipArchivo = __DIR__ . '/../logs/login_' . md5($_SERVER['REMOTE_ADDR'] ?? 'x') . '.json';

function login_estado(string $f): array {
    $d = is_file($f) ? json_decode((string)@file_get_contents($f), true) : null;
    return is_array($d) ? $d : ['fallos' => 0, 'hasta' => 0];
}
function login_guardar(string $f, array $d): void {
    if (!is_dir(dirname($f))) @mkdir(dirname($f), 0755, true);
    @file_put_contents($f, json_encode($d), LOCK_EX);
}

$est = login_estado($ipArchivo);
$bloqueado = $est['hasta'] > time();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($bloqueado) {
        $error = 'Demasiados intentos. Espera ' . (int)ceil(($est['hasta'] - time()) / 60) . ' minuto(s) e inténtalo de nuevo.';
    } elseif (!csrf_verificar()) {
        $error = 'La sesión expiró. Recarga la página e inténtalo otra vez.';
    } else {
        $email = trim($_POST['email'] ?? '');
        $pass  = $_POST['password'] ?? '';
        try {
            $stmt = $conexion->prepare("SELECT * FROM usuarios WHERE email = ? AND rol='admin' LIMIT 1");
            $stmt->execute([$email]);
            $u = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($u && password_verify($pass, $u['password'])) {
                @unlink($ipArchivo);
                session_regenerate_id(true);          // evita fijación de sesión
                $_SESSION['admin_id'] = (int)$u['id'];
                header('Location: index.php'); exit;
            }
            $est['fallos']++;
            if ($est['fallos'] >= LOGIN_MAX_FALLOS) {
                $est = ['fallos' => 0, 'hasta' => time() + LOGIN_BLOQUEO_SEG];
            }
            login_guardar($ipArchivo, $est);
            $error = 'Correo o contraseña incorrectos.';
        } catch (PDOException $e) {
            error_log('Login admin: ' . $e->getMessage());
            $error = 'No se pudo iniciar sesión. Intenta más tarde.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Acceso Admin · PetWorld</title>
<link rel="icon" type="image/svg+xml" href="../assets/img/favicon.svg">
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800;900&family=Poppins:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="../assets/css/styles.css">
</head>
<body>
<div class="admin-login">
  <h1>🐾 PetWorld Admin</h1>
  <?php if ($error): ?><div class="alert alert-err"><?= htmlspecialchars($error) ?></div><?php endif; ?>
  <form method="POST" action="login.php">
    <?= csrf_field() ?>
    <div class="field" style="margin-bottom:14px;">
      <label>Correo</label>
      <input type="email" name="email" required autocomplete="username" style="width:100%;padding:11px;border:1.5px solid var(--pw-line);border-radius:8px;">
    </div>
    <div class="field" style="margin-bottom:18px;">
      <label>Contraseña</label>
      <input type="password" name="password" required autocomplete="current-password" style="width:100%;padding:11px;border:1.5px solid var(--pw-line);border-radius:8px;">
    </div>
    <button type="submit" class="btn btn-primary btn-block btn-lg">Ingresar →</button>
  </form>
  <p style="text-align:center;margin-top:18px;font-size:12px;color:var(--pw-gray);">
    <a href="../index.php">← Volver a la tienda</a>
  </p>
</div>
</body>
</html>

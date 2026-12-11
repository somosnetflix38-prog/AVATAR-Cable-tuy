<?php
/* Compatible con PHP 5.6.30. */
$zonaHoraria = getenv('APP_TIMEZONE');
if ($zonaHoraria === false || $zonaHoraria === '') {
    $zonaHoraria = 'America/Caracas';
}
date_default_timezone_set($zonaHoraria);

session_start();

function escaparLogin($valor)
{
    return htmlspecialchars((string)$valor, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function crearTokenCsrfLogin()
{
    $fuerte = false;
    $bytes = openssl_random_pseudo_bytes(32, $fuerte);
    if ($bytes === false || !$fuerte) {
        throw new RuntimeException('No se pudo generar un token seguro.');
    }
    return bin2hex($bytes);
}

function verificarContrasenaLogin($contrasena, $hashAlmacenado, &$esLegado)
{
    $esLegado = false;
    $hashAlmacenado = trim((string)$hashAlmacenado);

    if (password_verify($contrasena, $hashAlmacenado)) {
        return true;
    }

    $hashBinario = base64_decode($hashAlmacenado, true);
    if (
        $hashBinario !== false
        && strlen($hashBinario) === 16
        && hash_equals($hashAlmacenado, base64_encode(md5($contrasena, true)))
    ) {
        $esLegado = true;
        return true;
    }

    return false;
}

function actualizarHashLegadoLogin($conn, $codigoUsuario, $hashAnterior, $contrasena)
{
    $nuevoHash = password_hash($contrasena, PASSWORD_DEFAULT);
    if ($nuevoHash === false || !sqlsrv_begin_transaction($conn)) {
        error_log('No se pudo iniciar la migracion del hash de contraseña heredado.');
        return false;
    }

    $sql = 'UPDATE [dbo].[usuarios]
            SET [Clave_Usuario] = ?
            WHERE [Codigo_Usuario] = ? AND [Clave_Usuario] = ? AND [estado_usuario] = ?';
    $sentencia = sqlsrv_query(
        $conn,
        $sql,
        array($nuevoHash, $codigoUsuario, $hashAnterior, 'Activo')
    );

    if ($sentencia === false) {
        sqlsrv_rollback($conn);
        error_log(print_r(sqlsrv_errors(), true));
        return false;
    }

    $filas = sqlsrv_rows_affected($sentencia);
    sqlsrv_free_stmt($sentencia);

    if ($filas !== 1) {
        sqlsrv_rollback($conn);
        error_log('No se actualizo exactamente una cuenta durante la migracion del hash.');
        return false;
    }

    $sql = 'SELECT TOP 1 [Clave_Usuario]
            FROM [dbo].[usuarios]
            WHERE [Codigo_Usuario] = ? AND [estado_usuario] = ?';
    $verificacion = sqlsrv_query($conn, $sql, array($codigoUsuario, 'Activo'));

    if ($verificacion === false) {
        sqlsrv_rollback($conn);
        error_log(print_r(sqlsrv_errors(), true));
        return false;
    }

    $usuario = sqlsrv_fetch_array($verificacion, SQLSRV_FETCH_ASSOC);
    sqlsrv_free_stmt($verificacion);

    if (
        !is_array($usuario)
        || !isset($usuario['Clave_Usuario'])
        || !is_string($usuario['Clave_Usuario'])
        || !password_verify($contrasena, trim($usuario['Clave_Usuario']))
    ) {
        sqlsrv_rollback($conn);
        error_log('El hash migrado no valida; compruebe el tamaño de Clave_Usuario.');
        return false;
    }

    if (!sqlsrv_commit($conn)) {
        sqlsrv_rollback($conn);
        error_log(print_r(sqlsrv_errors(), true));
        return false;
    }

    return true;
}

if (isset($_SESSION['autenticado']) && $_SESSION['autenticado'] === true) {
    header('Location: index.php');
    exit;
}

$error = null;
$codigoUsuario = isset($_POST['codigo_usuario']) ? trim((string)$_POST['codigo_usuario']) : '';
$tokenValido = false;

try {
    if (!isset($_SESSION['csrf'])) {
        $_SESSION['csrf'] = crearTokenCsrfLogin();
    }
    $tokenValido = isset($_POST['csrf'], $_SESSION['csrf'])
        && hash_equals($_SESSION['csrf'], (string)$_POST['csrf']);
} catch (Exception $e) {
    error_log($e->getMessage());
    $error = 'No se pudo iniciar el formulario de forma segura.';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $error === null) {
    if (!$tokenValido) {
        $error = 'La sesión del formulario venció. Actualiza la página e inténtalo de nuevo.';
    } else {
        $contrasena = isset($_POST['contrasena']) ? (string)$_POST['contrasena'] : '';
        if ($codigoUsuario === '' || $contrasena === '') {
            $error = 'Ingresa tu usuario y contraseña.';
        } elseif (!function_exists('sqlsrv_connect')) {
            error_log('La extensión SQLSRV no está instalada o habilitada.');
            $error = 'No se pudo validar el acceso. Revisa la configuración del servidor.';
        } else {
            require_once __DIR__ . '/conexion.php';

            $sql = 'SELECT TOP 1 [Codigo_Usuario], [Nombre_Apellido], [Clave_Usuario], [estado_usuario]
                    FROM [dbo].[usuarios]
                    WHERE [Codigo_Usuario] = ? AND [estado_usuario] = ?';
            $sentencia = sqlsrv_query($conn, $sql, array($codigoUsuario, 'Activo'));

            if ($sentencia === false) {
                error_log(print_r(sqlsrv_errors(), true));
                $error = 'No se pudo validar el acceso. Inténtalo más tarde.';
            } else {
                $usuario = sqlsrv_fetch_array($sentencia, SQLSRV_FETCH_ASSOC);
                if ($usuario === false) {
                    error_log(print_r(sqlsrv_errors(), true));
                    $error = 'No se pudo validar el acceso. Inténtalo más tarde.';
                } elseif (
                    is_array($usuario)
                    && isset($usuario['Clave_Usuario'])
                    && is_string($usuario['Clave_Usuario'])
                    && isset($usuario['estado_usuario'])
                    && trim((string)$usuario['estado_usuario']) === 'Activo'
                ) {
                    $hashAlmacenado = trim($usuario['Clave_Usuario']);
                    $esHashLegado = false;

                    if (verificarContrasenaLogin($contrasena, $hashAlmacenado, $esHashLegado)) {
                        if ($esHashLegado) {
                            actualizarHashLegadoLogin(
                                $conn,
                                $usuario['Codigo_Usuario'],
                                $hashAlmacenado,
                                $contrasena
                            );
                        }

                        try {
                            $nuevoTokenCsrf = crearTokenCsrfLogin();
                        } catch (Exception $e) {
                            error_log($e->getMessage());
                            $error = 'No se pudo completar el inicio de sesión de forma segura.';
                        }

                        if ($error === null) {
                            session_regenerate_id(true);
                            $_SESSION['autenticado'] = true;
                            $_SESSION['codigo_usuario'] = $usuario['Codigo_Usuario'];
                            $_SESSION['nombre_usuario'] = isset($usuario['Nombre_Apellido'])
                                ? (string)$usuario['Nombre_Apellido']
                                : '';
                            $_SESSION['csrf'] = $nuevoTokenCsrf;
                            sqlsrv_free_stmt($sentencia);
                            header('Location: index.php');
                            exit;
                        }
                    } else {
                        $error = 'Usuario o contraseña incorrectos.';
                    }
                } else {
                    $error = 'Usuario o contraseña incorrectos.';
                }

                sqlsrv_free_stmt($sentencia);
            }
        }
    }
}
?>
<!doctype html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Iniciar sesión | Cable Tuy C.A.</title>
    <style>
        * { box-sizing: border-box; }
        body {
            align-items: center;
            background: #f1f5f9;
            color: #172033;
            display: flex;
            font-family: Arial, sans-serif;
            justify-content: center;
            margin: 0;
            min-height: 100vh;
            padding: 24px;
        }
        .login-card {
            background: #fff;
            border-radius: 12px;
            box-shadow: 0 12px 35px rgba(15, 23, 42, .12);
            max-width: 420px;
            padding: 36px;
            width: 100%;
        }
        h1 { font-size: 1.65rem; margin: 0 0 8px; }
        .subtitle { color: #64748b; margin: 0 0 28px; }
        label { display: block; font-weight: 600; margin: 18px 0 7px; }
        input {
            border: 1px solid #cbd5e1;
            border-radius: 6px;
            font: inherit;
            padding: 12px;
            width: 100%;
        }
        input:focus { border-color: #2563eb; outline: 2px solid #bfdbfe; }
        button {
            background: #1d4ed8;
            border: 0;
            border-radius: 6px;
            color: #fff;
            cursor: pointer;
            font: inherit;
            font-weight: 700;
            margin-top: 24px;
            padding: 13px;
            width: 100%;
        }
        button:hover { background: #1e40af; }
        .error {
            background: #fef2f2;
            border: 1px solid #fecaca;
            border-radius: 6px;
            color: #991b1b;
            line-height: 1.45;
            padding: 12px;
        }
    </style>
</head>
<body>
    <main class="login-card">
        <h1>Cable Tuy C.A.</h1>
        <p class="subtitle">Inicia sesión para acceder al sistema.</p>
        <?php if ($error !== null): ?>
            <p class="error" role="alert"><?= escaparLogin($error) ?></p>
        <?php endif; ?>
        <form method="post" action="login.php">
            <input type="hidden" name="csrf" value="<?= escaparLogin(isset($_SESSION['csrf']) ? $_SESSION['csrf'] : '') ?>">
            <label for="codigo_usuario">Usuario</label>
            <input id="codigo_usuario" name="codigo_usuario" type="text" autocomplete="username" maxlength="100" required value="<?= escaparLogin($codigoUsuario) ?>">
            <label for="contrasena">Contraseña</label>
            <input id="contrasena" name="contrasena" type="password" autocomplete="current-password" required>
            <button type="submit">Entrar</button>
        </form>
    </main>
</body>
</html>

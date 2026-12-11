<?php
session_start();
require_once __DIR__ . '/auth.php';

function escapar($valor)
{
    return htmlspecialchars((string)$valor, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function crearTokenCsrf()
{
    $fuerte = false;
    $bytes = openssl_random_pseudo_bytes(32, $fuerte);
    if ($bytes === false || !$fuerte) {
        throw new RuntimeException('No se pudo generar un token seguro.');
    }
    return bin2hex($bytes);
}

if (!isset($_SESSION['csrf'])) {
    try {
        $_SESSION['csrf'] = crearTokenCsrf();
    } catch (Exception $e) {
        error_log($e->getMessage());
        die('No se pudo iniciar el formulario de forma segura.');
    }
}

$error = null;
$mensaje = null;
$montoActual = null;
$montoEntrada = isset($_POST['monto']) ? trim((string)$_POST['monto']) : '';
$transaccionActiva = false;

$sqlConcepto = "SELECT [Monto]
                FROM [dbo].[conceptospago]
                WHERE [codconcep] = 1
                  AND [condesc] = N'Mensualidad'
                  AND [mensualidadsn] = 'S'
                  AND [codmoneda] = 3
                  AND [codtiposervicio] = 1
                  AND [codempresa] = 1
                  AND [codempresafac] = 1";

try {
    require_once __DIR__ . '/conexion.php';

    $consulta = sqlsrv_query($conn, $sqlConcepto);
    if ($consulta === false) {
        throw new RuntimeException('No se pudo consultar la tarifa actual.');
    }

    $fila = sqlsrv_fetch_array($consulta, SQLSRV_FETCH_ASSOC);
    if (!is_array($fila)) {
        throw new RuntimeException('No se encontró el concepto Mensualidad esperado.');
    }
    $montoActual = $fila['Monto'];

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!isset($_POST['csrf']) ||
            !hash_equals($_SESSION['csrf'], (string)$_POST['csrf'])) {
            throw new RuntimeException('El formulario venció. Recarga la página.');
        }

        if (!preg_match('/\A\d+(?:\.\d{1,2})?\z/', $montoEntrada)) {
            throw new RuntimeException('Escribe un monto válido, usando punto para los decimales.');
        }

        if (sqlsrv_begin_transaction($conn) === false) {
            throw new RuntimeException('No se pudo iniciar la transacción.');
        }
        $transaccionActiva = true;

        $sqlUpdate = "UPDATE [dbo].[conceptospago]
                      SET [Monto] = ?
                      WHERE [codconcep] = 1
                        AND [condesc] = N'Mensualidad'
                        AND [mensualidadsn] = 'S'
                        AND [codmoneda] = 3
                        AND [codtiposervicio] = 1
                        AND [codempresa] = 1
                        AND [codempresafac] = 1";

        $actualizacion = sqlsrv_query($conn, $sqlUpdate, array($montoEntrada));
        if ($actualizacion === false) {
            throw new RuntimeException('No se pudo actualizar la tarifa.');
        }

        if (sqlsrv_rows_affected($actualizacion) !== 1) {
            throw new RuntimeException('No se actualizó exactamente un concepto.');
        }

        if (sqlsrv_commit($conn) === false) {
            throw new RuntimeException('No se pudo confirmar la actualización.');
        }

        $transaccionActiva = false;
        $montoActual = $montoEntrada;
        $mensaje = 'La tarifa del concepto Mensualidad fue actualizada.';
    }
} catch (Exception $e) {
    if ($transaccionActiva && isset($conn)) {
        sqlsrv_rollback($conn);
    }

    error_log($e->getMessage());
    if (function_exists('sqlsrv_errors')) {
        error_log(print_r(sqlsrv_errors(), true));
    }

    $error = $e instanceof RuntimeException
        ? $e->getMessage()
        : 'Ocurrió un error. Revisa el log del servidor.';
}

$valorFormulario = $montoEntrada !== ''
    ? $montoEntrada
    : ($montoActual !== null ? number_format((float)$montoActual, 2, '.', '') : '');
?>
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Actualizar mensualidad</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body>
    <?php require_once __DIR__ . '/menu.php'; ?>

    <main class="container pb-5">
        <h1 class="h2 mb-4">Actualizar tarifa de mensualidad</h1>

        <?php if ($error): ?>
            <div class="alert alert-danger" role="alert"><?= escapar($error) ?></div>
        <?php endif; ?>

        <?php if ($mensaje): ?>
            <div class="alert alert-success" role="status"><?= escapar($mensaje) ?></div>
        <?php endif; ?>

        <?php if ($montoActual !== null): ?>
            <p>Tarifa actual: <strong><?= escapar(number_format((float)$montoActual, 2, '.', '')) ?></strong></p>
        <?php endif; ?>

        <form method="post" onsubmit="return confirm('¿Confirmas cambiar la tarifa para las próximas mensualidades?');">
            <input type="hidden" name="csrf" value="<?= escapar($_SESSION['csrf']) ?>">

            <div class="mb-3">
                <label for="monto" class="form-label">Nuevo monto</label>
                <input id="monto" name="monto" type="text" inputmode="decimal"
                       class="form-control" value="<?= escapar($valorFormulario) ?>"
                       pattern="[0-9]+([.][0-9]{1,2})?" required>
                <div class="form-text">Usa punto para los decimales; por ejemplo, 12.50.</div>
            </div>

            <button type="submit" class="btn btn-primary">Actualizar tarifa</button>
        </form>
    </main>
</body>
</html>

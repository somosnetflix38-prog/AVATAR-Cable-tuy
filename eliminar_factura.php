<?php
/* Compatible con PHP 5.6.30. */
session_start();
require_once __DIR__ . '/auth.php';

function crearTokenCsrf()
{
    $fuerte = false;
    $bytes = openssl_random_pseudo_bytes(32, $fuerte);
    if ($bytes === false || !$fuerte) {
        throw new RuntimeException('No se pudo generar un token seguro.');
    }
    return bin2hex($bytes);
}

function escapar($valor)
{
    return htmlspecialchars((string)$valor, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function ejecutarSqlsrv($conexion, $sql, $parametros)
{
    $sentencia = sqlsrv_query($conexion, $sql, $parametros);
    if ($sentencia === false) {
        throw new RuntimeException('Error al consultar la base de datos.');
    }
    return $sentencia;
}

function expresionNombreCliente()
{
    return "COALESCE(NULLIF(LTRIM(RTRIM(c.[razonsocial])), ''), "
        . "NULLIF(LTRIM(RTRIM(ISNULL(c.[Nombre1], '') + ' ' + ISNULL(c.[Nombre2], '') + ' ' "
        . "+ ISNULL(c.[Apellido1], '') + ' ' + ISNULL(c.[Apellido2], ''))), ''), 'Sin nombre')";
}

function condicionBusqueda($alias, $clave)
{
    $nombreCompleto = "LTRIM(RTRIM(ISNULL(c.[Nombre1], '') + ' ' + ISNULL(c.[Nombre2], '') + ' ' "
        . "+ ISNULL(c.[Apellido1], '') + ' ' + ISNULL(c.[Apellido2], '')))";

    return '(CAST(' . $alias . '.[nrocontrolimp] AS NVARCHAR(255)) LIKE ?'
        . ' OR CAST(' . $alias . '.' . $clave . ' AS NVARCHAR(30)) LIKE ?'
        . ' OR CAST(c.[Numero_Contrato] AS NVARCHAR(30)) LIKE ?'
        . ' OR c.[razonsocial] LIKE ?'
        . ' OR ' . $nombreCompleto . ' LIKE ?)';
}

function parametrosBusqueda($busqueda)
{
    $patron = '%' . $busqueda . '%';
    return array($patron, $patron, $patron, $patron, $patron);
}

$tablas = array(
    'notascobro' => array('tabla' => 'notascobro', 'alias' => 'n', 'clave' => '[notnro]'),
    'recibos' => array('tabla' => 'recibos', 'alias' => 'r', 'clave' => '[Numero_Recibo]')
);
$error = null;
$mensaje = null;
$resultados = array();
$busqueda = '';
if (isset($_POST['busqueda'])) {
    $busqueda = trim((string)$_POST['busqueda']);
} elseif (isset($_GET['q'])) {
    $busqueda = trim((string)$_GET['q']);
}

if (!isset($_SESSION['csrf'])) {
    try {
        $_SESSION['csrf'] = crearTokenCsrf();
    } catch (Exception $e) {
        error_log($e->getMessage());
        die('No se pudo iniciar el formulario de forma segura.');
    }
}

$transaccionActiva = false;

try {
    require_once __DIR__ . '/conexion.php';

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['eliminar'])) {
        if (!isset($_POST['csrf']) || !hash_equals($_SESSION['csrf'], (string)$_POST['csrf'])) {
            throw new RuntimeException('La sesión del formulario no es válida. Recarga la página.');
        }
        if ($busqueda === '' || mb_strlen($busqueda, 'UTF-8') > 100) {
            throw new RuntimeException('Escribe un número, contrato o nombre válido antes de eliminar.');
        }
        if (sqlsrv_begin_transaction($conn) === false) {
            throw new RuntimeException('No se pudo iniciar la transacción.');
        }
        $transaccionActiva = true;
        $eliminados = array();

        foreach ($tablas as $nombre => $config) {
            $seleccionados = isset($_POST[$nombre]) ? $_POST[$nombre] : array();
            if (!is_array($seleccionados) || count($seleccionados) === 0) {
                $eliminados[$nombre] = 0;
                continue;
            }

            $idsSolicitados = array();
            foreach ($seleccionados as $id) {
                $id = (string)$id;
                if (preg_match('/^\d{1,18}$/', $id)) {
                    $idsSolicitados[$id] = $id;
                }
            }
            if (!$idsSolicitados) {
                $eliminados[$nombre] = 0;
                continue;
            }

            $tablaSql = '[dbo].[' . $config['tabla'] . ']';
            $alias = $config['alias'];
            $clave = $config['clave'];
            $condicion = condicionBusqueda($alias, $clave);
            $sqlVerificar = 'SELECT TOP (100) ' . $alias . '.' . $clave
                . ' FROM ' . $tablaSql . ' AS ' . $alias
                . ' INNER JOIN [dbo].[clientes] AS c ON c.[Num_Cliente] = ' . $alias . '.[Num_Cliente]'
                . ' WHERE ' . $condicion
                . ' ORDER BY ' . $alias . '.' . $clave;
            $verificar = ejecutarSqlsrv($conn, $sqlVerificar, parametrosBusqueda($busqueda));
            $idsVisibles = array();
            while ($fila = sqlsrv_fetch_array($verificar, SQLSRV_FETCH_NUMERIC)) {
                $idsVisibles[] = (string)$fila[0];
            }

            $idsAEliminar = array_values(array_intersect(array_values($idsSolicitados), $idsVisibles));
            if (!$idsAEliminar) {
                $eliminados[$nombre] = 0;
                continue;
            }

            $marcadores = array_fill(0, count($idsAEliminar), '?');
            $sqlEliminar = 'DELETE FROM ' . $tablaSql
                . ' WHERE ' . $config['clave'] . ' IN (' . implode(', ', $marcadores) . ')';
            $eliminar = ejecutarSqlsrv($conn, $sqlEliminar, $idsAEliminar);
            $eliminados[$nombre] = sqlsrv_rows_affected($eliminar);
        }

        if (sqlsrv_commit($conn) === false) {
            throw new RuntimeException('No se pudo confirmar la eliminación.');
        }
        $transaccionActiva = false;
        $mensaje = sprintf(
            'Eliminación completada: %d registro(s) de notascobro y %d de recibos.',
            isset($eliminados['notascobro']) ? $eliminados['notascobro'] : 0,
            isset($eliminados['recibos']) ? $eliminados['recibos'] : 0
        );
    }

    if ($busqueda !== '') {
        if (mb_strlen($busqueda, 'UTF-8') > 100) {
            throw new RuntimeException('La búsqueda no puede superar 100 caracteres.');
        }
        foreach ($tablas as $nombre => $config) {
            $tablaSql = '[dbo].[' . $config['tabla'] . ']';
            $alias = $config['alias'];
            $clave = $config['clave'];
            $condicion = condicionBusqueda($alias, $clave);
            $sql = 'SELECT TOP (100) ' . $alias . '.' . $clave . ' AS [id], '
                . 'CAST(' . $alias . '.[nrocontrolimp] AS NVARCHAR(255)) AS [control], '
                . 'c.[Numero_Contrato] AS [contrato], '
                . expresionNombreCliente() . ' AS [cliente] '
                . 'FROM ' . $tablaSql . ' AS ' . $alias
                . ' INNER JOIN [dbo].[clientes] AS c ON c.[Num_Cliente] = ' . $alias . '.[Num_Cliente]'
                . ' WHERE ' . $condicion
                . ' ORDER BY ' . $alias . '.' . $clave;
            $consulta = ejecutarSqlsrv($conn, $sql, parametrosBusqueda($busqueda));
            $resultados[$nombre] = array();
            while ($fila = sqlsrv_fetch_array($consulta, SQLSRV_FETCH_ASSOC)) {
                $resultados[$nombre][] = $fila;
            }
        }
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
        : 'Ocurrió un error. Revisa el log del servidor o la conexión a la base de datos.';
}
?>
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Buscar factura anulada - Cable Tuy C.A.</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <style>
        body { background-color: #f5f7fb; }
        .page-header { background: linear-gradient(135deg, #0d6efd, #0b5ed7); }
        .table thead th { white-space: nowrap; }
    </style>
</head>
<body>
    <?php require_once __DIR__ . '/menu.php'; ?>

    <header class="page-header text-white py-4 mb-4 shadow-sm">
        <div class="container">
            <h1 class="h2 mb-1">Buscar factura anulada</h1>
            <p class="mb-0 opacity-75">Busca por número de control, número de contrato o nombre del cliente.</p>
        </div>
    </header>

    <main class="container pb-5">
        <?php if ($error): ?>
            <div class="alert alert-danger" role="alert"><?= escapar($error) ?></div>
        <?php endif; ?>

        <?php if ($mensaje): ?>
            <div class="alert alert-success" role="status"><?= escapar($mensaje) ?></div>
        <?php endif; ?>

        <section class="card shadow-sm mb-4">
            <div class="card-header bg-white py-3">
                <h2 class="h5 mb-0">Referencia de la factura anulada</h2>
            </div>
            <div class="card-body">
                <div class="row g-3">
                    <div class="col-6 col-md-3"><div class="text-secondary small">Factura</div><strong>044072</strong></div>
                    <div class="col-6 col-md-3"><div class="text-secondary small">CÓDIGO</div><strong>049208</strong></div>
                    <div class="col-6 col-md-3"><div class="text-secondary small">N.º fiscal</div><strong>1FC7002467</strong></div>
                    <div class="col-6 col-md-3"><div class="text-secondary small">Fecha</div><strong>30/11/2026</strong></div>
                </div>
            </div>
        </section>

        <section class="card shadow-sm mb-4">
            <div class="card-header bg-white py-3">
                <h2 class="h5 mb-0">Buscar registros</h2>
            </div>
            <div class="card-body">
                <form method="get">
                    <div class="row g-3 align-items-end">
                        <div class="col-12 col-md-8">
                            <label for="q" class="form-label">Número de control, contrato o nombre del cliente</label>
                            <input id="q" name="q" class="form-control" maxlength="100"
                                   value="<?= escapar($busqueda) ?>" placeholder="Ej.: 044072, número de contrato o Josefin Carmona" required>
                            <div class="form-text">Los resultados incluyen el número de contrato y el nombre asociado al cliente.</div>
                        </div>
                        <div class="col-12 col-md-4 d-flex gap-2">
                            <button type="submit" class="btn btn-primary">Buscar</button>
                            <a href="eliminar_factura.php" class="btn btn-outline-secondary">Limpiar</a>
                        </div>
                    </div>
                </form>
            </div>
        </section>

        <div class="alert alert-warning" role="note">
            <strong>Importante:</strong> antes de eliminar, confirma que la factura no fue enviada ni aceptada fiscalmente. Esta pantalla no verifica el estado ante SENIAT.
        </div>

        <?php if ($busqueda !== '' && $resultados && !$error): ?>
            <form method="post" onsubmit="return confirm('¿Confirmas eliminar únicamente los registros seleccionados? Verifica que la factura no fue enviada ni aceptada fiscalmente.');">
                <input type="hidden" name="csrf" value="<?= escapar($_SESSION['csrf']) ?>">
                <input type="hidden" name="busqueda" value="<?= escapar($busqueda) ?>">

                <?php foreach (array('notascobro' => 'Notas de cobro', 'recibos' => 'Recibos') as $nombre => $titulo): ?>
                    <section class="card shadow-sm mb-4">
                        <div class="card-header bg-white py-3">
                            <h2 class="h5 mb-0"><?= escapar($titulo) ?></h2>
                        </div>
                        <?php if (empty($resultados[$nombre])): ?>
                            <div class="card-body text-secondary">No se encontraron coincidencias.</div>
                        <?php else: ?>
                            <div class="table-responsive">
                                <table class="table table-striped table-hover align-middle mb-0">
                                    <thead class="table-light">
                                        <tr>
                                            <th scope="col">Seleccionar</th>
                                            <th scope="col">ID</th>
                                            <th scope="col">Número de control</th>
                                            <th scope="col">Número de contrato</th>
                                            <th scope="col">Cliente</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($resultados[$nombre] as $fila): ?>
                                            <tr>
                                                <td>
                                                    <input class="form-check-input" type="checkbox"
                                                           name="<?= escapar($nombre) ?>[]"
                                                           value="<?= escapar($fila['id']) ?>"
                                                           aria-label="Seleccionar registro <?= escapar($fila['id']) ?>">
                                                </td>
                                                <td><?= escapar($fila['id']) ?></td>
                                                <td><?= escapar($fila['control']) ?></td>
                                                <td><?= escapar($fila['contrato']) ?></td>
                                                <td><?= escapar($fila['cliente']) ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>
                    </section>
                <?php endforeach; ?>

                <div class="d-flex justify-content-end">
                    <button type="submit" name="eliminar" value="1" class="btn btn-danger">
                        Eliminar seleccionados
                    </button>
                </div>
            </form>
        <?php elseif ($busqueda !== '' && !$error): ?>
            <div class="alert alert-info" role="status">No se encontraron registros para esa búsqueda.</div>
        <?php endif; ?>
    </main>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>

<?php
/* Compatible con PHP 5.6.30. */
$zonaHoraria = getenv('APP_TIMEZONE');
if ($zonaHoraria === false || $zonaHoraria === '') {
    $zonaHoraria = 'America/Caracas';
}
date_default_timezone_set($zonaHoraria);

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
    if ($valor instanceof DateTimeInterface) {
        $valor = $valor->format('Y-m-d H:i:s');
    } elseif (is_object($valor) && !method_exists($valor, '__toString')) {
        $valor = '[valor no imprimible]';
    }
    return htmlspecialchars((string)$valor, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function formatoMoneda($valor)
{
    if (!is_numeric($valor)) {
        $valor = 0;
    }
    return number_format((float)$valor, 2, '.', ',');
}

$nombreEmpresa = 'Cable Tuy C.A';
$fechaGeneracion = date('d/m/Y H:i:s');

if (!isset($_SESSION['csrf'])) {
    try {
        $_SESSION['csrf'] = crearTokenCsrf();
    } catch (Exception $e) {
        error_log($e->getMessage());
        die('No se pudo iniciar el formulario de forma segura.');
    }
}

$valorBusqueda = isset($_GET['q']) ? trim((string)$_GET['q']) : '';
$estadoFiltro = isset($_GET['estado']) ? trim((string)$_GET['estado']) : '';
$vista = isset($_GET['vista']) ? (string)$_GET['vista'] : 'clientes';
$exportarContratosSinNombre = isset($_GET['exportar']) && $_GET['exportar'] === 'sin_nombre';
$busquedaRealizada = isset($_GET['buscar']) || isset($_GET['exportar']);

if ($exportarContratosSinNombre) {
    $vista = 'sin_nombre';
}
if ($vista !== 'sin_nombre') {
    $vista = 'clientes';
}
$vistaSinNombre = ($vista === 'sin_nombre');

$operadorMorosidad = isset($_GET['morosidad_operador']) ? (string)$_GET['morosidad_operador'] : '>=';
if (!in_array($operadorMorosidad, array('=', '<=', '>=', '<', '>'), true)) {
    $operadorMorosidad = '>=';
}

$mesesMorosidad = isset($_GET['morosidad_meses']) ? (int)$_GET['morosidad_meses'] : 2;
if ($mesesMorosidad < 0) {
    $mesesMorosidad = 0;
} elseif ($mesesMorosidad > 12) {
    $mesesMorosidad = 12;
}

$sectoresSeleccionados = array();
if (isset($_GET['sector']) && is_array($_GET['sector'])) {
    foreach ($_GET['sector'] as $sectorSeleccionado) {
        $sectorSeleccionado = trim((string)$sectorSeleccionado);
        if ($sectorSeleccionado !== '' && mb_strlen($sectorSeleccionado, 'UTF-8') <= 100) {
            $sectoresSeleccionados[$sectorSeleccionado] = $sectorSeleccionado;
        }
    }
}

if ($vistaSinNombre) {
    $estadoFiltro = 'Inactivo';
} elseif ($estadoFiltro !== '' && $estadoFiltro !== 'Activo' && $estadoFiltro !== 'Inactivo') {
    $estadoFiltro = '';
}

$error = null;
$clientes = array();
$sectores = array();
$totalDeuda = 0;

if ($valorBusqueda !== '' && mb_strlen($valorBusqueda, 'UTF-8') > 100) {
    $error = 'La búsqueda no puede superar 100 caracteres.';
} elseif (!function_exists('sqlsrv_query')) {
    error_log('La extensión SQLSRV no está disponible.');
    $error = 'La extensión SQLSRV no está disponible en el servidor.';
} else {
    require_once __DIR__ . '/conexion.php';

    $consultaSectores = sqlsrv_query(
        $conn,
        "SELECT DISTINCT LTRIM(RTRIM(txtsector)) AS sector
         FROM dbo.clientes
         WHERE txtsector IS NOT NULL AND LTRIM(RTRIM(txtsector)) <> ''
         ORDER BY LTRIM(RTRIM(txtsector)) ASC"
    );

    if ($consultaSectores !== false) {
        while ($filaSector = sqlsrv_fetch_array($consultaSectores, SQLSRV_FETCH_ASSOC)) {
            $sectores[] = $filaSector['sector'];
        }
        sqlsrv_free_stmt($consultaSectores);
    }

    if ($busquedaRealizada) {
        $sql = "
            SELECT
                c.Num_Cliente,
                LTRIM(RTRIM(c.razonsocial)) AS razonsocial,
                LTRIM(RTRIM(c.txtsector)) AS txtsector,
                LTRIM(RTRIM(c.txtciudad)) AS txtciudad,
                c.Estado_Cliente,
                c.Estado_Cliente_Internet,
                ISNULL(d.Deuda, 0) AS Deuda,
                ISNULL(m.MesesMorosos, 0) AS MesesMorosos
            FROM dbo.clientes AS c
            OUTER APPLY (
                SELECT ROUND(SUM(n.notsaldo), 2) AS Deuda
                FROM dbo.notasmensuales AS n
                WHERE n.Num_Cliente = c.Num_Cliente
                  AND ISNULL(n.notsaldo, 0) > 0.01
                  AND (n.notanulada IS NULL OR n.notanulada = 0)
            ) AS d
            OUTER APPLY (
                SELECT COUNT(*) AS MesesMorosos
                FROM dbo.notasmensuales AS n
                WHERE n.Num_Cliente = c.Num_Cliente
                  AND ISNULL(n.notsaldo, 0) > 0.01
                  AND (n.notanulada IS NULL OR n.notanulada = 0)
            ) AS m
            WHERE 1 = 1
        ";

        $parametros = array();

        if ($vistaSinNombre) {
            $sql .= " AND c.Estado_Cliente = 'Inactivo'
                      AND (c.razonsocial IS NULL OR LTRIM(RTRIM(c.razonsocial)) = '')";
        } else {
            $sql .= " AND (c.Estado_Cliente <> 'Inactivo' OR c.Estado_Cliente IS NULL
                      OR (c.razonsocial IS NOT NULL AND LTRIM(RTRIM(c.razonsocial)) <> ''))";
        }

        $operadoresSql = array('=' => '=', '<=' => '<=', '>=' => '>=', '<' => '<', '>' => '>');
        $sql .= ' AND ISNULL(m.MesesMorosos, 0) ' . $operadoresSql[$operadorMorosidad] . ' ?';
        $parametros[] = array($mesesMorosidad, SQLSRV_PARAM_IN, SQLSRV_PHPTYPE_INT, SQLSRV_SQLTYPE_INT);

        if ($valorBusqueda !== '') {
            $sql .= "
                AND (
                    CAST(c.Num_Cliente AS NVARCHAR(100)) LIKE ?
                    OR c.razonsocial LIKE ?
                    OR c.txtsector LIKE ?
                    OR c.txtciudad LIKE ?
                )
            ";
            $termino = '%' . $valorBusqueda . '%';
            $parametros[] = array($termino, SQLSRV_PARAM_IN, SQLSRV_PHPTYPE_STRING('UTF-8'), SQLSRV_SQLTYPE_NVARCHAR('max'));
            $parametros[] = array($termino, SQLSRV_PARAM_IN, SQLSRV_PHPTYPE_STRING('UTF-8'), SQLSRV_SQLTYPE_NVARCHAR('max'));
            $parametros[] = array($termino, SQLSRV_PARAM_IN, SQLSRV_PHPTYPE_STRING('UTF-8'), SQLSRV_SQLTYPE_NVARCHAR('max'));
            $parametros[] = array($termino, SQLSRV_PARAM_IN, SQLSRV_PHPTYPE_STRING('UTF-8'), SQLSRV_SQLTYPE_NVARCHAR('max'));
        }

        if (!$vistaSinNombre && $estadoFiltro !== '') {
            $sql .= ' AND c.Estado_Cliente = ?';
            $parametros[] = array($estadoFiltro, SQLSRV_PARAM_IN, SQLSRV_PHPTYPE_STRING('UTF-8'), SQLSRV_SQLTYPE_NVARCHAR('max'));
        }

        if (count($sectoresSeleccionados) > 0) {
            $marcadores = array();
            foreach ($sectoresSeleccionados as $sectorSeleccionado) {
                $marcadores[] = '?';
                $parametros[] = array($sectorSeleccionado, SQLSRV_PARAM_IN, SQLSRV_PHPTYPE_STRING('UTF-8'), SQLSRV_SQLTYPE_NVARCHAR('max'));
            }
            $sql .= ' AND LTRIM(RTRIM(c.txtsector)) IN (' . implode(', ', $marcadores) . ')';
        }

        $sql .= "
            ORDER BY
                CASE WHEN ISNUMERIC(LTRIM(RTRIM(CAST(c.Num_Cliente AS NVARCHAR(100))))) = 1 THEN 0 ELSE 1 END ASC,
                CASE WHEN ISNUMERIC(LTRIM(RTRIM(CAST(c.Num_Cliente AS NVARCHAR(100))))) = 1
                     THEN CONVERT(BIGINT, LTRIM(RTRIM(CAST(c.Num_Cliente AS NVARCHAR(100))))) ELSE 0 END ASC,
                c.Num_Cliente ASC
        ";

        $consulta = sqlsrv_query($conn, $sql, $parametros);
        if ($consulta === false) {
            $errores = sqlsrv_errors();
            error_log('Error SQL al consultar clientes y deudas: ' . print_r($errores, true));
            $error = 'Ocurrió un error al consultar los clientes.';
        } else {
            while ($fila = sqlsrv_fetch_array($consulta, SQLSRV_FETCH_ASSOC)) {
                $clientes[] = $fila;
                $totalDeuda += isset($fila['Deuda']) ? (float)$fila['Deuda'] : 0;
            }
            sqlsrv_free_stmt($consulta);
            $totalDeuda = round($totalDeuda, 2);
        }
    }
}

if (isset($_GET['exportar']) && ($_GET['exportar'] === 'excel' || $_GET['exportar'] === 'sin_nombre') && !$error) {
    header('Content-Type: application/vnd.ms-excel; charset=UTF-8');
    $nombreArchivo = $vistaSinNombre ? 'contratos_inactivos_sin_nombre.xls' : 'clientes.xls';
    header('Content-Disposition: attachment; filename="' . $nombreArchivo . '"');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('Pragma: no-cache');

    echo "\xEF\xBB\xBF";
    echo '<!doctype html><html><head><meta charset="UTF-8"><style>@page{size:8.5in 11in;margin:.25in}body{font-family:Arial,sans-serif}table{width:100%;border-collapse:collapse;font-size:9pt}th,td{border:1px solid #666;padding:3px}thead{display:table-header-group}tr{page-break-inside:avoid}h2,h3,p{margin:4px 0}</style></head><body>'; 
    echo '<h2>' . escapar($nombreEmpresa) . '</h2>';
    echo '<p>Fecha de generación del reporte: ' . escapar($fechaGeneracion) . '</p>';
    echo '<h3>' . ($vistaSinNombre ? 'Contratos inactivos sin nombre' : 'Reporte de clientes') . '</h3>';
    echo '<table><thead><tr><th>Contrato</th><th>Razón social</th><th>Sector</th><th>Ciudad</th><th>Estado</th><th>Estado Internet</th><th>Meses morosos</th><th>Deuda</th></tr></thead><tbody>';
    foreach ($clientes as $cliente) {
        echo '<tr><td>' . escapar($cliente['Num_Cliente']) . '</td><td>' . escapar($cliente['razonsocial']) . '</td><td>' . escapar($cliente['txtsector']) . '</td><td>' . escapar($cliente['txtciudad']) . '</td><td>' . escapar($cliente['Estado_Cliente']) . '</td><td>' . escapar($cliente['Estado_Cliente_Internet']) . '</td><td>' . escapar(isset($cliente['MesesMorosos']) ? (int)$cliente['MesesMorosos'] : 0) . '</td><td>' . escapar(formatoMoneda(isset($cliente['Deuda']) ? $cliente['Deuda'] : 0)) . '</td></tr>';
    }
    echo '</tbody><tfoot><tr><th colspan="7">Total deuda según filtros</th><th>' . escapar(formatoMoneda($totalDeuda)) . '</th></tr></tfoot></table></body></html>';
    exit;
}
?>
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Listado de clientes - <?= escapar($nombreEmpresa) ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <style>
        body { background-color: #f5f7fb; }
        .page-header { background: linear-gradient(135deg, #0d6efd, #0b5ed7); }
        .filtros-sectores { display: grid; grid-template-columns: repeat(4, minmax(160px, 1fr)); gap: 8px 14px; max-height: 240px; overflow-y: auto; padding: 1rem; background: #fff; border: 1px solid #dee2e6; border-radius: .5rem; }
        .filtros-sectores .form-check { min-width: 0; }
        .filtros-sectores .form-check-label { overflow-wrap: anywhere; }
        .seleccionar-todos { font-weight: 600; }
        .table thead th { white-space: nowrap; }
        @media (max-width: 992px) { .filtros-sectores { grid-template-columns: repeat(3, minmax(150px, 1fr)); } }
        @media (max-width: 768px) { .filtros-sectores { grid-template-columns: repeat(2, minmax(140px, 1fr)); } }
        @media (max-width: 480px) { .filtros-sectores { grid-template-columns: 1fr; } }
    </style>
</head>
<body>
    <?php require_once __DIR__ . '/menu.php'; ?>

    <header class="page-header text-white py-4 mb-4 shadow-sm">
        <div class="container">
            <h1 class="h2 mb-1"><?= escapar($nombreEmpresa) ?></h1>
            <p class="mb-1 opacity-75">Listado de clientes y contratos pendientes de asignación</p>
            <small class="opacity-75">Reporte generado: <?= escapar($fechaGeneracion) ?></small>
        </div>
    </header>

    <main class="container pb-5">
        <?php if ($error): ?><div class="alert alert-danger" role="alert"><?= escapar($error) ?></div><?php endif; ?>

        <section class="card shadow-sm mb-4">
            <div class="card-header bg-white py-3"><h2 class="h5 mb-0">Filtros</h2></div>
            <div class="card-body">
                <form method="get" id="formulario-filtros">
                    <input type="hidden" name="buscar" value="1">
                    <div class="row g-3 align-items-end mb-4">
                        <div class="col-12 col-lg-4">
                            <label for="q" class="form-label">Buscar</label>
                            <input id="q" name="q" type="search" class="form-control" maxlength="100" value="<?= escapar($valorBusqueda) ?>" placeholder="Número, razón social, sector o ciudad">
                            <div class="form-text">Los resultados se actualizan al escribir.</div>
                        </div>
                        <div class="col-12 col-sm-6 col-lg-2">
                            <label for="estado" class="form-label">Estado</label>
                            <select id="estado" name="estado" class="form-select" <?= $vistaSinNombre ? 'disabled' : '' ?>>
                                <option value=""<?= $estadoFiltro === '' ? ' selected' : '' ?>>Todos</option>
                                <option value="Activo"<?= $estadoFiltro === 'Activo' ? ' selected' : '' ?>>Activos</option>
                                <option value="Inactivo"<?= $estadoFiltro === 'Inactivo' ? ' selected' : '' ?>>Inactivos</option>
                            </select>
                            <?php if ($vistaSinNombre): ?><input type="hidden" name="estado" value="Inactivo"><?php endif; ?>
                        </div>
                        <div class="col-12 col-sm-6 col-lg-3">
                            <label for="vista" class="form-label">Tipo de listado</label>
                            <select id="vista" name="vista" class="form-select">
                                <option value="clientes"<?= !$vistaSinNombre ? ' selected' : '' ?>>Clientes (sin contratos inactivos sin nombre)</option>
                                <option value="sin_nombre"<?= $vistaSinNombre ? ' selected' : '' ?>>Contratos inactivos sin nombre</option>
                            </select>
                        </div>
                        <div class="col-12 col-lg-3">
                            <label class="form-label">Meses de morosidad</label>
                            <div class="input-group">
                                <select id="morosidad_operador" name="morosidad_operador" class="form-select" style="max-width: 90px" aria-label="Operador de morosidad">
                                    <?php foreach (array('=', '<=', '>=', '<', '>') as $operador): ?><option value="<?= $operador ?>"<?= $operadorMorosidad === $operador ? ' selected' : '' ?>><?= $operador ?></option><?php endforeach; ?>
                                </select>
                                <select id="morosidad_meses" name="morosidad_meses" class="form-select" aria-label="Cantidad de meses morosos">
                                    <?php for ($mes = 0; $mes <= 12; $mes++): ?><option value="<?= $mes ?>"<?= $mesesMorosidad === $mes ? ' selected' : '' ?>><?= $mes ?> <?= $mes === 1 ? 'mes' : 'meses' ?></option><?php endfor; ?>
                                </select>
                            </div>
                        </div>
                    </div>

                    <fieldset class="mb-4">
                        <legend class="fs-6 fw-semibold mb-2">Sectores</legend>
                        <div class="form-check seleccionar-todos mb-2"><input type="checkbox" class="form-check-input" id="seleccionar-todos"><label class="form-check-label" for="seleccionar-todos">Seleccionar todas las zonas</label></div>
                        <div class="filtros-sectores">
                            <?php foreach ($sectores as $indice => $sector): ?>
                                <div class="form-check"><input type="checkbox" class="form-check-input sector-checkbox" id="sector-<?= (int)$indice ?>" name="sector[]" value="<?= escapar($sector) ?>"<?= isset($sectoresSeleccionados[$sector]) ? ' checked' : '' ?>><label class="form-check-label" for="sector-<?= (int)$indice ?>"><?= escapar($sector) ?></label></div>
                            <?php endforeach; ?>
                        </div>
                    </fieldset>

                    <div class="d-flex flex-wrap gap-2">
                        <button type="submit" class="btn btn-primary">Filtrar</button>
                        <button type="submit" name="exportar" value="excel" class="btn btn-success">Exportar vista a Excel</button>
                        <button type="submit" name="exportar" value="sin_nombre" class="btn btn-warning">Excel de contratos sin nombre</button>
                        <a href="index.php" class="btn btn-outline-secondary">Limpiar filtros</a>
                    </div>
                </form>
            </div>
        </section>

        <?php if (!$busquedaRealizada && !$error): ?><div class="alert alert-info">Configura los filtros y pulsa <strong>Filtrar</strong> para ver los resultados.</div><?php endif; ?>

        <?php if ($busquedaRealizada || $error): ?>
            <div class="row g-3 mb-3">
                <div class="col-12 col-md-6"><div class="card shadow-sm h-100"><div class="card-body"><div class="text-secondary small"><?= $vistaSinNombre ? 'Contratos inactivos sin nombre' : 'Clientes encontrados' ?></div><div class="fs-3 fw-semibold"><?= count($clientes) ?></div></div></div></div>
                <div class="col-12 col-md-6"><div class="card shadow-sm h-100 border-primary"><div class="card-body"><div class="text-secondary small">Total deuda según filtros</div><div class="fs-3 fw-bold text-primary"><?= escapar(formatoMoneda($totalDeuda)) ?></div></div></div></div>
            </div>

            <section class="card shadow-sm">
                <div class="card-header bg-white py-3"><h2 class="h5 mb-0"><?= $vistaSinNombre ? 'Contratos para asignar' : 'Resultados' ?></h2><?php if (!$vistaSinNombre): ?><small class="text-secondary">Los contratos inactivos sin nombre se muestran aparte.</small><?php endif; ?></div>
                <div class="table-responsive">
                    <table class="table table-striped table-hover align-middle mb-0">
                        <thead class="table-light"><tr><th>Contrato</th><th>Razón social</th><th>Sector</th><th>Ciudad</th><th>Estado</th><th>Estado Internet</th><th>Meses morosos</th><th class="text-end">Deuda</th></tr></thead>
                        <tbody>
                            <?php foreach ($clientes as $cliente): ?>
                                <?php
                                $meses = (int)(isset($cliente['MesesMorosos']) ? $cliente['MesesMorosos'] : 0);
                                if ($meses === 0) { $claseMorosidad = 'text-bg-success'; }
                                elseif ($meses === 1) { $claseMorosidad = 'text-bg-warning'; }
                                elseif ($meses <= 3) { $claseMorosidad = 'text-bg-danger'; }
                                else { $claseMorosidad = 'text-bg-dark'; }
                                ?>
                                <tr>
                                    <td><?= escapar($cliente['Num_Cliente']) ?></td><td><?= escapar($cliente['razonsocial']) ?></td><td><?= escapar($cliente['txtsector']) ?></td><td><?= escapar($cliente['txtciudad']) ?></td>
                                    <td><span class="badge <?= $cliente['Estado_Cliente'] === 'Activo' ? 'text-bg-success' : 'text-bg-secondary' ?>"><?= escapar($cliente['Estado_Cliente']) ?></span></td>
                                    <td><?= escapar($cliente['Estado_Cliente_Internet']) ?></td>
                                    <td><span class="badge <?= $claseMorosidad ?>"><?= $meses ?> <?= $meses === 1 ? 'mes' : 'meses' ?></span></td>
                                    <td class="text-end text-nowrap"><?= escapar(formatoMoneda(isset($cliente['Deuda']) ? $cliente['Deuda'] : 0)) ?></td>
                                </tr>
                            <?php endforeach; ?>
                            <?php if (count($clientes) === 0): ?><tr><td colspan="8" class="text-center text-secondary py-4"><?= $error ? 'Sin resultados disponibles.' : 'No se encontraron contratos para estos filtros.' ?></td></tr><?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </section>
        <?php endif; ?>
    </main>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        (function () {
            var seleccionarTodos = document.getElementById('seleccionar-todos');
            var sectores = document.querySelectorAll('.sector-checkbox');
            var formulario = document.getElementById('formulario-filtros');
            var campoBusqueda = document.getElementById('q');
            var temporizadorBusqueda = null;

            function actualizarSeleccionTodos() {
                var marcados = 0;
                for (var i = 0; i < sectores.length; i++) { if (sectores[i].checked) { marcados++; } }
                seleccionarTodos.checked = (marcados === sectores.length && sectores.length > 0);
                seleccionarTodos.indeterminate = (marcados > 0 && marcados < sectores.length);
            }

            seleccionarTodos.addEventListener('change', function () {
                for (var i = 0; i < sectores.length; i++) { sectores[i].checked = seleccionarTodos.checked; }
                seleccionarTodos.indeterminate = false;
            });
            for (var i = 0; i < sectores.length; i++) { sectores[i].addEventListener('change', actualizarSeleccionTodos); }
            campoBusqueda.addEventListener('input', function () {
                window.clearTimeout(temporizadorBusqueda);
                temporizadorBusqueda = window.setTimeout(function () { formulario.submit(); }, 500);
            });
            actualizarSeleccionTodos();
        }());
    </script>
</body>
</html>

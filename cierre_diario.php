<?php
/* Compatible con PHP 5.6.30. Cierre diario de cobranza con conceptos y mes facturado. */
$zonaHoraria = getenv('APP_TIMEZONE');
if ($zonaHoraria === false || $zonaHoraria === '') {
    $zonaHoraria = 'America/Caracas';
}
date_default_timezone_set($zonaHoraria);
require_once __DIR__ . '/auth.php';

function escaparCierre($valor)
{
    if ($valor instanceof DateTimeInterface) {
        $valor = $valor->format('d/m/Y H:i:s');
    } elseif (is_object($valor) && !method_exists($valor, '__toString')) {
        $valor = '[valor no imprimible]';
    }
    return htmlspecialchars((string)$valor, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function formatoMonedaCierre($valor)
{
    return number_format(is_numeric($valor) ? (float)$valor : 0, 2, ',', '.');
}

function fechaValidaCierre($fecha)
{
    if (!preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/', $fecha, $partes)) {
        return false;
    }
    return checkdate((int)$partes[2], (int)$partes[3], (int)$partes[1]);
}

function mesConceptoCierre($fecha)
{
    if ($fecha instanceof DateTimeInterface) {
        $numeroMes = (int)$fecha->format('n');
    } else {
        $marcaTiempo = strtotime((string)$fecha);
        if ($marcaTiempo === false) {
            return '';
        }
        $numeroMes = (int)date('n', $marcaTiempo);
    }
    $meses = array(1 => 'ENERO', 'FEBRERO', 'MARZO', 'ABRIL', 'MAYO', 'JUNIO', 'JULIO', 'AGOSTO', 'SEPTIEMBRE', 'OCTUBRE', 'NOVIEMBRE', 'DICIEMBRE');
    return isset($meses[$numeroMes]) ? $meses[$numeroMes] : '';
}

function conceptoPagadoCierre($concepto, $codigo, $fechaFactura)
{
    $concepto = trim((string)$concepto);
    if ($concepto === '') {
        $concepto = 'Concepto ' . trim((string)$codigo);
    }
    if (strtolower($concepto) === 'mensualidad') {
        $mes = mesConceptoCierre($fechaFactura);
        if ($mes !== '') {
            $concepto .= ' - ' . $mes;
        }
    }
    return $concepto;
}

function mesAnioCierre($fecha)
{
    if ($fecha instanceof DateTimeInterface) {
        $mes = (int)$fecha->format('n');
        $anio = $fecha->format('Y');
    } else {
        $marcaTiempo = strtotime((string)$fecha);
        if ($marcaTiempo === false) {
            return 'MES NO DISPONIBLE';
        }
        $mes = (int)date('n', $marcaTiempo);
        $anio = date('Y', $marcaTiempo);
    }
    $meses = array(1 => 'ENERO', 'FEBRERO', 'MARZO', 'ABRIL', 'MAYO', 'JUNIO', 'JULIO', 'AGOSTO', 'SEPTIEMBRE', 'OCTUBRE', 'NOVIEMBRE', 'DICIEMBRE');
    return $meses[$mes] . ' ' . $anio;
}

$fechaHoy = date('Y-m-d');
$fechaDesde = isset($_GET['fecha_desde']) ? trim((string)$_GET['fecha_desde']) : $fechaHoy;
$fechaHasta = isset($_GET['fecha_hasta']) ? trim((string)$_GET['fecha_hasta']) : $fechaHoy;
$cobradorSeleccionado = isset($_GET['cobrador']) ? trim((string)$_GET['cobrador']) : '';
$busquedaRealizada = isset($_GET['generar']) || isset($_GET['exportar']);
$mostrarZonas = !$busquedaRealizada || isset($_GET['mostrar_zonas']);
$exportarExcel = isset($_GET['exportar']) && $_GET['exportar'] === 'excel';

$error = null;
$clientes = array();
$desglosePorRecibo = array();
$cobradores = array();
$totalMontoUsd = 0;
$totalDescuento = 0;
$totalMontoRegistro = 0;

if (!function_exists('sqlsrv_query')) {
    error_log('La extensión SQLSRV no está disponible.');
    $error = 'La extensión SQLSRV no está disponible en el servidor.';
} else {
    require_once __DIR__ . '/conexion.php';

    $consultaCobradores = sqlsrv_query($conn, "SELECT codcobrador, nomcobrador FROM dbo.cobrador ORDER BY nomcobrador ASC, codcobrador ASC");
    if ($consultaCobradores === false) {
        error_log('Error SQL al consultar cobradores: ' . print_r(sqlsrv_errors(), true));
        $error = 'No se pudo cargar la lista de cobradores.';
    } else {
        while ($filaCobrador = sqlsrv_fetch_array($consultaCobradores, SQLSRV_FETCH_ASSOC)) {
            $cobradores[] = $filaCobrador;
        }
        sqlsrv_free_stmt($consultaCobradores);
    }

    if ($busquedaRealizada && !$error) {
        if (!fechaValidaCierre($fechaDesde) || !fechaValidaCierre($fechaHasta)) {
            $error = 'Indica fechas válidas para generar el reporte.';
        } elseif ($fechaDesde > $fechaHasta) {
            $error = 'La fecha desde no puede ser posterior a la fecha hasta.';
        } elseif (strlen($cobradorSeleccionado) > 100) {
            $error = 'El cobrador seleccionado no es válido.';
        } else {
            $sql = "
                SELECT r.Numero_Recibo, r.Num_Cliente,
                       LTRIM(RTRIM(c.razonsocial)) AS razonsocial,
                       LTRIM(RTRIM(c.rifced)) AS rifced,
                       LTRIM(RTRIM(c.txtsector)) AS deszona,
                       r.Fecha_Ingreso,
                       LTRIM(RTRIM(r.codcobrador)) AS codcobrador,
                       LTRIM(RTRIM(cob.nomcobrador)) AS cobrador,
                       LTRIM(RTRIM(r.nrocontrol)) AS nrocontrol,
                       ISNULL(moneda.MontoUSD, 0) AS MontoUSD,
                       ISNULL(descuentos.Descuento, 0) AS Descuento,
                       ISNULL(r.Monto_Recibo, 0) AS Monto_Registro
                FROM dbo.recibos AS r
                LEFT JOIN dbo.clientes AS c ON c.Num_Cliente = r.Num_Cliente
                LEFT JOIN dbo.cobrador AS cob ON cob.codcobrador = r.codcobrador
                LEFT JOIN (
                    SELECT Numero_Recibo, SUM(ISNULL(Monto_MExtranjera, 0)) AS MontoUSD
                    FROM dbo.detrecibos GROUP BY Numero_Recibo
                ) AS moneda ON moneda.Numero_Recibo = r.Numero_Recibo
                LEFT JOIN (
                    SELECT nr.Numero_Recibo, SUM(ISNULL(n.notdescto, 0)) AS Descuento
                    FROM dbo.notasrecibos AS nr
                    INNER JOIN dbo.notascobro AS n ON n.notnro = nr.Numero_Documento
                    GROUP BY nr.Numero_Recibo
                ) AS descuentos ON descuentos.Numero_Recibo = r.Numero_Recibo
                WHERE r.Fecha_Ingreso >= CAST(? AS date)
                  AND r.Fecha_Ingreso < DATEADD(day, 1, CAST(? AS date))
                  AND r.estadorecibo = 'V'
            ";
            $parametros = array($fechaDesde, $fechaHasta);
            if ($cobradorSeleccionado !== '') {
                $sql .= ' AND r.codcobrador = ?';
                $parametros[] = $cobradorSeleccionado;
            }
            $sql .= ' ORDER BY r.Fecha_Ingreso, r.Numero_Recibo';

            $consulta = sqlsrv_query($conn, $sql, $parametros);
            if ($consulta === false) {
                error_log('Error SQL al generar el cierre diario: ' . print_r(sqlsrv_errors(), true));
                $error = 'Ocurrió un error al consultar los recibos del cierre.';
            } else {
                while ($fila = sqlsrv_fetch_array($consulta, SQLSRV_FETCH_ASSOC)) {
                    $clientes[] = $fila;
                    $totalMontoUsd += (float)$fila['MontoUSD'];
                    $totalDescuento += (float)$fila['Descuento'];
                    $totalMontoRegistro += (float)$fila['Monto_Registro'];
                }
                sqlsrv_free_stmt($consulta);
                $totalMontoUsd = round($totalMontoUsd, 2);
                $totalDescuento = round($totalDescuento, 2);
                $totalMontoRegistro = round($totalMontoRegistro, 2);
            }

            if (!$error) {
                $sqlDetalle = "
                    SELECT r.Numero_Recibo,
                           nr.Numero_Documento,
                           nr.Monto_Aplicado,
                           dn.notnromensual,
                           nm.notfching AS FechaFactura,
                           nm.notfchvencimiento AS FechaVencimiento,
                           nm.nottotmonto AS TotalNotaMensual,
                           nm.notsaldo AS SaldoActual,
                           dn.lineafactura,
                           dn.codconcep,
                           cp.condesc AS Concepto,
                           dn.subtotal,
                           dn.porcimpuesto AS PorcentajeIVA,
                           ROUND(ISNULL(dn.subtotal, 0) * ISNULL(dn.porcimpuesto, 0) / 100.0, 2) AS MontoIVA,
                           dn.dsctosubtotal,
                           dn.ncrsubtotal,
                           ROUND(ISNULL(dn.subtotal, 0)
                               + (ISNULL(dn.subtotal, 0) * ISNULL(dn.porcimpuesto, 0) / 100.0)
                               - ISNULL(dn.dsctosubtotal, 0)
                               - ISNULL(dn.ncrsubtotal, 0), 2) AS TotalConIVA
                    FROM dbo.recibos AS r
                    INNER JOIN dbo.notasrecibos AS nr ON nr.Numero_Recibo = r.Numero_Recibo
                    INNER JOIN dbo.detnotascobro AS dn ON dn.notnro = nr.Numero_Documento
                    LEFT JOIN dbo.notasmensuales AS nm ON nm.notnromensual = dn.notnromensual
                    LEFT JOIN dbo.conceptospago AS cp ON cp.codconcep = dn.codconcep
                    WHERE r.Fecha_Ingreso >= CAST(? AS date)
                      AND r.Fecha_Ingreso < DATEADD(day, 1, CAST(? AS date))
                      AND r.estadorecibo = 'V'
                ";
                $parametrosDetalle = array($fechaDesde, $fechaHasta);
                if ($cobradorSeleccionado !== '') {
                    $sqlDetalle .= ' AND r.codcobrador = ?';
                    $parametrosDetalle[] = $cobradorSeleccionado;
                }
                $sqlDetalle .= ' ORDER BY r.Numero_Recibo, nr.Numero_Documento, dn.lineafactura';
                $consultaDetalle = sqlsrv_query($conn, $sqlDetalle, $parametrosDetalle);
                if ($consultaDetalle === false) {
                    error_log('Error SQL al consultar desglose de recibos: ' . print_r(sqlsrv_errors(), true));
                    $error = 'Se consultaron los recibos, pero ocurrió un error al cargar el detalle de lo pagado.';
                } else {
                    while ($filaDetalle = sqlsrv_fetch_array($consultaDetalle, SQLSRV_FETCH_ASSOC)) {
                        $numeroRecibo = (string)$filaDetalle['Numero_Recibo'];
                        $numeroDocumento = (string)$filaDetalle['Numero_Documento'];
                        if (!isset($desglosePorRecibo[$numeroRecibo])) {
                            $desglosePorRecibo[$numeroRecibo] = array();
                        }
                        if (!isset($desglosePorRecibo[$numeroRecibo][$numeroDocumento])) {
                            $desglosePorRecibo[$numeroRecibo][$numeroDocumento] = array(
                                'resumen' => $filaDetalle,
                                'conceptos' => array()
                            );
                        }
                        $desglosePorRecibo[$numeroRecibo][$numeroDocumento]['conceptos'][] = $filaDetalle;
                    }
                    sqlsrv_free_stmt($consultaDetalle);
                }
            }
        }
    }
}

if ($exportarExcel && !$error) {
    header('Content-Type: application/vnd.ms-excel; charset=UTF-8');
    header('Content-Disposition: attachment; filename="cierre_diario_' . $fechaDesde . '_' . $fechaHasta . '.xls"');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('Pragma: no-cache');
    echo "\xEF\xBB\xBF";
    echo '<!doctype html><html><head><meta charset="UTF-8"><style>body{font-family:Arial,sans-serif}table{border-collapse:collapse;font-size:10pt}th,td{border:1px solid #666;padding:4px}th{background:#e9ecef}</style></head><body>';
    echo '<h2>Cable Tuy C.A. - Cuadre diario de cobranza</h2><p>Fecha desde: ' . escaparCierre($fechaDesde) . ' &nbsp; Fecha hasta: ' . escaparCierre($fechaHasta) . '</p>';
    echo '<table><thead><tr><th>Num Cliente</th>';
    if ($mostrarZonas) { echo '<th>Zona</th>'; }
    echo '<th>Razón social</th><th>RIF/Cédula</th><th>Fecha ingreso</th><th>Cobrador</th><th>Nro. control</th><th>Monto USD</th><th>Descuento</th><th>Monto registro</th></tr></thead><tbody>';
    foreach ($clientes as $cliente) {
        echo '<tr><td>' . escaparCierre($cliente['Num_Cliente']) . '</td>';
        if ($mostrarZonas) { echo '<td>' . escaparCierre($cliente['deszona']) . '</td>'; }
        echo '<td>' . escaparCierre($cliente['razonsocial']) . '</td><td>' . escaparCierre($cliente['rifced']) . '</td><td>' . escaparCierre($cliente['Fecha_Ingreso']) . '</td><td>' . escaparCierre($cliente['cobrador']) . '</td><td>' . escaparCierre($cliente['nrocontrol']) . '</td><td>' . escaparCierre(formatoMonedaCierre($cliente['MontoUSD'])) . '</td><td>' . escaparCierre(formatoMonedaCierre($cliente['Descuento'])) . '</td><td>' . escaparCierre(formatoMonedaCierre($cliente['Monto_Registro'])) . '</td></tr>';
        $numeroRecibo = (string)$cliente['Numero_Recibo'];
        echo '<tr><td colspan="' . ($mostrarZonas ? '10' : '9') . '"><strong>Desglose de lo pagado — Recibo ' . escaparCierre($numeroRecibo) . '</strong>';
        if (isset($desglosePorRecibo[$numeroRecibo]) && count($desglosePorRecibo[$numeroRecibo])) {
            foreach ($desglosePorRecibo[$numeroRecibo] as $documento) {
                $resumen = $documento['resumen'];
                echo '<p class="subtitulo"><strong>Documento ' . escaparCierre($resumen['Numero_Documento']) . '</strong> — Aplicado en recibo: ' . escaparCierre(formatoMonedaCierre($resumen['Monto_Aplicado'])) . '</p>';
                echo '<table class="detalle"><thead><tr><th>Línea</th><th>Concepto pagado</th><th>Subtotal sin IVA</th><th>% IVA</th><th>IVA</th><th>Descuento</th><th>Nota de crédito</th><th>Total con IVA</th></tr></thead><tbody>';
                foreach ($documento['conceptos'] as $detalle) {
                    $conceptoPagado = conceptoPagadoCierre($detalle['Concepto'], $detalle['codconcep'], $detalle['FechaFactura']);
                    echo '<tr><td>' . escaparCierre($detalle['lineafactura']) . '</td><td>' . escaparCierre($conceptoPagado) . '</td><td>' . escaparCierre(formatoMonedaCierre($detalle['subtotal'])) . '</td><td>' . escaparCierre(formatoMonedaCierre($detalle['PorcentajeIVA'])) . '</td><td>' . escaparCierre(formatoMonedaCierre($detalle['MontoIVA'])) . '</td><td>' . escaparCierre(formatoMonedaCierre($detalle['dsctosubtotal'])) . '</td><td>' . escaparCierre(formatoMonedaCierre($detalle['ncrsubtotal'])) . '</td><td>' . escaparCierre(formatoMonedaCierre($detalle['TotalConIVA'])) . '</td></tr>';
                }
                echo '</tbody></table>';
            }
        } else {
            echo '<p>Sin detalle de documentos/conceptos asociado.</p>';
        }
        echo '</td></tr>';
    }
    echo '</tbody><tfoot><tr><th colspan="' . ($mostrarZonas ? '7' : '6') . '">Totales recibos</th><th>' . escaparCierre(formatoMonedaCierre($totalMontoUsd)) . '</th><th>' . escaparCierre(formatoMonedaCierre($totalDescuento)) . '</th><th>' . escaparCierre(formatoMonedaCierre($totalMontoRegistro)) . '</th></tr></tfoot></table></body></html>';
    exit;
}
?>
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Cierre diario de cobranza - Cable Tuy C.A.</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <style>
        body { background-color: #f5f7fb; }
        .page-header { background: linear-gradient(135deg, #0d6efd, #0b5ed7); }
        .table thead th { white-space: nowrap; }
        .fila-detalle { background-color: #f8f9fa; }
        .tabla-detalle { font-size: .9rem; }
    </style>
</head>
<body>
<?php require_once __DIR__ . '/menu.php'; ?>

<header class="page-header text-white py-4 mb-4 shadow-sm"><div class="container"><h1 class="h2 mb-1">Cable Tuy C.A.</h1><p class="mb-0 opacity-75">Cuadre diario de cobranza</p></div></header>
<main class="container pb-5">
    <?php if ($error): ?><div class="alert alert-danger" role="alert"><?= escaparCierre($error) ?></div><?php endif; ?>
    <section class="card shadow-sm mb-4">
        <div class="card-header bg-white py-3"><h2 class="h5 mb-0">Filtros del reporte</h2></div>
        <div class="card-body">
            <form method="get" action="cierre_diario.php"><input type="hidden" name="generar" value="1">
                <div class="row g-3 align-items-end">
                    <div class="col-12 col-sm-6 col-lg-3"><label for="fecha_desde" class="form-label">Fecha desde</label><input type="date" class="form-control" id="fecha_desde" name="fecha_desde" value="<?= escaparCierre($fechaDesde) ?>" required></div>
                    <div class="col-12 col-sm-6 col-lg-3"><label for="fecha_hasta" class="form-label">Fecha hasta</label><input type="date" class="form-control" id="fecha_hasta" name="fecha_hasta" value="<?= escaparCierre($fechaHasta) ?>" required></div>
                    <div class="col-12 col-lg-4"><label for="cobrador" class="form-label">Cobrador</label><select class="form-select" id="cobrador" name="cobrador"><option value="">Todos</option>
                        <?php foreach ($cobradores as $filaCobrador): ?><?php $codigoCobrador = trim((string)$filaCobrador['codcobrador']); ?><option value="<?= escaparCierre($codigoCobrador) ?>"<?= $cobradorSeleccionado === $codigoCobrador ? ' selected' : '' ?>><?= escaparCierre($filaCobrador['nomcobrador']) ?></option><?php endforeach; ?>
                    </select></div>
                    <div class="col-12 col-lg-2"><div class="form-check mb-2"><input class="form-check-input" type="checkbox" id="mostrar_zonas" name="mostrar_zonas" value="1"<?= $mostrarZonas ? ' checked' : '' ?>><label class="form-check-label" for="mostrar_zonas">Mostrar zonas</label></div></div>
                </div>
                <div class="d-flex flex-wrap gap-2 mt-4"><button type="submit" class="btn btn-primary">Generar</button><button type="submit" name="exportar" value="excel" class="btn btn-success">Exportar a Excel</button><a href="index.php" class="btn btn-outline-secondary">Volver a clientes</a></div>
            </form>
        </div>
    </section>
    <?php if ($busquedaRealizada && !$error): ?>
        <div class="row g-3 mb-3">
            <div class="col-12 col-md-4"><div class="card shadow-sm h-100"><div class="card-body"><div class="text-secondary small">Recibos vigentes</div><div class="fs-3 fw-semibold"><?= count($clientes) ?></div></div></div></div>
            <div class="col-12 col-md-4"><div class="card shadow-sm h-100"><div class="card-body"><div class="text-secondary small">Total descuento</div><div class="fs-3 fw-bold"><?= escaparCierre(formatoMonedaCierre($totalDescuento)) ?></div></div></div></div>
            <div class="col-12 col-md-4"><div class="card shadow-sm h-100 border-primary"><div class="card-body"><div class="text-secondary small">Total monto registrado</div><div class="fs-3 fw-bold text-primary"><?= escaparCierre(formatoMonedaCierre($totalMontoRegistro)) ?></div></div></div></div>
        </div>
        <section class="card shadow-sm">
            <div class="card-header bg-white py-3"><h2 class="h5 mb-1">Resultados y desglose de pagos</h2><small class="text-secondary">Desde <?= escaparCierre($fechaDesde) ?> hasta <?= escaparCierre($fechaHasta) ?></small></div>
            <div class="table-responsive"><table class="table table-striped table-hover align-middle mb-0">
                <thead class="table-light"><tr><th>Num Cliente</th><?php if ($mostrarZonas): ?><th>Zona</th><?php endif; ?><th>Razón social</th><th>RIF/Cédula</th><th>Fecha ingreso</th><th>Cobrador</th><th>Nro. control</th><th>Monto USD</th><th>Descuento</th><th>Monto registro</th></tr></thead>
                <tbody>
                    <?php foreach ($clientes as $cliente): ?>
                        <tr><td><?= escaparCierre($cliente['Num_Cliente']) ?></td><?php if ($mostrarZonas): ?><td><?= escaparCierre($cliente['deszona']) ?></td><?php endif; ?><td><?= escaparCierre($cliente['razonsocial']) ?></td><td><?= escaparCierre($cliente['rifced']) ?></td><td><?= escaparCierre($cliente['Fecha_Ingreso']) ?></td><td><?= escaparCierre($cliente['cobrador']) ?></td><td><?= escaparCierre($cliente['nrocontrol']) ?></td><td><?= escaparCierre(formatoMonedaCierre($cliente['MontoUSD'])) ?></td><td><?= escaparCierre(formatoMonedaCierre($cliente['Descuento'])) ?></td><td><?= escaparCierre(formatoMonedaCierre($cliente['Monto_Registro'])) ?></td></tr>
                        <?php $numeroRecibo = (string)$cliente['Numero_Recibo']; ?>
                        <tr class="fila-detalle"><td colspan="<?= $mostrarZonas ? '10' : '9' ?>"><strong>Desglose de lo pagado — Recibo <?= escaparCierre($numeroRecibo) ?></strong>
                            <?php if (isset($desglosePorRecibo[$numeroRecibo]) && count($desglosePorRecibo[$numeroRecibo])): ?>
                                <?php foreach ($desglosePorRecibo[$numeroRecibo] as $documento): ?>
                                    <?php $resumen = $documento['resumen']; ?>
                                    <div class="mt-2 p-2 bg-white border rounded">
                                        <div><strong>Documento <?= escaparCierre($resumen['Numero_Documento']) ?></strong> | Aplicado en recibo: <strong><?= escaparCierre(formatoMonedaCierre($resumen['Monto_Aplicado'])) ?></strong></div>
                                        <div class="table-responsive mt-2"><table class="table table-sm table-bordered tabla-detalle mb-0"><thead class="table-light"><tr><th>Línea</th><th>Concepto pagado</th><th>Subtotal sin IVA</th><th>% IVA</th><th>IVA</th><th>Descuento</th><th>Nota de crédito</th><th>Total con IVA</th></tr></thead><tbody>
                                            <?php foreach ($documento['conceptos'] as $detalle): ?><?php $conceptoPagado = conceptoPagadoCierre($detalle['Concepto'], $detalle['codconcep'], $detalle['FechaFactura']); ?><tr><td><?= escaparCierre($detalle['lineafactura']) ?></td><td><?= escaparCierre($conceptoPagado) ?></td><td><?= escaparCierre(formatoMonedaCierre($detalle['subtotal'])) ?></td><td><?= escaparCierre(formatoMonedaCierre($detalle['PorcentajeIVA'])) ?></td><td><?= escaparCierre(formatoMonedaCierre($detalle['MontoIVA'])) ?></td><td><?= escaparCierre(formatoMonedaCierre($detalle['dsctosubtotal'])) ?></td><td><?= escaparCierre(formatoMonedaCierre($detalle['ncrsubtotal'])) ?></td><td><?= escaparCierre(formatoMonedaCierre($detalle['TotalConIVA'])) ?></td></tr><?php endforeach; ?>
                                        </tbody></table></div>
                                    </div>
                                <?php endforeach; ?>
                            <?php else: ?><div class="small text-secondary mt-1">Sin detalle de documentos/conceptos asociado.</div><?php endif; ?>
                        </td></tr>
                    <?php endforeach; ?>
                    <?php if (!count($clientes)): ?><tr><td colspan="<?= $mostrarZonas ? '10' : '9' ?>" class="text-center text-secondary py-4">No se encontraron recibos vigentes para estos filtros.</td></tr><?php endif; ?>
                </tbody>
                <tfoot class="table-light"><tr><th colspan="<?= $mostrarZonas ? '7' : '6' ?>">Totales recibos</th><th class="text-end"><?= escaparCierre(formatoMonedaCierre($totalMontoUsd)) ?></th><th><?= escaparCierre(formatoMonedaCierre($totalDescuento)) ?></th><th><?= escaparCierre(formatoMonedaCierre($totalMontoRegistro)) ?></th></tr></tfoot>
            </table></div>
        </section>
    <?php elseif (!$busquedaRealizada && !$error): ?>
        <div class="alert alert-info">Selecciona el rango de fechas y pulsa <strong>Generar</strong> para consultar el cierre diario.</div>
    <?php endif; ?>
</main>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>

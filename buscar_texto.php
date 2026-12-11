<?php
/* Compatible con PHP 5.6.30. */
$zonaHoraria = getenv('APP_TIMEZONE');
if ($zonaHoraria === false || $zonaHoraria === '') {
    $zonaHoraria = 'America/Bogota';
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

function identificadorSql($valor)
{
    return '[' . str_replace(']', ']]', $valor) . ']';
}

function sqlsrvBuscarTexto($conexion, $sql, $parametros)
{
    $sentencia = sqlsrv_query($conexion, $sql, $parametros);
    if ($sentencia === false) {
        throw new RuntimeException('Error al consultar la base de datos.');
    }
    return $sentencia;
}

if (!isset($_SESSION['csrf'])) {
    try {
        $_SESSION['csrf'] = crearTokenCsrf();
    } catch (Exception $e) {
        error_log($e->getMessage());
        die('No se pudo iniciar el formulario de forma segura.');
    }
}

$valorBusqueda = '';
if (isset($_POST['busqueda'])) {
    $valorBusqueda = trim((string)$_POST['busqueda']);
} elseif (isset($_GET['q'])) {
    $valorBusqueda = trim((string)$_GET['q']);
}
$error = null;
$resultados = array();

if ($_SERVER['REQUEST_METHOD'] === 'POST' &&
    (!isset($_POST['csrf']) || !hash_equals($_SESSION['csrf'], (string)$_POST['csrf']))) {
    $error = 'La sesión del formulario no es válida. Recarga la página.';
    $valorBusqueda = '';
}

if ($valorBusqueda !== '' && $error === null) {
    if (!function_exists('mb_strlen') || mb_strlen($valorBusqueda, 'UTF-8') > 100) {
        $error = function_exists('mb_strlen')
            ? 'El texto de búsqueda no puede superar 100 caracteres.'
            : 'La extensión mbstring de PHP debe estar habilitada.';
    } else {
        require_once __DIR__ . '/conexion.php';
        try {
            $sqlColumnas = "
                SELECT s.name AS schema_name,
                       t.name AS table_name,
                       c.name AS column_name
                FROM sys.columns AS c
                JOIN sys.tables AS t ON c.object_id = t.object_id
                JOIN sys.schemas AS s ON t.schema_id = s.schema_id
                WHERE c.system_type_id IN (167, 175, 231, 239)
                ORDER BY s.name, t.name, c.column_id
            ";
            $consultaColumnas = sqlsrvBuscarTexto($conn, $sqlColumnas, array());

            while ($columna = sqlsrv_fetch_array($consultaColumnas, SQLSRV_FETCH_ASSOC)) {
                $tabla = identificadorSql($columna['schema_name']) . '.' .
                    identificadorSql($columna['table_name']);
                $nombreColumna = identificadorSql($columna['column_name']);
                $sql = 'SELECT TOP (100) * FROM ' . $tabla .
                    ' WHERE CAST(' . $nombreColumna . ' AS NVARCHAR(MAX)) LIKE ?';
                $consulta = sqlsrvBuscarTexto($conn, $sql, array('%' . $valorBusqueda . '%'));
                $filas = array();
                while ($fila = sqlsrv_fetch_array($consulta, SQLSRV_FETCH_ASSOC)) {
                    $filas[] = $fila;
                }
                if ($filas) {
                    $resultados[] = array(
                        'tabla' => $columna['schema_name'] . '.' . $columna['table_name'],
                        'columna' => $columna['column_name'],
                        'filas' => $filas
                    );
                }
            }
        } catch (Exception $e) {
            error_log($e->getMessage());
            error_log(print_r(sqlsrv_errors(), true));
            $error = 'Ocurrió un error al realizar la búsqueda.';
        }
    }
}
?>
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Buscar texto en la base de datos</title>
</head>
<body>
    <h1>Buscar texto en tablas SQL Server</h1>

    <?php if ($error): ?>
        <p role="alert"><?= escapar($error) ?></p>
    <?php endif; ?>

    <form method="post">
        <input type="hidden" name="csrf" value="<?= escapar($_SESSION['csrf']) ?>">
        <label for="busqueda">Texto a buscar:</label>
        <input id="busqueda" name="busqueda" maxlength="100"
               value="<?= escapar($valorBusqueda) ?>" required>
        <button type="submit">Buscar</button>
    </form>

    <?php if ($valorBusqueda !== '' && !$error): ?>
        <?php if (!$resultados): ?>
            <p>No se encontraron coincidencias.</p>
        <?php else: ?>
            <?php foreach ($resultados as $resultado): ?>
                <h2><?= escapar($resultado['tabla']) ?> — <?= escapar($resultado['columna']) ?></h2>
                <table border="1" cellpadding="6">
                    <thead>
                        <tr>
                            <?php foreach (array_keys($resultado['filas'][0]) as $nombreColumna): ?>
                                <th><?= escapar($nombreColumna) ?></th>
                            <?php endforeach; ?>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($resultado['filas'] as $fila): ?>
                            <tr>
                                <?php foreach ($fila as $valor): ?>
                                    <td><?= escapar($valor) ?></td>
                                <?php endforeach; ?>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endforeach; ?>
        <?php endif; ?>
    <?php endif; ?>
</body>
</html>

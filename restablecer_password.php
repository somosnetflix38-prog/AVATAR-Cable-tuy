<?php
/* Restablecimiento seguro por consola. No ejecutar desde un navegador. */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

require_once __DIR__ . '/conexion.php';

if (!function_exists('password_hash') || !function_exists('password_verify')) {
    fwrite(STDERR, "Esta version de PHP no admite password_hash/password_verify.\n");
    exit(1);
}

if ($argc < 2) {
    fwrite(STDERR, "Uso: php restablecer_password.php CODIGO_USUARIO\n");
    exit(1);
}

$codigoUsuario = trim((string)$argv[1]);
if ($codigoUsuario === '') {
    fwrite(STDERR, "El codigo de usuario no puede estar vacio.\n");
    exit(1);
}

$nuevaClave = '';

if (is_readable('/dev/tty') && function_exists('passthru')) {
    fwrite(STDOUT, "Nueva contraseña: ");
    passthru('stty -echo');
    $nuevaClave = rtrim(fgets(STDIN), "\r\n");
    passthru('stty echo');
    fwrite(STDOUT, "\nConfirma la contraseña: ");
    passthru('stty -echo');
    $confirmacion = rtrim(fgets(STDIN), "\r\n");
    passthru('stty echo');
    fwrite(STDOUT, "\n");
} elseif (function_exists('readline')) {
    $nuevaClave = (string)readline('Nueva contraseña: ');
    $confirmacion = (string)readline('Confirma la contraseña: ');
} else {
    fwrite(STDOUT, "Nueva contraseña: ");
    $nuevaClave = rtrim(fgets(STDIN), "\r\n");
    fwrite(STDOUT, "Confirma la contraseña: ");
    $confirmacion = rtrim(fgets(STDIN), "\r\n");
}

if ($nuevaClave === '') {
    fwrite(STDERR, "La contraseña no puede estar vacia.\n");
    exit(1);
}

if (strlen($nuevaClave) < 8) {
    fwrite(STDERR, "La contraseña debe tener al menos 8 caracteres.\n");
    exit(1);
}

if (!hash_equals($nuevaClave, $confirmacion)) {
    fwrite(STDERR, "Las contraseñas no coinciden.\n");
    exit(1);
}

$hash = password_hash($nuevaClave, PASSWORD_DEFAULT);

if ($hash === false) {
    $nuevaClave = '';
    $confirmacion = '';
    fwrite(STDERR, "No se pudo generar el hash de contraseña.\n");
    exit(1);
}

$nuevaClave = '';

if (!sqlsrv_begin_transaction($conn)) {
    $confirmacion = '';
    fwrite(STDERR, "No se pudo iniciar la transaccion para restablecer la cuenta.\n");
    error_log(print_r(sqlsrv_errors(), true));
    exit(1);
}

$sql = 'UPDATE [dbo].[usuarios]
        SET [Clave_Usuario] = ?, [estado_usuario] = ?
        WHERE [Codigo_Usuario] = ?';
$sentencia = sqlsrv_query($conn, $sql, array($hash, 'Activo', $codigoUsuario));

if ($sentencia === false) {
    sqlsrv_rollback($conn);
    $confirmacion = '';
    fwrite(STDERR, "No se pudo actualizar la cuenta.\n");
    error_log(print_r(sqlsrv_errors(), true));
    exit(1);
}

$filas = sqlsrv_rows_affected($sentencia);
sqlsrv_free_stmt($sentencia);

if ($filas !== 1) {
    sqlsrv_rollback($conn);
    $confirmacion = '';
    fwrite(STDERR, "No existe exactamente una cuenta con ese Codigo_Usuario.\n");
    exit(1);
}

$sql = 'SELECT TOP 1 [Clave_Usuario]
        FROM [dbo].[usuarios]
        WHERE [Codigo_Usuario] = ? AND [estado_usuario] = ?';
$verificacion = sqlsrv_query($conn, $sql, array($codigoUsuario, 'Activo'));

if ($verificacion === false) {
    sqlsrv_rollback($conn);
    $confirmacion = '';
    fwrite(STDERR, "No se pudo verificar el hash guardado; no se aplicaron cambios.\n");
    error_log(print_r(sqlsrv_errors(), true));
    exit(1);
}

$usuario = sqlsrv_fetch_array($verificacion, SQLSRV_FETCH_ASSOC);
sqlsrv_free_stmt($verificacion);

if (
    !is_array($usuario)
    || !isset($usuario['Clave_Usuario'])
    || !is_string($usuario['Clave_Usuario'])
    || !password_verify($confirmacion, trim($usuario['Clave_Usuario']))
) {
    sqlsrv_rollback($conn);
    $confirmacion = '';
    fwrite(STDERR, "El hash guardado no coincide con la contraseña. No se aplicaron cambios. Verifique que Clave_Usuario admita al menos 60 caracteres y que la aplicación apunte a esta misma base de datos.\n");
    exit(1);
}

if (!sqlsrv_commit($conn)) {
    sqlsrv_rollback($conn);
    $confirmacion = '';
    fwrite(STDERR, "No se pudo confirmar el restablecimiento.\n");
    error_log(print_r(sqlsrv_errors(), true));
    exit(1);
}

$confirmacion = '';
fwrite(STDOUT, "Contraseña restablecida y cuenta activada correctamente.\n");

# Repo

Aplicación PHP para buscar texto en SQL Server y consultar/eliminar registros de facturas.

## Compatibilidad

El código PHP está escrito para **PHP 5.6.30**. Esa versión de PHP está fuera de soporte y ya no recibe actualizaciones de seguridad; úsala solo si no puedes actualizar el entorno y limita el acceso a la aplicación.

## Requisitos para AppServ en Windows

- PHP 5.6.30 de 32 bits, Thread Safe, compilado con VC11 (según el entorno indicado).
- La extensión `sqlsrv` correspondiente exactamente a esa versión de PHP, arquitectura x86, Thread Safe y VC11, habilitada en el `php.ini` que carga Apache. El controlador SQLSRV debe coincidir con la arquitectura y versión de PHP.
- `openssl` habilitado para generar tokens CSRF seguros y `mbstring` para validar y contar caracteres correctamente.
- Acceso de red a SQL Server y credenciales con permisos mínimos necesarios.

Después de configurar `php.ini`, reinicia Apache y comprueba desde `phpinfo()` que aparezcan `sqlsrv`, `openssl` y `mbstring`.

## Configuración de conexión

Define estas variables en el entorno del proceso de Apache; no guardes contraseñas en los archivos PHP:

- `DB_SERVER`: host/instancia de SQL Server.
- `DB_NAME`: base de datos.
- `DB_USER`: usuario de SQL Server.
- `DB_PASSWORD`: contraseña.

La aplicación las lee en `conexion.php` y abre la conexión usando la extensión `sqlsrv`.

## Acceso al sistema

`login.php` autentica contra `dbo.usuarios` usando `Codigo_Usuario` como usuario y `Clave_Usuario` como hash de contraseña. Solo permite el acceso a cuentas cuyo `estado_usuario` sea `Activo`; las páginas del sistema verifican la sesión antes de ejecutarse.

Las cuentas nuevas y restablecidas usan `password_hash()` en `Clave_Usuario`, validado con `password_verify()`. Para compatibilidad, el inicio de sesión también reconoce los hashes antiguos MD5 binarios codificados en Base64 (16 bytes) y los migra a `password_hash()` tras una autenticación correcta. No almacenes contraseñas en texto plano. La columna `dbo.usuarios.Clave_Usuario` debe admitir al menos 60 caracteres para hashes bcrypt; si no, el inicio de sesión seguirá aceptando temporalmente el hash antiguo y registrará el fallo de migración en el log del servidor.

Para restablecer una cuenta existente desde la consola del servidor, ejecuta:

```text
php restablecer_password.php CODIGO_USUARIO
```

El programa solicita la nueva contraseña dos veces sin mostrarla ni recibirla como argumento de línea de comandos. Verifica el hash que quedó guardado y solo confirma la operación si `password_verify()` lo valida; si la columna trunca el hash, revierte la transacción y lo informa. Debe ejecutarse con PHP desde el servidor y no desde un navegador. La columna `dbo.usuarios.Clave_Usuario` debe admitir al menos 60 caracteres para hashes bcrypt.

## Archivos

- `clientes.php`: muestra el listado de clientes de `dbo.clientes` y permite filtrar por texto y por estado activo/inactivo.
- `buscar_texto.php`: busca una cadena en las columnas de texto de las tablas de usuario. La búsqueda puede generar consultas en muchas tablas; restringe su acceso y úsala con cuidado en bases grandes.
- `eliminar_factura.php`: busca por número de control y permite eliminar solo registros seleccionados de `dbo.notascobro` y `dbo.recibos`. Verifica primero en un entorno de pruebas y conserva respaldos.
- `buscar_texto_todas_tablas.sql`: consulta SQL Server independiente de PHP.

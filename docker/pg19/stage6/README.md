# Etapa 6 · Recuperación y criterios de habilitación

El ensayo corresponde exclusivamente a la central sintética de este worktree, sab19_a y sab19_b. Los resultados se limitan al lote de arranque. Las empresas sintéticas se conservan para pruebas. Las empresas de uso real requieren bases, usuarios, dominios y directorios distintos. La aprobación de esta etapa es independiente de la autorización de acceso web.

## Objetivos propuestos para el uso local

- RPO máximo de 24 horas durante uso local, con una copia verificada diaria y otra antes de migraciones. RPO de cero operaciones confirmadas durante el corte de escrituras. El paquete recupera el estado del instante de corte. No existe un programador diario instalado en esta etapa.
- RTO máximo de 15 minutos desde la disponibilidad del medio, las claves, las imágenes y el worktree hasta que SAB pase el sondeo de funcionamiento aislado. El tiempo de obtener o reconstruir un equipo, las imágenes y las claves debe presupuestarse aparte.
- Puerta de habilitación cerrada ante diferencias fiscales, accesos cruzados, una restauración fallida o pruebas críticas pendientes. Conservar el origen y los paquetes y repetir en un clúster vacío independiente.

## Captura

En la raíz del worktree, ejecutar `python3 -B docker/pg19/stage6/backup.py` para generar un lote nuevo. Requiere la instalación aislada, el disco Kingston montado y los adjuntos en las rutas de almacenamiento inspeccionadas. La aplicación sigue dando 503. Este procedimiento es para la fase sin consumidores de colas ni integraciones externas. Antes de repetir, detener los demás escritores, confirmar que PHP está activo y que el socket de salud corresponde al laboratorio.

El script comprueba el proyecto, la identidad de PostgreSQL y los nombres de las bases, pausa PHP y comprueba las sesiones al inicio y al final. Toma roles y membresías, un archivo de pg_dump por base, un tar por árbol de adjuntos e inventario común. Omite cachés, registros, sesiones y colas de Redis. El inventario registra SHA-256 de las filas ordenadas de cada tabla, recuentos, last_value e is_called de las secuencias, esquema, permisos y contenido, modo, usuario y grupo de los archivos. El proceso reanuda PHP al salir del bloque de captura. Si el proceso se interrumpe abruptamente, comprobar si PHP quedó pausado antes de repetir.

Cada pieza tiene cifrado autenticado AES-256-GCM con nonce aleatorio y nombre de lote y de pieza como datos asociados. El manifiesto SHA-256 cubre los ocho paquetes cifrados. La copia principal está en el directorio privado hermano del worktree, en six. La otra está en la raíz del Kingston bajo el mismo nombre de lote. Verificar tanto el manifiesto como la autenticación antes de usar el contenido.

## Custodia y ensayo

La clave de cada sesión se guarda en el directorio privado de claves del usuario, fuera del proyecto y del disco extraíble. Conservar esa clave por un canal independiente del equipo de trabajo. El simulacro necesita los archivos privados admin y app.env del entorno nuevo, las imágenes locales de PostgreSQL 19, PHP y Redis, y el código del worktree. Para el lote auditado se custodiaron también las versiones selladas de esos dos archivos junto a la clave. Su formato es nonce de 12 bytes seguido del mensaje AES-GCM con la etiqueta de autenticación incluida y el contexto UTF-8 LOTE/custodia/NOMBRE. La pérdida del equipo junto con la única clave impediría abrir la copia externa.

Ejecutar `python3 -B docker/pg19/stage6/recovery.py LOTE` con el nombre generado por la captura. El origen de los paquetes es el Kingston. Se comprueba el manifiesto con el de la copia primaria y el inventario autenticado. El clúster de recuperación usa la imagen local de PostgreSQL 19, red deshabilitada, identificador nuevo y almacenamiento nuevo. Se comparan roles, membresías, permisos, definiciones, filas, secuencias y archivos. La comparación del esquema admite dos diferencias de representación de PostgreSQL 19, el orden de las sentencias ALTER DEFAULT PRIVILEGES y las conversiones explícitas de literales de arrays varchar a texto en CHECK y WHERE.

El sondeo utiliza la red privada del clúster efímero con su propia caché, directorios y servidor HTTP de loopback. Repite A, B y A, comprueba el rechazo de dominio ajeno, la recuperación de contexto ante activación fallida y las conexiones cruzadas. El destino correcto se detiene. Si algo falla, preservar la evidencia y repetir en otro clúster nuevo. El script bloquea el ensayo simple si aparecen estadísticas extendidas. En tal caso hay que medir ambos modos de restauración y las primeras consultas.

## Pruebas

El proyecto de pruebas usa un marcador aleatorio en el servidor, un directorio por ejecución, una red interna, código de solo lectura, almacenamiento de prueba y una limpieza ceñida al proyecto temporal. Se requieren las dependencias de desarrollo del lock de Composer, la imagen de pruebas PHP con cliente PostgreSQL 19 y Node 22, y las dependencias JavaScript del lock en el worktree. La imagen usada se preparó sobre la imagen PHP 19 exclusiva del laboratorio. El arnés permite ejecutar PHPUnit dentro del proyecto temporal con `php scripts/test_postgresql.php --skip-build -- --filter 'PostgresImplementationTest|PostgresBackupFailureTest'`. El grupo de adjuntos que exige antivirus y las preparaciones para navegador tienen sus propios arneses. El histórico de rendimiento corresponde a otra instalación. La comparación de rendimiento local consta en la etapa 5.

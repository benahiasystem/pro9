# SAB local · PostgreSQL 19 · Uso local

Usar exclusivamente el worktree dedicado. La entrada de control es `scripts/sab19-local`. El Compose histórico y su override apuntan al proyecto anterior. compose.yaml bloquea los comandos Compose sin archivo explícito. Ejecutar siempre el controlador con el socket Docker local y la sesión systemd del propietario. El controlador selecciona explícitamente el archivo, proyecto y entorno, y comprueba los recursos antes de actuar.

| Orden | Efecto |
| --- | --- |
| `scripts/sab19-local init` | Primera creación en un destino desocupado. Genera credenciales y la imagen PHP. |
| `scripts/sab19-local status` | Estado de los cinco servicios propios. |
| `scripts/sab19-local check` | Revisión de configuración y propiedad de recursos. |
| `scripts/sab19-local verify-cluster` | Valida la identidad y el perfil del clúster, vacío o con la central y A/B. |
| `scripts/sab19-local verify` | Comprueba el clúster, la autenticación, los clientes, la red y la web. Las operaciones de compatibilidad se revierten con ROLLBACK. |
| `scripts/sab19-local restart` | Con el clúster vacío, para PostgreSQL, comprueba los archivos en modo de solo lectura y compara el identificador tras arrancar. |
| `scripts/sab19-local stop` | Detiene el proxy de usuario y los cinco servicios. Conserva los volúmenes. |
| `scripts/sab19-local start` | Reactiva el proyecto propio y el proxy de la sesión de usuario. |

El directorio privado hermano `../.sab19-dev` (0700) pertenece al worktree. Protege las credenciales generadas, el identificador del clúster y el socket. `initial-admin.txt` y `tenant-admins.txt` contienen credenciales de esta instalación; no publicarlos. La plantilla solo contiene valores públicos. Nunca publicar la salida de Compose config o inspect completa.

Las redes internas de Docker carecen de puerta de enlace del host. La unidad temporal de usuario `sab19-dev-web.socket` escucha en 127.0.0.1:18019 y reenvía al socket Unix de Nginx. Tras cerrar la sesión de usuario, usar start para restablecer el proxy. En esta instalación los volúmenes pertenecen a `sab19-dev`. El arranque verifica la identidad del clúster y los dos dominios antes de habilitar el proxy.

## Instalación nueva

1. Compilar SAB Web, SAB PWA y BenahiaPOS en los árboles aislados. Verificar que las dependencias, el destino de sincronización y los permisos sean correctos.
2. En un destino libre ejecutar `scripts/sab19-local init` y `scripts/sab19-local verify`. En este punto solo se sirve la comprobación de salud.
3. Ejecutar una sola vez `python3 -B docker/pg19/prepare.py`. Se instala la central y se reservan dos bases con esquema y catálogos, sin usuarios ni empresas. Las cuentas de propiedad quedan sin inicio de sesión. Las claves de instalación se retiran del entorno de PHP antes de habilitar el formulario.
4. Desde la central registrar los subdominios a y b con los nombres Empresa Sintética A y Empresa Sintética B. Usar los correos y claves privados generados, perfil administrador, plan Ilimitado y emisión de demostración en forma libre. Seleccionar los módulos del ensayo. Las aplicaciones contable independiente y Mozo quedan fuera del ensayo.
5. Ejecutar `python3 -B docker/pg19/mock.py` para cargar los datos sintéticos adicionales y habilitar los permisos locales de prueba. Verificar con `scripts/sab19-local start` y `scripts/sab19-local verify`. A partir de aquí utilizar únicamente start y stop para el servicio. La simulación de tasas en Nginx es interna y no representa tasas oficiales.
6. Si el alta falla tras confirmar datos de empresa, conservar la base bloqueada para su revisión. El panel rechaza bases ya ocupadas, cambios de nombre y borrados de las bases reservadas.

## Acceso de prueba local

Abrir en la misma máquina con el administrador de cada dominio. Las contraseñas se leen solo en los archivos privados indicados, fuera del repositorio. Cada correo va seguido de su contraseña.

| Destino | Ingreso | Archivo privado del worktree |
| --- | --- | --- |
| Central | http://sab19.localhost:18019/login | `../.sab19-dev/initial-admin.txt` |
| Empresa A | http://a.sab19.localhost:18019/login | `../.sab19-dev/tenant-admins.txt`, primer par |
| Empresa B | http://b.sab19.localhost:18019/login | `../.sab19-dev/tenant-admins.txt`, segundo par |

En los dominios de cada empresa usar `/sab-pwa/` para SAB y `/benahiapos/app` para BenahiaPOS.

PostgreSQL monta /var/lib/postgresql y utiliza 19/docker dentro del volumen. La imagen oficial inicia únicamente postgres y las plantillas, con SCRAM, checksums y el nombre de clúster sab19-dev. La comprobación usa las colaciones y unaccent de PostgresBootstrap en una transacción reversible. PostgreSQL 18 cambió la ubicación recomendada del volumen, el valor predeterminado de los checksums y el catálogo de restricciones NOT NULL. SchemaInspector filtra las claves externas por contype='f'. PostgreSQL 19 conserva LIKE con colación ICU no determinista. SAB usa sab_search determinista para ILIKE. Las herramientas y los informes distinguen la versión mayor exigida y la revisión leída del servidor.

Los archivos docker-compose.pg19.infra.yml y docker-compose.postgresql.test.yml pertenecen a los arneses temporales. El primero incluye el inicializador de la central del sondeo y se reserva para etapas posteriores. Los proyectos temporales llevan identificador aleatorio y datos privados en ../.sab19-tests. No ejecutar las baterías contra sab19-dev. El volumen backups queda disponible para una etapa posterior. El proyecto de recuperación real requiere una instancia vacía propia y una copia en un medio independiente.


## Etapa 4 · Seguridad y aislamiento de A y B

Las reglas de `roles.sql` son de aplicación única y exigen el identificador privado del clúster como variable psql `identity`. Tras separar roles se aplicó `grants.sql` por base con las siguientes variables. Ejecutar la comprobación desde el worktree con `python3 docker/pg19/verify.py`. El verificador comprueba el proyecto y la identidad, ejecuta `audit.sql` en transacciones revertidas y usa un servidor PHP efímero en el loopback del contenedor, con una ruta de diagnóstico limitada al ensayo. El proxy público local sigue restringido a salud.

| target | owner | runtime | company |
| --- | --- | --- | --- |
| sab19_central | sab19_owner | sab19_runtime | false |
| sab19_a | sab19_a_owner | sab19_a | true |
| sab19_b | sab19_b_owner | sab19_b | true |

Los propietarios, migración, aprovisionamiento y respaldo son roles sin inicio de sesión. Para mantenimiento, el administrador de la instalación debe autorizar la operación fuera de PHP. Migración necesita seleccionar explícitamente al propietario correspondiente. El aprovisionador queda deshabilitado tras el alta de A y B. Cualquier ampliación del conjunto de empresas requiere revisar el flujo de alta, que originalmente concede propiedad al usuario de ejecución. Las credenciales de instalación se custodian en `../.sab19-dev/installation.env` con modo 0600. El contenedor PHP de ejecución recibe el entorno filtrado y `SAB_ISOLATE_HOSTS=true` para sesiones en archivos y caché Redis.

Las comprobaciones cubren los permisos sobre tablas, secuencias, objetos futuros y objetos grandes, conexiones reales con los tres usuarios de ejecución y marcadores aleatorios por empresa en Redis, disco tenant y sesión. El cliente reenvía la cookie de A a B con ambos nombres y exige que B esté vacía. Los trabajos usan la cola síncrona de Laravel con sus eventos en un proceso. El dominio desconocido debe devolver 404. Una activación inválida debe restablecer la conexión previa. Cualquier fallo bloquea el uso de la instalación.

En la ejecución inicial, PostgreSQL 19 emitió un aviso MD5 en una transacción revertida. Una contraseña caducada falló y la misma credencial vigente conectó. El rol temporal se eliminó. Los roles globales pg_read_all_data y pg_write_all_data alcanzan los objetos grandes en lectura y escritura respectivamente. El respaldo recibe SELECT explícito en tablas y secuencias. Las tres bases carecían de objetos grandes persistentes al revisar sus permisos.

#!/bin/sh
set -e

cd /var/www/html

# Asegurar permisos de logs (PHP-FPM corre como www-data)
chown -R www-data:www-data storage bootstrap/cache 2>/dev/null || true

# Si no hay .env, crearlo
if [ ! -f .env ]; then
    cp .env.example .env 2>/dev/null || true
fi

# El APP_KEY se genera SOLO si no hay uno utilizable.
#
# `key:generate --force` genera uno NUEVO SIEMPRE, sin mirar el que ya
# esta en el .env: al reiniciar el contenedor se regeneraba y TODAS las
# claves cifradas de la base de datos quedaban huerfanas (las de los
# buzones de correo, entre otras). Desde ahi ningun buzon podia enviar y
# la pantalla de cuentas mostraba "sin clave" en todos.
#
# Ademas el .env esta montado desde el host: un reinicio que cambia la
# clave rompia tambien al worker, que comparte el mismo archivo.
#
# El script decide: 0 = hay clave utilizable, 1 = no hay ninguna,
# 2 = no se pudo leer el archivo. En el 2 NO se genera nada (una clave
# cambiada sin motivo dejaria huerfana toda la base) y el contenedor no
# arranca: es mejor que quedarse mudo.
CODIGO_APP_KEY=0
sh /var/www/html/docker/ensure-app-key.sh /var/www/html/.env || CODIGO_APP_KEY=$?

if [ "$CODIGO_APP_KEY" = "0" ]; then
    echo "-> APP_KEY presente, se conserva" >&2
elif [ "$CODIGO_APP_KEY" = "1" ]; then
    echo "-> No hay APP_KEY utilizable, se genera uno" >&2
    php artisan key:generate --force 2>&1 || true
else
    echo "-> ERROR: no se pudo leer el APP_KEY del .env. NO se genera ninguno (cambiarlo dejaria huerfanas todas las claves cifradas)." >&2
    exit 1
fi

# Crear base de datos si no existe (mysql/mariadb)
# Usa DB_ROOT_USER/DB_ROOT_PASSWORD si están definidas, sino DB_USERNAME/DB_PASSWORD
if [ -n "$DB_HOST" ] && [ -n "$DB_DATABASE" ]; then
    # Si hay DB_ROOT_PASSWORD pero no DB_ROOT_USER, asumir 'root'
    if [ -n "$DB_ROOT_PASSWORD" ] && [ -z "${DB_ROOT_USER:-}" ]; then
        DB_ROOT_USER="root"
    fi
    DB_CREATE_USER="${DB_ROOT_USER:-$DB_USERNAME}"
    DB_CREATE_PASS="${DB_ROOT_PASSWORD:-$DB_PASSWORD}"
    if [ -n "$DB_CREATE_USER" ] && [ -n "$DB_CREATE_PASS" ]; then
        echo "-> Checking database '${DB_DATABASE}' (as ${DB_CREATE_USER})..." >&2
        cat > /tmp/init-db.php << 'PHPEOF'
<?php
$host = getenv('DB_HOST');
$port = getenv('DB_PORT') ?: '3306';
$user = getenv('DB_CREATE_USER');
$pass = getenv('DB_CREATE_PASS');
$db   = getenv('DB_DATABASE');

try {
    $pdo = new PDO("mysql:host=$host;port=$port", $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_TIMEOUT => 5,
    ]);
    $stmt = $pdo->query("SELECT SCHEMA_NAME FROM INFORMATION_SCHEMA.SCHEMATA WHERE SCHEMA_NAME = '$db'");
    if (!$stmt->fetch()) {
        $pdo->exec("CREATE DATABASE `$db` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        echo "Database '$db' created.\n";
        // Grant all privileges to the app user if we're root
        $appUser = getenv('DB_USERNAME');
        $appPass = getenv('DB_PASSWORD');
        if ($appUser && $appPass && $user !== $appUser) {
            $pdo->exec("GRANT ALL PRIVILEGES ON `$db`.* TO '$appUser'@'%' IDENTIFIED BY '$appPass'");
            $pdo->exec("FLUSH PRIVILEGES");
            echo "Privileges granted to '$appUser'.\n";
        }
    } else {
        echo "Database '$db' already exists.\n";
    }
} catch (Exception $e) {
    echo "DB_CREATE_FAILED:" . $e->getMessage() . "\n";
}
PHPEOF
        DB_CREATE_USER="$DB_CREATE_USER" DB_CREATE_PASS="$DB_CREATE_PASS" \
            php /tmp/init-db.php 2>&1 | while IFS= read -r line; do
            case "$line" in
                DB_CREATE_FAILED:*) echo "-> WARNING: Cannot create database ($(echo "$line" | sed 's/DB_CREATE_FAILED://'))" >&2 ;;
                *) echo "-> $line" >&2 ;;
            esac
        done
        rm -f /tmp/init-db.php
    fi
fi

# El estado de la base ANTES de migrar: vacia (instalacion nueva) o con
# el esquema (un reinicio). Lo decide `crm:base-vacia`, que usa las
# MISMAS credenciales que la aplicacion (las del .env) y devuelve un
# codigo por caso: 0 = vacia, 1 = con esquema, 2 = no se pudo leer.
#
# La base puede no estar lista todavia (es otro contenedor): se reintenta
# un rato. Un 2 (no se pudo leer) NO es una base vacia: con el error
# confundido con "vacia", la siembra de 15 minutos corria contra una base
# VIVA.
CODIGO_BASE=2
INTENTO_BASE=1
while [ "$INTENTO_BASE" -le 6 ]; do
    CODIGO_BASE=0
    php artisan crm:base-vacia >/dev/null 2>&1 || CODIGO_BASE=$?
    if [ "$CODIGO_BASE" != "2" ]; then
        break
    fi
    echo "-> Todavia no se puede leer la base (intento $INTENTO_BASE/6), se reintenta en 10 s" >&2
    sleep 10
    INTENTO_BASE=$((INTENTO_BASE + 1))
done

# Las migraciones se aplican en CADA arranque: son idempotentes (solo
# corren lo que falta) y un despliegue que trae una migracion nueva tiene
# que aplicarla sin que nadie se acuerde. Con el flag `.migrated` la
# migracion nueva se quedaba sin aplicar para siempre.
#
# Si la base todavia no responde, se reintenta. Si al final no se puede,
# el contenedor NO arranca: es mejor que servir la API con un esquema
# viejo (y que el reinicio automatico lo vuelva a intentar).
MIGRADO=0
INTENTO_MIG=1
while [ "$INTENTO_MIG" -le 6 ]; do
    if php artisan migrate --force 2>&1; then
        echo "-> Migrations OK" >&2
        MIGRADO=1
        break
    fi
    echo "-> La migracion fallo (intento $INTENTO_MIG/6), se reintenta en 10 s" >&2
    sleep 10
    INTENTO_MIG=$((INTENTO_MIG + 1))
done

if [ "$MIGRADO" -ne 1 ]; then
    echo "-> MIGRATION FAILED (check DB credentials, APP_KEY, and DB server)" >&2
    exit 1
fi

# La siembra SOLO en una instalacion nueva (la base estaba vacia).
#
# La siembra trae los datos de los CSV (1400+ entidades, 2300 contactos) y
# FUSIONA las entidades duplicadas: correrla en cada reinicio de un
# entorno vivo muta datos que ya estan, y tarda 15 MINUTOS CON LA API
# ABAJO (el entrypoint la espera antes de levantar nginx).
#
# Para rehacer los datos a proposito esta `crm:reset` (que envuelve
# migrate:fresh --seed).
if [ "$CODIGO_BASE" = "0" ]; then
    if php artisan db:seed --force 2>&1; then
        echo "-> Seeders OK" >&2
    else
        echo "-> Seeder error (non-fatal)" >&2
    fi
else
    echo "-> La base ya tiene datos (o no se pudo leer): no se siembra" >&2
fi

# Descubrir paquetes (reemplaza post-autoload-dump)
php artisan package:discover --ansi 2>/dev/null || true

# PHP-FPM en background
php-fpm -D

# El scheduler de Laravel (los comandos programados).
#
# SIN ESTO no corre NINGUN comando programado: el motor de las campanas de
# contacto frio (crm:frio-enviar, cada minuto), el planificador de grupos
# (crm:frio-planificar, cada hora) ni los snapshots del dashboard
# (crm:refresh-dashboard-snapshot, a las 3am).
#
# `schedule:run` ejecuta lo que toque y sale; el loop lo llama cada
# minuto, que es lo que hace el cron de Laravel en cualquier lado.
#
# Los loops corren como www-data (como PHP-FPM). Si corrieran como root,
# el archivo diario de access que crea el canal 'api' naceria del root y
# PHP-FPM no lo podria escribir: cada peticion de la API lanzaba una
# excepcion y la pagina de error se colgaba hasta que nginx la cortaba a
# los 60 s, o sea 504 en toda la API con la app perfectamente sana.
while true; do
    su www-data -s /bin/sh -c "php artisan schedule:run" 2>&1 || true
    sleep 60
done &

# Nginx en foreground (PID 1)
exec nginx -g "daemon off;"

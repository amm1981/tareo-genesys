#!/usr/bin/env bash
# Ejecutar desde una copia de Git verificada, como administrador del VPS.
set -Eeuo pipefail
umask 077
fail() { echo "DETENIDO: $*" >&2; exit 1; }
[[ $EUID == 0 && $# == 1 && $1 =~ ^[0-9a-f]{40}$ ]] || fail "Se requiere root y el commit completo."
revision=$1
base=/var/www/get-genesys
old=$base/releases/cb57873
new=$base/releases/${revision:0:12}
shared=$base/shared
domain=api.labour.agrocalera.app
name=2026_12_23_000001_create_sync_cost_catalogs
cd "$(dirname "$0")/.."
[[ $(git rev-parse HEAD) == "$revision" ]] || fail "Revision incorrecta."
exec 9>/run/lock/get-genesys-catalog.lock
flock -n 9 || fail "Otro despliegue en curso."
[[ -L $base/current && $(readlink -f "$base/current") == "$old" ]] || fail "Revisar la version activa."
[[ $(readlink -f "$old/server/.env") == "$shared/.env" && $(readlink -f "$old/server/storage") == "$shared/storage" ]] || fail "Rutas compartidas inesperadas."
[[ ! -e $new && ! -L $new ]] || fail "El directorio destino ya existe. Revisar el intento previo."
for cmd in php8.3 composer mysql mysqldump gzip curl runuser; do command -v "$cmd" >/dev/null; done
db() { mysql --protocol=socket -uroot --batch --skip-column-names get_genesys "$@"; }
app() { runuser -u getgenesys -- "$@"; }
idle() { [[ $(db -e "SELECT COUNT(*) FROM sync_periods WHERE pending_run_id IS NOT NULL") == 0 ]] || fail "Hay sincronizaciones pendientes."; }
idle
[[ $(db -e "SELECT COUNT(*) FROM migrations WHERE migration='2026_10_26_000001_add_has_costs_spwconsumomes'") == 1 ]] || fail "Falta la migracion anterior."
[[ $(db -e "SELECT COUNT(*) FROM migrations WHERE migration='$name'") == 0 ]] || fail "Migracion ya aplicada. Revisar antes de continuar."
[[ $(db -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='sync_cost_catalogs'") == 0 ]] || fail "La tabla de destino ya existe."
[[ $(db -e "SELECT ENGINE FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='sync_runs'") == InnoDB ]] || fail "Motor inesperado."
socket=$(db -e 'SELECT @@socket')
[[ -S $socket ]] || fail "Socket no disponible."
echo "fccdf733fd8125cbbd3ed54179713ec18f0305c775f2bf7646692218f4eb48f9  $shared/storage/app/private/source-schema-spwconsumomes-v1.json" | sha256sum -c -
scratch=$(mktemp -d /root/get-genesys-backup.XXXXXXXX)
echo "Directorio privado de respaldo: $scratch"
git archive "$revision" server/app server/bootstrap server/composer.json server/composer.lock server/artisan server/config server/database/migrations server/database/factories server/database/seeders server/public server/resources/schemas server/routes deploy docs | gzip > "$scratch/release.tgz"
mkdir "$new"
tar -xzf "$scratch/release.tgz" -C "$new"
cd "$new/server"
echo "a07885cd606c0e76db200d0b93de032c2789e83f008dd5a222d6af36ccfcfbe2  database/migrations/$name.php" | sha256sum -c -
# El paquete anterior salió de Windows (CRLF) y Git entrega LF en Ubuntu.
# Comparar ambos archivos completos, normalizando únicamente esa secuencia.
php8.3 -r '
foreach (["composer.json", "composer.lock"] as $file) {
    $old=file_get_contents($argv[1]."/".$file);
    $new=file_get_contents($file);
    if ($old===false || $new===false || str_replace("\r\n","\n",$old)!==str_replace("\r\n","\n",$new)) {
        fwrite(STDERR,"Dependencias diferentes en ".$file."\n");
        exit(1);
    }
}
' "$old/server"
mkdir -p bootstrap/cache resources/views
chown -R getgenesys:getgenesys "$new"
find "$new" -type d -exec chmod 750 {} +
find "$new" -type f -exec chmod 640 {} +
chgrp www-data "$new" "$new/server"
chmod 710 "$new" "$new/server"
chgrp -R www-data public
ln -s "$shared/.env" .env
ln -s "$shared/storage" storage
cp -a "$old/server/vendor" vendor
app env COMPOSER_HOME="$new/server/bootstrap/cache/composer" php8.3 "$(command -v composer)" --no-plugins --no-scripts dump-autoload --no-dev --optimize --no-interaction
app php8.3 artisan package:discover --no-ansi
app php8.3 artisan config:cache
app php8.3 artisan route:cache
app php8.3 -r '
require "vendor/autoload.php";
$app=require "bootstrap/app.php";
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$db=Illuminate\Support\Facades\DB::connection();
if (!$app->environment("production") || config("app.debug") || $db->getDriverName()!=="mysql" ||
    $db->getDatabaseName()!=="get_genesys" || $db->selectOne("SELECT @@server_uuid AS id")->id!==$argv[1]) exit(1);
app(App\Services\SourceSchema::class)->approved(file_get_contents(config("sync.schema_file")));
' "$(db -e 'SELECT @@server_uuid')"
app php8.3 artisan migrate --pretend --force --path="database/migrations/$name.php"
app php8.3 ../deploy/check-production.php --before-catalog
size=$(db -e 'SELECT COALESCE(SUM(data_length+index_length),0) FROM information_schema.tables WHERE table_schema=DATABASE()')
free=$(df -B1 --output=avail "$scratch" | tail -1)
(( free > 2 * size + 1073741824 )) || fail "Espacio insuficiente para el respaldo."
echo "Iniciando respaldo de get_genesys..."
mysqldump --protocol=socket -uroot --single-transaction --quick --no-tablespaces --set-gtid-purged=OFF --hex-blob --routines --events --triggers get_genesys | gzip -1 > "$scratch/get_genesys.sql.gz"
gzip -t "$scratch/get_genesys.sql.gz"
sha256sum "$scratch/get_genesys.sql.gz" > "$scratch/get_genesys.sql.gz.sha256"
idle
[[ $(readlink -f "$base/current") == "$old" ]] || fail "Cambio concurrente de release."
# MySQL 8 permite definir la FK dentro del mismo CREATE atomico. El usuario
# de Laravel no recibe permisos DDL. Registrar solo esta migracion concreta.
db <<'SQL'
SET SESSION lock_wait_timeout=15;
CREATE TABLE sync_cost_catalogs (
  sync_run_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
  checksum CHAR(64) NOT NULL,
  payload LONGTEXT NOT NULL,
  CONSTRAINT sync_cost_catalogs_sync_run_id_foreign FOREIGN KEY (sync_run_id) REFERENCES sync_runs(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
INSERT INTO migrations (migration,batch)
  SELECT '2026_12_23_000001_create_sync_cost_catalogs',COALESCE(MAX(batch),0)+1 FROM migrations;
SQL
app php8.3 artisan migrate:status --path="database/migrations/$name.php"
app php8.3 ../deploy/check-production.php
app php8.3 -r '
require "vendor/autoload.php";
$app=require "bootstrap/app.php";
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$r=Illuminate\Support\Facades\DB::table("sync_runs")->where("estado","completada")->whereNotNull("mes")->orderByDesc("id")->first();
if (!$r) exit(1);
$result=app(App\Services\SyncService::class)->publication($r->anio,$r->mes,$r->user_id);
if ($result["homologacion_version"]!==1 || !($result["active"]["verificado"]??false)) exit(1);
echo "Publicacion anterior verificada.\n";
'
idle
[[ $(readlink -f "$base/current") == "$old" ]] || fail "Cambio concurrente de release."
activate() {
    ln -s "$1" "$base/.next-$$"
    mv -Tf "$base/.next-$$" "$base/current"
}
revert() {
    if [[ $(readlink -f "$base/current") == "$new" ]]; then
        activate "$old"
        echo "Se restablecio el enlace anterior. Se conserva la tabla y el respaldo." >&2
    fi
}
trap revert EXIT
activate "$new"
curl --fail --silent --show-error --max-time 20 "https://$domain/api/health" | php8.3 -r 'exit((json_decode(stream_get_contents(STDIN),true)["data"]["status"]??null)==="ok"?0:1);'
[[ $(curl -sS --max-time 20 -H 'Accept: application/json' -o /dev/null -w '%{http_code}' "https://$domain/api/v1/costos?anio=2026&mes=12") == 401 ]] || fail "Respuesta de acceso anonimo inesperada."
trap - EXIT
echo "VPS_OK $revision. Salud OK, acceso protegido 401. Continuar en la PC de TI."

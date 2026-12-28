#!/usr/bin/env bash
# Start (or remove) the two disposable servers of the export test in Docker: a WordPress site with
# awkward content to export, and an empty server to import the archive on. Each has a database server of
# its own: DB_IMAGE for the site, and for the import always the MariaDB series EngineScript installs.
#
#   bash tests/e2e/docker-site.sh start   # build both and print the admin password
#   bash tests/e2e/docker-site.sh stop    # remove the containers, their volumes, and the network
#
# Environment: DB_IMAGE (default mariadb:11.8; mysql:8.4 stands for a site that moves from MySQL), WP_VERSION (default 7.2),
# PHP_TAG (default php8.3-apache), E2E_PORT (default 8895).
# Both servers listen on the same port in their containers, so the imported site answers under the
# address it was exported with. Only the first one is reachable from outside.
set -euo pipefail

ACTION="${1:-start}"
REPO="$(cd "$(dirname "$0")/../.." && pwd)"
# docker cp needs a Windows path on Git Bash, where path conversion is switched off below.
SRC="$(cygpath -w "$REPO" 2>/dev/null || printf '%s' "$REPO")"
DB_IMAGE="${DB_IMAGE:-mariadb:11.8}"
WP_VERSION="${WP_VERSION:-7.2}"
PHP_TAG="${PHP_TAG:-php8.3-apache}"
PORT="${E2E_PORT:-8895}"
NET=es-exp-e2e
DB=es-exp-e2e-db
TARGET_DB=es-exp-e2e-import-db
WP=es-exp-e2e-wp
TARGET=es-exp-e2e-import
export MSYS_NO_PATHCONV=1

stop() {
	docker rm -f -v "$WP" "$TARGET" "$DB" "$TARGET_DB" >/dev/null 2>&1 || true
	docker network rm "$NET" >/dev/null 2>&1 || true
}

if [ "$ACTION" = "stop" ]; then
	stop
	exit 0
fi

# start_server <name> <database server> <start command>
start_server() {
	local name="$1" db="$2" command="$3" publish=()
	if [ "$name" = "$WP" ]; then
		publish=(-p "127.0.0.1:$PORT:$PORT")
	fi
	docker run -d --name "$name" --network "$NET" --memory 1500m --cpus 2 "${publish[@]}" \
		-e WORDPRESS_DB_HOST="$db" -e WORDPRESS_DB_USER=wp -e WORDPRESS_DB_PASSWORD=wp -e WORDPRESS_DB_NAME=wp \
		-e WORDPRESS_DEBUG=1 -e WORDPRESS_CONFIG_EXTRA="define( 'WP_DEBUG_LOG', '/tmp/e2e-debug.log' ); define( 'WP_DEBUG_DISPLAY', false ); define( 'DISABLE_WP_CRON', true );" \
		--entrypoint sh "wordpress:$PHP_TAG" -c \
		"sed -i 's/^Listen 80\$/Listen $PORT/' /etc/apache2/ports.conf && sed -i 's/<VirtualHost \\*:80>/<VirtualHost *:$PORT>/' /etc/apache2/sites-available/000-default.conf && exec $command" >/dev/null
}

# What a server needs besides PHP: WP-CLI, and the database client that WP-CLI calls.
install_tools() {
	docker exec "$1" sh -c 'apt-get update -qq && DEBIAN_FRONTEND=noninteractive apt-get install -y -qq --no-install-recommends mariadb-client unzip >/dev/null 2>&1 &&
		curl -sSfL --retry 5 -o /usr/local/bin/wp https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar && chmod 755 /usr/local/bin/wp'
}

cli() {
	docker exec -u www-data -w /var/www/html -e WP_CLI_CACHE_DIR=/tmp/wp-cli-cache "$WP" wp "$@"
}

stop
docker network create "$NET" >/dev/null
# start_database <name> <image>. The MariaDB image reads the MYSQL_ names too.
start_database() {
	docker run -d --name "$1" --network "$NET" --memory 768m --cpus 1 \
		-e MYSQL_ROOT_PASSWORD=root -e MYSQL_DATABASE=wp -e MYSQL_USER=wp -e MYSQL_PASSWORD=wp "$2" >/dev/null
}
start_database "$DB" "$DB_IMAGE"
start_database "$TARGET_DB" mariadb:11.8
start_server "$WP" "$DB" 'docker-entrypoint.sh apache2-foreground'
# The second server starts with an empty web root: everything on it comes from the archive.
start_server "$TARGET" "$TARGET_DB" 'apache2-foreground'

install_tools "$WP" &
first=$!
install_tools "$TARGET" &
second=$!
wait "$first"
wait "$second"

can_connect() {
	docker exec "$1" php -r 'mysqli_report( MYSQLI_REPORT_OFF ); exit( @mysqli_connect( getenv( "WORDPRESS_DB_HOST" ), "wp", "wp", "wp" ) ? 0 : 1 );'
}

ready=''
for _ in $(seq 1 90); do
	# The site's own PHP connects over the network, as WordPress will: the database image answers on its
	# socket earlier, while it is still being set up.
	if docker exec "$WP" test -f /var/www/html/wp-config.php && can_connect "$WP" && can_connect "$TARGET"; then
		ready=1
		break
	fi
	sleep 2
done
if [ -z "$ready" ]; then
	echo 'The site did not start.' >&2
	docker logs --tail 20 "$DB" >&2
	exit 1
fi

docker exec "$WP" chown -R www-data:www-data /var/www/html
# The WordPress image prepares empty folders in the web root; the imported site must not find them.
docker exec "$TARGET" sh -c 'find /var/www/html -mindepth 1 -delete && chmod 755 /var/www/html && chown www-data:www-data /var/www/html'
cli core download --version="$WP_VERSION" --force --skip-content >/dev/null
PASS="$(od -An -N12 -tx1 /dev/urandom | tr -d ' \n')"
cli core install --url="http://127.0.0.1:$PORT" --title='Site "to" export' --admin_user=admin --admin_password="$PASS" --admin_email=admin@example.invalid --skip-email >/dev/null
cli user create editor editor@example.invalid --role=editor --user_pass="$PASS" >/dev/null

# The plugin under test, as it would ship.
docker exec -u www-data "$WP" mkdir -p /var/www/html/wp-content/plugins/enginescript-site-exporter
for item in enginescript-site-exporter.php includes css js languages readme.txt LICENSE; do
	docker cp "$SRC/$item" "$WP:/var/www/html/wp-content/plugins/enginescript-site-exporter/"
done
docker exec "$WP" chown -R www-data:www-data /var/www/html/wp-content
for server in "$WP" "$TARGET"; do
	docker exec "$server" mkdir -p /e2e
	for script in database-state.php file-state.php fixture.php import-archive.sh; do
		docker cp "$SRC/tests/e2e/$script" "$server:/e2e/"
	done
done
cli plugin activate enginescript-site-exporter >/dev/null
cli eval-file /e2e/fixture.php

echo "Site: http://127.0.0.1:$PORT  WordPress $(cli core version)  $(docker exec "$WP" php -r 'echo "PHP ", PHP_VERSION;')  database $(docker exec "$WP" php -r 'echo mysqli_connect( getenv( "WORDPRESS_DB_HOST" ), "wp", "wp", "wp" )->server_info;')"
echo "E2E_ADMIN_PASSWORD=$PASS"

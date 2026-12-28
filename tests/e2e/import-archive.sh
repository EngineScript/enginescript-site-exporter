#!/usr/bin/env bash
# Restore a site archive on an empty server the way EngineScript's vhost-import.sh does: find the
# database dump and the files archive through manifest.txt, unpack the files, and load the dump with
# WP-CLI. Runs in the container docker-site.sh made for the import, as www-data.
#
#   bash /e2e/import-archive.sh <archive .zip>
set -euo pipefail

ARCHIVE="$1"
WEB_ROOT=/var/www/html
WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT

# value <key>: one value of the manifest
value() {
	sed -n "s/^$1=//p" "$WORK/manifest.txt"
}

unzip -tqq "$ARCHIVE"
unzip -qq "$ARCHIVE" -d "$WORK"

[ "$(value format)" = enginescript-site-archive ]
[ "$(value version)" = 1 ]
database="$(value database_path)"
files="$(value files_archive_path)"
# The archive holds these three files and nothing else.
expected="$(printf '%s\n' "$database" "$files" manifest.txt | sort)"
[ "$(cd "$WORK" && find . -type f | sed 's|^\./||' | sort)" = "$expected" ]

# No member may leave the web root.
if grep -Eq '^/|(^|/)\.\.(/|$)' < <(tar -tzf "$WORK/$files"); then
	echo 'The files archive has a path outside the site.' >&2
	exit 1
fi
tar -xpzf "$WORK/$files" -C "$WEB_ROOT"

gzip -t "$WORK/$database"
gzip -dc "$WORK/$database" >"$WORK/dump.sql"
# A dump that was cut short lacks its last line.
grep -Eq '^-- Dump completed' < <(tail -n 1 "$WORK/dump.sql")
wp --path="$WEB_ROOT" db import "$WORK/dump.sql"
sed 's/^/manifest /' "$WORK/manifest.txt"

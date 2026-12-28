# Full export test

This test follows an export the whole way on a real WordPress site: started on
the plugin's screen in a browser, run in the background, downloaded, restored
on an empty server the way EngineScript restores it, and compared with the site
it came from. The compatibility workflow runs it on every push and pull request,
in three combinations: Chromium and WebKit with a MariaDB site, and Firefox with
a MySQL site. Run it locally before you push a change to the export, the
archive, the download, or the exporter's screen.

| File | What it does |
| --- | --- |
| `docker-site.sh` | Starts (or removes) the servers in Docker: a WordPress site with this plugin as it ships, and an empty server for the import, each with its own database server |
| `fixture.php` | Fills the site with content that is easy to lose: a table with binary, numeric, date, and generated columns, thousands of rows, a serialized option, file names with quotes, line breaks, and emoji, long paths, empty folders, a file over the size limit, and the files an export must leave out |
| `export.browser.js` | The test itself: an export with a size limit, its notice, its deletion, a complete export, who may download it, the download, the import, the comparison, and the use of the imported site. It also checks the screen with axe |
| `import-archive.sh` | Restores the archive as EngineScript's import does: through `manifest.txt`, `tar`, and `wp db import` |
| `file-state.php`, `database-state.php` | Print every file (type, permissions, time, hash) and every table and row, for the comparison |
| `lib.js` | Helpers of the test |

All the content is invented.

## Requirements

- Docker, with about 2 GB of free memory.
- Node.js, with the project's packages (`npm ci`) and Playwright's browsers
  (`npx playwright install`).
- Git Bash on Windows, or any POSIX shell.

## Running it

```bash
bash tests/e2e/docker-site.sh start
export E2E_ADMIN_PASSWORD=...   # printed by docker-site.sh
node tests/e2e/export.browser.js chromium
```

The browser is `chromium` (the default), `firefox`, or `webkit`. The import
needs an empty server, so run `docker-site.sh start` again before each run; it
replaces the servers.

`docker-site.sh` accepts `DB_IMAGE`, the database of the site to export (default
`mariadb:11.8`; `mysql:8.4` stands for a site that moves from MySQL),
`WP_VERSION` (default `7.2`), `PHP_TAG` (default `php8.3-apache`), and
`E2E_PORT` (default `8895`). When you change the port, set `E2E_BASE_URL` for
the test too.

The test prints one line per check. It writes `export-browser-results.txt`, the
downloaded archive, and a screenshot of a page where it stopped to `E2E_OUT`
(default: the temporary folder).

Remove the servers when done, and then the images:

```bash
bash tests/e2e/docker-site.sh stop
docker image rm wordpress:php8.3-apache mariadb:11.8 mysql:8.4
```

## What the comparison leaves out

- Rows that change by themselves during an export: sessions, transients, the
  cron list, and the exporter's own records.
- The modification time of `wp-content`, where WordPress writes and removes a
  test file.
- The set-user-ID, set-group-ID, and sticky bits, which an export drops.
- For a MySQL site, the wording of the table definitions: the columns are
  compared instead.

An archive of a MySQL site is only tested on MariaDB, which EngineScript
installs. On a server whose dump program is MariaDB's, such as Debian, the dump
of a table with generated columns does not load into MySQL again.

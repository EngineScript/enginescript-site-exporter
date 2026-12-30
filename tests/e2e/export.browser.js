/*
 * The whole way of an export: made on the plugin's screen in a real browser, downloaded, restored on
 * an empty server the way EngineScript does it, and compared with the site it came from.
 *
 *   node tests/e2e/export.browser.js [chromium|firefox|webkit]
 *
 * See tests/e2e/README.md. docker-site.sh builds the site and the empty server.
 */

const playwright = require( '@playwright/test' );
const fs = require( 'node:fs' );
const path = require( 'node:path' );
const { BASE, OUT, PASS, SOURCE, TARGET, axe, check, docker, inside, json, login, state, submitForm, waitForNewPage } = require( './lib.js' );

const engine = process.argv[ 2 ] || 'chromium';
const SCREEN = `${ BASE }/wp-admin/tools.php?page=enginescript-site-exporter`;
const ARCHIVE_NAME = /^[a-z0-9._-]+\.zip$/;
const LARGE_FILE = 'wp-content/uploads/e2e/large.bin';
const fromMariaDB = inside( SOURCE, 'php', '-r', 'echo mysqli_connect( getenv( "WORDPRESS_DB_HOST" ), "wp", "wp", "wp" )->server_info;' ).out.includes( 'MariaDB' );
const LIMIT = String( 100 * 1024 * 1024 );

/**
 * Read a site's files and database.
 *
 * @param {string} server Container.
 * @return {{ files: Object, tables: Object }} Files by path, and tables by name.
 */
function siteState( server ) {
	return { files: json( server, 'php', '/e2e/file-state.php' ), tables: json( server, 'php', '/e2e/database-state.php' ) };
}

/**
 * List what differs between two sets of named entries.
 *
 * @param {Object} expected Entries by name.
 * @param {Object} actual   Entries by name.
 * @return {string[]} One line per missing, unexpected, or different entry.
 */
function differences( expected, actual ) {
	const lines = [];
	for ( const name of new Set( [ ...Object.keys( expected ), ...Object.keys( actual ) ] ) ) {
		// The texts are compared, not used as keys, and both come from the same script.
		// nosemgrep: javascript.lang.correctness.no-stringify-keys.no-stringify-keys
		const [ before, after ] = [ JSON.stringify( expected[ name ] ), JSON.stringify( actual[ name ] ) ];
		if ( after === undefined ) {
			lines.push( `missing: ${ name }` );
		} else if ( before === undefined ) {
			lines.push( `unexpected: ${ name }` );
		} else if ( before !== after ) {
			lines.push( `different: ${ name }: ${ before.slice( 0, 200 ) } became ${ after.slice( 0, 200 ) }` );
		}
	}
	return lines;
}

/**
 * Take one property of each table.
 *
 * @param {Object} tables   Tables by name.
 * @param {string} property Property to take.
 * @return {Object} The property's values by table name.
 */
function pick( tables, property ) {
	return Object.fromEntries( Object.entries( tables ).map( ( [ name, table ] ) => [ name, table[ property ] ] ) );
}

/**
 * Compare two databases, down to the rows that differ.
 *
 * @param {Object} expected Tables of the exported site.
 * @param {Object} actual   Tables of the imported site.
 * @return {string[]} One line per difference.
 */
function databaseDifferences( expected, actual ) {
	// A site that comes from MySQL has the same columns on MariaDB, but its definitions are worded differently.
	const property = fromMariaDB ? 'definition' : 'columns';
	const lines = differences( pick( expected, property ), pick( actual, property ) );
	for ( const [ name, table ] of Object.entries( expected ) ) {
		const [ before, after ] = [ new Set( table.rows ), new Set( actual[ name ]?.rows ) ];
		lines.push(
			...table.rows.filter( ( row ) => ! after.has( row ) ).map( ( row ) => `${ name }: lost or changed row ${ row }` ),
			...( actual[ name ]?.rows ?? [] ).filter( ( row ) => ! before.has( row ) ).map( ( row ) => `${ name }: new or changed row ${ row }` ),
		);
	}
	return lines;
}

/**
 * Follow the running export in a second session, and end that session's login.
 *
 * @param {import('@playwright/test').Page} page The screen with the running export.
 */
async function expiredLogin( page ) {
	const context = await page.context().browser().newContext( { storageState: await page.context().storageState() } );
	const other = await context.newPage();
	await other.goto( SCREEN );
	await context.clearCookies();
	const status = other.locator( '.sse-export-progress .sse-export-status' );
	const running = await status.innerText();
	await other.waitForFunction( ( before ) => document.querySelector( '.sse-export-status' ).textContent.trim() !== before, running.trim(), { timeout: 20000 } );
	const expired = await status.innerText();
	check( 'the spinner beside it has stopped', await other.locator( '.sse-export-progress .spinner' ).isHidden() );
	check( 'a page without a login says that it cannot follow the export, in place of "running"', expired.includes( 'This page can no longer follow the export' ) && expired.includes( 'Reload this page' ), { running, expired } );
	check( 'and does not promise to reload any more', ! ( await other.locator( '.sse-export-progress' ).innerText() ).includes( 'reloads when' ) );
	await context.close();
}

/**
 * Submit the export form and wait until the finished export is shown.
 *
 * @param {import('@playwright/test').Page}                               page     The exporter's screen.
 * @param {string}                                                        limit    Value of the file size field.
 * @param {function(import('@playwright/test').Page): Promise<void>|void} [during] Called while the export runs.
 * @return {Promise<string>} Text of the success notice, or of whatever notices are shown instead.
 */
async function exportSite( page, limit, during = () => undefined ) {
	await page.goto( SCREEN );
	await page.locator( '#sse_max_file_size' ).selectOption( limit );
	await submitForm( page, page.locator( '.sse-export-form [type="submit"]' ) );

	// The export runs in the background. Its screen asks for the state every five seconds, and loads
	// again when the export has ended; nothing here helps it along.
	const progress = page.locator( '.sse-export-progress' );
	if ( await progress.count() > 0 ) {
		const origin = await page.evaluate( () => performance.timeOrigin );
		check( `limit ${ limit }: a running export shows its state in place of the form`, await page.locator( '.sse-export-form' ).count() === 0 && ( await progress.innerText() ).length > 40 );
		check( `limit ${ limit }: a spinner shows that it is alive`, await progress.locator( '.spinner' ).isVisible() );
		const [ first ] = await Promise.allSettled( [ during( page ), waitForNewPage( page, origin ) ] );
		check( `limit ${ limit }: nothing went wrong beside the export`, first.status === 'fulfilled', String( first.reason ) );
	}
	return ( await page.locator( '.notice-success, .notice-error' ).allInnerTexts() ).join( '\n' );
}

/**
 * Check the lists of exports and of recent activity on small screens: nothing is wider than they are, and
 * every value has the name of its column.
 *
 * @param {import('@playwright/test').Page} page The screen with an export.
 */
async function narrowScreen( page ) {
	const size = page.viewportSize();
	await page.setViewportSize( { width: 320, height: 800 } );
	const found = await page.evaluate( () => {
		const screen = document.documentElement.clientWidth;
		const outside = [ ...document.querySelectorAll( '#wpbody-content .wrap *' ) ].filter( ( element ) => element.checkVisibility() && element.getBoundingClientRect().right > screen + 1 );
		const tables = [ ...document.querySelectorAll( '.sse-archive-table, .sse-activity-table' ) ].map( ( table ) => ( {
			// The name of an export is the heading of its row, and stands there without a name of its column.
			headings: [ ...table.querySelectorAll( 'thead th' ) ].slice( table.querySelectorAll( 'tbody tr:first-child th' ).length ).map( ( heading ) => heading.textContent.trim() ),
			names: [ ...table.querySelectorAll( 'tbody tr:first-child td' ) ].map( ( cell ) => globalThis.getComputedStyle( cell, '::before' ).content.slice( 1, -1 ) ),
		} ) );
		return { sideways: document.documentElement.scrollWidth - screen, outside: outside.map( ( element ) => `${ element.tagName } ${ element.className }` ), tables };
	} );
	check( 'a narrow screen does not scroll sideways, and nothing is outside it', found.sideways <= 0 && found.outside.length === 0, found );
	check( 'both lists name the column of each value there', found.tables.length === 2 && found.tables.every( ( { headings, names } ) => headings.length > 2 && headings.join() === names.join() ), found.tables );
	check( 'the buttons of the export are in reach there', await page.locator( '.sse-archive-actions a' ).isVisible() && await page.locator( '.sse-confirm-delete button' ).isVisible() );
	await axe( page, 'the lists on a narrow screen' );

	// The smallest screen with columns: a message in one long word wraps, and leaves the short words beside it whole.
	await page.setViewportSize( { width: 800, height: 800 } );
	const columns = await page.locator( '.sse-activity-table tbody tr' ).first().evaluate( ( row ) => {
		row.querySelector( 'td:last-child' ).textContent = 'long-name'.repeat( 60 );
		const lines = [ ...row.querySelectorAll( 'td:nth-child(2), td:nth-child(3)' ) ].map( ( cell ) => {
			const text = document.createRange();
			text.selectNodeContents( cell );
			return text.getClientRects().length;
		} );
		return { lines, sideways: document.documentElement.scrollWidth - document.documentElement.clientWidth };
	} );
	check( 'a long message leaves the short columns beside it whole', columns.lines.join() === '1,1' && columns.sideways <= 0, columns );
	await page.goto( SCREEN );
	await page.setViewportSize( size );
}

/**
 * The first export: the size limit, the notice of what was left out, the list, and deletion.
 *
 * @param {import('@playwright/test').Page} page Page of the administrator.
 */
async function limitedExport( page ) {
	await page.goto( SCREEN );
	await axe( page, 'the screen before an export' );
	check( 'the screen shows no error and no import warning', await page.locator( '.notice-error' ).count() === 0 && ! ( await page.locator( '.wrap' ).innerText() ).includes( 'wp-config.php outside' ) );

	const notice = await exportSite( page, LIMIT );
	check( 'an export with a size limit succeeds', notice.includes( 'Site export successfully created!' ), notice );
	check(
		'the notice counts what was left out, one of each kind',
		notice.includes( 'Left out of the export: 1 unreadable file or directory, 1 symbolic link, 1 special file such as a socket or named pipe, 1 file or directory with a backslash in its name, and 1 file over the size limit.' ),
		notice,
	);
	await axe( page, 'the screen with a finished export' );

	// 49 GB on one line: a long file name beside it leaves the size a narrow column.
	const lines = await page.locator( '.sse-archive-size' ).evaluate( ( cell ) => {
		cell.textContent = '49 GB';
		cell.closest( 'tr' ).querySelector( 'code' ).append( '-long-name'.repeat( 30 ) );
		const text = document.createRange();
		text.selectNodeContents( cell );
		return text.getClientRects().length;
	} );
	check( 'a size stays on one line', lines === 1, lines );
	await page.goto( SCREEN );

	const remove = page.locator( '.sse-confirm-delete button' );
	const filename = await page.locator( '.sse-archive-table tbody code' ).innerText();
	let question = '';
	page.once( 'dialog', ( dialog ) => {
		question = dialog.message();
		return dialog.dismiss();
	} );
	await remove.click();
	check( 'the question before a deletion names the file', filename.endsWith( '.zip' ) && question.includes( filename ), question );
	await page.goto( SCREEN );
	check( 'refusing the question keeps the export', await remove.count() === 1 );
	page.once( 'dialog', ( dialog ) => dialog.accept() );
	await submitForm( page, remove );
	check( 'confirming it deletes the export', await remove.count() === 0 );
	const left = inside( SOURCE, 'sh', '-c', "find /tmp -path /tmp/wp-cli-cache -prune -o \\( -name '*.zip' -o -name '*_db_*' -o -name '*_files_*' \\) -print" );
	check( 'nothing of the deleted export is left on the server', left.out.trim() === '', left.out );
}

/**
 * The second export: complete, downloaded, and refused to everyone else.
 *
 * @param {import('@playwright/test').Page}    page    Page of the administrator.
 * @param {import('@playwright/test').Browser} browser Browser.
 * @return {Promise<string>} Path of the downloaded archive.
 */
async function fullExport( page, browser ) {
	const notice = await exportSite( page, '0', expiredLogin );
	check( 'an export without a limit succeeds', notice.includes( 'Site export successfully created!' ), notice );
	check( 'the notice no longer names a file over the limit', ! notice.includes( 'size limit' ), notice );

	const link = page.locator( '.sse-archive-actions a' );
	check( 'one export is listed', await link.count() === 1 );
	await narrowScreen( page );
	const url = await link.getAttribute( 'href' );

	const visitor = await browser.newContext();
	const refused = await visitor.request.get( url, { maxRedirects: 0 } );
	check( 'a visitor cannot use the download link', refused.status() !== 200 && ! ( refused.headers()[ 'content-type' ] || '' ).includes( 'zip' ), refused.status() );
	const editorPage = await visitor.newPage();
	await login( editorPage, 'editor' );
	const editorDownload = await visitor.request.get( url, { maxRedirects: 0 } );
	check( 'an editor cannot use it either', editorDownload.status() === 403, editorDownload.status() );
	const editorScreen = await visitor.request.get( SCREEN );
	check( 'an editor cannot open the screen', editorScreen.status() === 403, editorScreen.status() );
	await visitor.close();
	const forged = await page.request.get( url.replace( /_wpnonce=[^&]+/, '_wpnonce=0123456789' ), { maxRedirects: 0 } );
	check( 'the link does not work with another nonce', forged.status() === 403, forged.status() );

	const waiting = page.waitForEvent( 'download' );
	await link.click();
	const download = await waiting;
	check( 'the download has the archive\'s name', ARCHIVE_NAME.test( download.suggestedFilename() ), download.suggestedFilename() );
	const archive = path.join( OUT, 'e2e-export.zip' );
	await download.saveAs( archive );
	const onServer = inside( SOURCE, 'sh', '-c', `find /tmp -name '${ download.suggestedFilename() }' -exec sha256sum {} +` ).out.split( ' ' )[ 0 ];
	docker( 'cp', archive, `${ TARGET }:/tmp/e2e-export.zip` );
	const received = inside( TARGET, 'sha256sum', '/tmp/e2e-export.zip' ).out.split( ' ' )[ 0 ];
	check( 'the downloaded file is the file on the server, byte for byte', onServer.length === 64 && onServer === received, { onServer, received } );
	return archive;
}

/**
 * Prove that the comparison would notice a loss: change one row and one file, and compare again.
 *
 * @param {{ files: Object, tables: Object }} before The exported site.
 * @param {{ files: Object, tables: Object }} after  The imported site.
 */
function compareControl( before, after ) {
	const changed = structuredClone( after );
	changed.tables.wp_e2e_types.rows.pop();
	delete changed.files[ 'wp-content/uploads/e2e/size-0.bin' ];
	const found = [ ...databaseDifferences( before.tables, changed.tables ), ...differences( after.files, changed.files ) ];
	check( 'control: a lost row and a lost file are noticed', found.length === 2, found );
}

/**
 * Restore the archive on the empty server and compare the two sites.
 *
 * @param {{ files: Object, tables: Object }} before The site as it was before the exports.
 */
function restore( before ) {
	check( 'the server for the import is empty at first', Object.keys( json( TARGET, 'php', '/e2e/file-state.php' ) ).length === 0 && Object.keys( json( TARGET, 'php', '/e2e/database-state.php' ) ).length === 0 );
	const run = inside( TARGET, 'bash', '/e2e/import-archive.sh', '/tmp/e2e-export.zip' );
	check( 'the archive imports as EngineScript imports it', run.ok, run.err || run.out );
	const manifest = Object.fromEntries( [ ...run.out.matchAll( /^manifest (\w+)=(.*)$/gm ) ].map( ( match ) => [ match[ 1 ], match[ 2 ] ] ) );
	check( 'the manifest describes the site', manifest.home_url === BASE && manifest.site_url === BASE && manifest.table_prefix === 'wp_' && manifest.wp_config_in_archive === 'yes', manifest );

	const after = siteState( TARGET );
	const leftOut = json( SOURCE, 'cat', '/tmp/e2e-left-out.json' );
	check( 'the fixture has files that an export leaves out', leftOut.length > 10 && leftOut.every( ( name ) => name in before.files ), leftOut.filter( ( name ) => ! ( name in before.files ) ) );
	const expected = Object.fromEntries( Object.entries( before.files ).filter( ( [ name ] ) => ! leftOut.includes( name ) ) );
	check( 'the site has thousands of files, the one over the limit among them', Object.keys( expected ).length > 2000 && LARGE_FILE in expected, Object.keys( expected ).length );

	const files = differences( expected, after.files );
	check( `all ${ Object.keys( expected ).length } files and directories arrive with their contents, permissions, and times, and no others`, files.length === 0, files );
	const rows = Object.values( before.tables ).reduce( ( total, table ) => total + table.rows.length, 0 );
	const database = databaseDifferences( before.tables, after.tables );
	check( `all ${ Object.keys( before.tables ).length } tables arrive with their ${ fromMariaDB ? 'definitions' : 'columns' } and ${ rows } rows`, rows > 20000 && database.length === 0, database );
	compareControl( before, after );
}

/**
 * Request an address of the imported site, with its cookies.
 *
 * @param {...string} args Arguments of curl.
 * @return {{ ok: boolean, out: string, err: string }} Whether curl exited with 0, and its output.
 */
function requestImported( ...args ) {
	return inside( TARGET, 'curl', '-s', '-L', '-c', '/tmp/e2e-cookies', '-b', '/tmp/e2e-cookies', ...args );
}

/** Use the imported site: its pages, its media, and a login with the old password. */
function checkImportedSite() {
	const front = requestImported( '-w', '\n%{http_code}', `${ BASE }/` );
	check( 'the imported site shows its front page', front.out.trim().endsWith( '200' ) && front.out.includes( 'Site &quot;to&quot; export' ) && front.out.includes( 'E2E marker' ), front.out.slice( -300 ) );
	const image = inside( TARGET, 'wp', 'eval', "echo wp_get_attachment_url( get_post_thumbnail_id( get_page_by_path( 'e2e-marker', OBJECT, 'post' ) ) );" );
	const media = requestImported( '-o', '/dev/null', '-w', '%{http_code} %{content_type}', image.out.trim() );
	check( 'the imported site serves the post\'s image', media.out === '200 image/png', [ image.out, media.out ] );
	requestImported( '-o', '/dev/null', `${ BASE }/wp-login.php` );
	const dashboard = requestImported( '--data-urlencode', 'log=admin', '--data-urlencode', `pwd=${ PASS }`, '-d', 'testcookie=1', `${ BASE }/wp-login.php` );
	check( 'the old password logs in to the imported site', dashboard.out.includes( 'id="wpadminbar"' ), dashboard.out.slice( 0, 200 ) );
	const option = inside( TARGET, 'wp', 'eval', "$o = get_option( 'e2e_option' ); echo $o['object']->a['b'], ' ', false !== strpos( $o['text'], '👩‍💻🎉' ) ? 'emoji' : 'no emoji';" );
	check( 'WordPress reads the serialized option', option.out.trim() === '1 emoji', option.out + option.err );
	const integrity = inside( TARGET, 'wp', 'core', 'verify-checksums' );
	check( 'the imported WordPress files match the official checksums', integrity.ok, integrity.err );
}

/** Run every part in one browser, then report and exit. */
async function main() {
	const browser = await playwright[ engine ].launch();
	const context = await browser.newContext( { acceptDownloads: true } );
	const page = await context.newPage();
	try {
		await login( page );
		// The dashboard saves settings of its own shortly after it is shown.
		await page.waitForLoadState( 'networkidle' );
		const before = siteState( SOURCE );
		await limitedExport( page );
		await fullExport( page, browser );
		restore( before );
		checkImportedSite();
		const log = inside( SOURCE, 'sh', '-c', 'cat /tmp/e2e-debug.log 2>/dev/null || true' ).out.split( '\n' ).filter( ( line ) => /PHP (Fatal|Warning|Notice|Deprecated)/.test( line ) && line.includes( 'enginescript-site-exporter' ) );
		check( 'the plugin caused no PHP error or warning', log.length === 0, log );
	} catch ( error ) {
		check( 'the run completed', false, String( error?.stack || error ) );
		await page.screenshot( { path: path.join( OUT, `export-${ engine }-failure.png` ), fullPage: true } ).catch( () => undefined );
	} finally {
		await browser.close();
	}
	console.log( `\n${ state.checks - state.failures } of ${ state.checks } checks passed.` );
	// The folder is E2E_OUT, set by whoever runs the test, and the name is one of three engines.
	// nosemgrep: javascript_pathtraversal_rule-non-literal-fs-filename, gitlab.eslint.detect-non-literal-fs-filename
	fs.writeFileSync( path.join( OUT, 'export-browser-results.txt' ), `${ state.results.join( '\n' ) }\n` );
	process.exit( state.failures === 0 && state.checks > 0 ? 0 : 1 );
}

main();

/*
 * Helpers for the export test: configuration, commands in the two servers, checks, login, and axe.
 * See tests/e2e/README.md for the environment variables.
 */

const AxeBuilder = require( '@axe-core/playwright' ).default;
const { spawnSync } = require( 'node:child_process' );
const os = require( 'node:os' );

const BASE = ( process.env.E2E_BASE_URL || 'http://127.0.0.1:8895' ).replace( /\/$/, '' );
const PASS = process.env.E2E_ADMIN_PASSWORD;
const OUT = process.env.E2E_OUT || os.tmpdir();
const SOURCE = 'es-exp-e2e-wp';
const TARGET = 'es-exp-e2e-import';

if ( ! PASS ) {
	console.error( 'Set E2E_ADMIN_PASSWORD; see tests/e2e/README.md.' );
	process.exit( 2 );
}

const state = { checks: 0, failures: 0, results: [] };

/**
 * Record one check and print it.
 *
 * @param {string}  label  What the check proves.
 * @param {boolean} ok     Whether it passed.
 * @param {unknown} detail What to print when it fails.
 */
function check( label, ok, detail ) {
	state.checks++;
	if ( ! ok ) {
		state.failures++;
	}
	const line = `${ ok ? 'PASS' : 'FAIL' } ${ label }${ ok || detail === undefined ? '' : ` :: ${ JSON.stringify( detail ).slice( 0, 1500 ) }` }`;
	state.results.push( line );
	console.log( line );
}

/**
 * Run a docker command.
 *
 * @param {...string} args Arguments of docker.
 * @return {{ ok: boolean, out: string, err: string }} Whether it exited with 0, and its output.
 */
function docker( ...args ) {
	const run = spawnSync( 'docker', args, { encoding: 'utf8', maxBuffer: 256 * 1024 * 1024 } );
	return { ok: run.status === 0, out: run.stdout || '', err: run.stderr || String( run.error || '' ) };
}

/**
 * Run a command in one of the servers as the web server's user.
 *
 * @param {string}    server Container.
 * @param {...string} args   Command and its arguments.
 * @return {{ ok: boolean, out: string, err: string }} Whether it exited with 0, and its output.
 */
function inside( server, ...args ) {
	return docker( 'exec', '-u', 'www-data', '-w', '/var/www/html', '-e', 'WP_CLI_CACHE_DIR=/tmp/wp-cli-cache', server, ...args );
}

/**
 * Run a command that must work and print JSON.
 *
 * @param {string}    server Container.
 * @param {...string} args   Command and its arguments.
 * @return {Object} The parsed output.
 */
function json( server, ...args ) {
	const run = inside( server, ...args );
	if ( ! run.ok ) {
		throw new Error( `${ args.join( ' ' ) } failed: ${ run.err || run.out }` );
	}
	return JSON.parse( run.out );
}

/**
 * Mark the document that is open, so that waitForNewPage() can tell a new one from it.
 *
 * performance.timeOrigin cannot tell them apart: WebKit works it out again on each read, and on some
 * pages it changes by a millisecond.
 *
 * @param {import('@playwright/test').Page} page Page.
 */
async function markPage( page ) {
	await page.evaluate( () => {
		globalThis.esTestOldPage = true;
	} );
}

/**
 * Wait until a page other than the marked one has loaded.
 *
 * @param {import('@playwright/test').Page} page Page.
 */
async function waitForNewPage( page ) {
	await page.waitForFunction( () => ! globalThis.esTestOldPage && document.readyState === 'complete', null, { timeout: 240000, polling: 250 } );
}

/**
 * Click a button that loads a page, and wait for a new document, not the old one.
 *
 * @param {import('@playwright/test').Page}    page   Page with the button.
 * @param {import('@playwright/test').Locator} button Button.
 */
async function submitForm( page, button ) {
	await markPage( page );
	await button.click();
	await waitForNewPage( page );
}

/**
 * Log in.
 *
 * WordPress's login page moves the focus to the username 200 ms after it loads. When that happens
 * while the password is being typed, the text goes into the username field. It happens once per page,
 * so when a field does not hold its own value, both are filled in again.
 *
 * @param {import('@playwright/test').Page} page Page to log in with.
 * @param {string}                          user Login name.
 */
async function login( page, user = 'admin' ) {
	await page.goto( `${ BASE }/wp-login.php` );
	const fields = [ [ page.locator( '#user_login' ), user ], [ page.locator( '#user_pass' ), PASS ] ];
	for ( let attempt = 0; attempt < 3; attempt++ ) {
		for ( const [ field, value ] of fields ) {
			await field.fill( value );
		}
		const values = await Promise.all( fields.map( ( [ field ] ) => field.inputValue() ) );
		if ( values[ 0 ] === user && values[ 1 ] === PASS ) {
			await submitForm( page, page.locator( '#wp-submit' ) );
			return;
		}
	}
	throw new Error( 'The login form did not keep the values that were filled in.' );
}

/**
 * Check the plugin's screen with axe-core.
 *
 * @param {import('@playwright/test').Page} page  Page to check.
 * @param {string}                          label Name of the screen in the results.
 */
async function axe( page, label ) {
	const result = await new AxeBuilder( { page } ).include( '#wpbody-content .wrap' ).analyze();
	check( `axe: ${ label }`, result.violations.length === 0, result.violations.map( ( v ) => `${ v.id }: ${ v.nodes.map( ( n ) => n.target.join( ' ' ) ).join( ', ' ) }` ) );
}

module.exports = { BASE, OUT, PASS, SOURCE, TARGET, axe, check, docker, inside, json, login, markPage, state, submitForm, waitForNewPage };

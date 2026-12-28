<?php
/**
 * Fills the site to export with content that is easy to lose or to change on the way.
 *
 * All of it is invented. Run once by docker-site.sh with `wp eval-file`. The paths an export must
 * leave out are written to /tmp/e2e-left-out.json, for the test to expect them.
 *
 * @package EngineScript_Site_Exporter
 */

global $wpdb;

/**
 * Stops the fixture when a step did not work, so that the test never runs on half of it.
 *
 * @param bool   $worked Whether it worked.
 * @param string $step   What was being done.
 */
function e2e_require( bool $worked, string $step ): void {
	if ( ! $worked ) {
		WP_CLI::error( "The fixture failed: {$step}" );
	}
}

// --- Database -------------------------------------------------------------------------------

$text = "Quotes ' \" ` and backslashes \\ \\\\ \\n, a tab\t, a line\nbreak, <b>HTML</b> & entities &amp;,\r\nüñîçødé, 漢字, and emoji 👩‍💻🎉. %s %d {placeholder} -- ; /* not a comment */";

$marker = wp_insert_post(
	wp_slash(
		[
			'post_title'   => 'E2E marker 🎉 "quoted"',
			'post_name'    => 'e2e-marker',
			'post_content' => $text,
			'post_status'  => 'publish',
			'tags_input'   => [ 'e2e-täg', "it's" ],
		]
	),
	true
);
e2e_require( is_int( $marker ), 'marker post' );
add_post_meta( $marker, 'e2e_meta', wp_slash( [ 'text' => $text, 'nested' => [ 1, 2.5, true, null, 'é' => '👍' ] ] ) );
wp_insert_comment( wp_slash( [ 'comment_post_ID' => $marker, 'comment_author' => "O'Brien", 'comment_content' => $text, 'comment_approved' => 1 ] ) );
update_option( 'e2e_option', [ 'text' => $text, 'object' => (object) [ 'a' => [ 'b' => 1 ] ] ], false );
update_option( 'e2e_empty', '' );
foreach ( range( 1, 60 ) as $number ) {
	wp_insert_post( [ 'post_title' => "Page {$number}", 'post_type' => 'page', 'post_status' => 0 === $number % 3 ? 'draft' : 'publish', 'post_content' => str_repeat( "Paragraph {$number}. ", 200 ) ] );
}

// Column types and values that a dump has to quote or convert.
$tables = [
	"CREATE TABLE {$wpdb->prefix}e2e_types (
		id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
		label VARCHAR(190) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL,
		raw LONGBLOB,
		price DECIMAL(20,6) DEFAULT NULL,
		ratio DOUBLE DEFAULT NULL,
		happened DATETIME DEFAULT NULL,
		flags BIT(8) DEFAULT NULL,
		kind ENUM('one','two','it''s') DEFAULT NULL,
		doubled DECIMAL(21,6) GENERATED ALWAYS AS (price * 2) STORED,
		PRIMARY KEY (id), UNIQUE KEY label (label), KEY happened (happened, kind)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
	"CREATE TABLE {$wpdb->prefix}e2e_myisam (id INT NOT NULL, note TEXT, FULLTEXT KEY note (note)) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4",
	"CREATE TABLE {$wpdb->prefix}e2e_latin (id INT NOT NULL PRIMARY KEY, note VARCHAR(100)) ENGINE=InnoDB DEFAULT CHARSET=latin1",
	"CREATE TABLE {$wpdb->prefix}e2e_empty (id INT NOT NULL PRIMARY KEY) ENGINE=InnoDB",
	"CREATE TABLE {$wpdb->prefix}e2e_many (id INT NOT NULL PRIMARY KEY, body VARCHAR(255)) ENGINE=InnoDB",
];
foreach ( $tables as $sql ) {
	e2e_require( false !== $wpdb->query( $sql ), "create table: {$wpdb->last_error}" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Fixed statements.
}

$every_byte = implode( '', array_map( 'chr', range( 0, 255 ) ) );
$dbh        = $wpdb->dbh;
$dbh->query( "SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO'" );
$statement = $dbh->prepare( "INSERT INTO {$wpdb->prefix}e2e_types (id, label, raw, price, ratio, happened, flags, kind) VALUES (?, ?, ?, ?, ?, ?, ?, ?)" );
foreach (
	[
		[ 0, 'row zero', '', '0.000001', 1.0E-300, '0000-00-00 00:00:00', 0, 'one' ],
		[ 1, $text === '' ? null : mb_substr( $text, 0, 150 ), $every_byte, '-12345678901234.123456', 0.1, '1999-12-31 23:59:59', 255, "it's" ],
		[ 2, null, null, null, null, null, null, null ],
		[ 18446744073709 , '👩‍💻', str_repeat( $every_byte, 8192 ), '1', 1.7976931348623157E+308, '2038-01-19 03:14:08', 129, 'two' ],
	] as $row
) {
	e2e_require( $statement->execute( $row ), "types row: {$statement->error}" );
}
$statement = $dbh->prepare( "INSERT INTO {$wpdb->prefix}e2e_myisam VALUES (?, ?)" );
e2e_require( $statement->execute( [ 1, $text ] ), 'MyISAM row' );
$statement = $dbh->prepare( "INSERT INTO {$wpdb->prefix}e2e_latin VALUES (?, ?)" );
e2e_require( $statement->execute( [ 1, 'Café à la crème €' ] ), 'latin1 row' );
foreach ( array_chunk( range( 1, 20000 ), 1000 ) as $chunk ) {
	$values = implode( ',', array_map( static fn( int $id ): string => "({$id},'" . hash( 'xxh128', (string) $id ) . "')", $chunk ) );
	e2e_require( false !== $dbh->query( "INSERT INTO {$wpdb->prefix}e2e_many VALUES {$values}" ), 'many rows' );
}

// --- Files ----------------------------------------------------------------------------------

$base     = ABSPATH . 'wp-content/uploads/e2e/';
$left_out = [];

/**
 * Writes a file below the site's root.
 *
 * @param string $path     Absolute path.
 * @param string $contents Contents.
 */
function e2e_file( string $path, string $contents ): void {
	wp_mkdir_p( dirname( $path ) );
	e2e_require( strlen( $contents ) === file_put_contents( $path, $contents ), "write {$path}" );
}

// Sizes around the 512-byte blocks of a TAR, and one that is larger than any read buffer.
foreach ( [ 0, 1, 511, 512, 513, 1024, 10240 ] as $size ) {
	e2e_file( "{$base}size-{$size}.bin", 0 === $size ? '' : random_bytes( $size ) );
}
e2e_file( "{$base}random-3mb.bin", random_bytes( 3 * MB_IN_BYTES + 7 ) );
// Names that need quoting, that are longer than a TAR header's name field (100 bytes) or its name and prefix (255), or that look like options.
e2e_file( "{$base}spaces & 'quotes' \"double\" \$HOME `x`.txt", 'quoting' );
e2e_file( "{$base}ünïcödé 漢字 👩‍💻.txt", 'unicode' );
e2e_file( "{$base}-rf --help.txt", 'option' );
e2e_file( "{$base}line\nbreak.txt", 'line break' );
e2e_file( $base . str_repeat( 'n', 100 ) . '.txt', 'name over 100 bytes' );
e2e_file( $base . str_repeat( 'm', 250 ), 'name of 250 bytes' );
e2e_file( $base . str_repeat( 'deep-directory-name/', 30 ) . 'end.txt', 'path over 600 bytes' );
// Permissions and an old modification time.
e2e_file( "{$base}run.sh", "#!/bin/sh\n" );
chmod( "{$base}run.sh", 0755 );
e2e_file( "{$base}read-only.txt", 'read only' );
chmod( "{$base}read-only.txt", 0444 );
e2e_file( "{$base}old.txt", 'old' );
touch( "{$base}old.txt", 981173106 );
wp_mkdir_p( "{$base}empty-directory" );
// Names close to the excluded ones, which an export must keep.
foreach ( [ '.gitignore', 'my.git', 'htaccess', '.htaccess.bak', 'cache/kept.txt', 'temp/kept.txt', 'user.ini' ] as $name ) {
	e2e_file( "{$base}lookalike/{$name}", $name );
}
// Over the form's 100 MiB limit; sparse, so it takes no room.
$large = fopen( "{$base}large.bin", 'wb' );
e2e_require( ftruncate( $large, 101 * MB_IN_BYTES ) && fclose( $large ), 'large file' );

// Left out by the exporter's rules.
foreach ( [ '.htaccess', 'wp-content/uploads/e2e/.htaccess', 'wp-content/uploads/e2e/.user.ini', 'wp-content/uploads/e2e/.DS_Store', 'wp-content/uploads/e2e/.git/config', 'wp-content/cache/page.html', 'wp-content/upgrade/old.zip', 'wp-content/temp/session' ] as $name ) {
	// A comment, because Apache reads .htaccess.
	e2e_file( ABSPATH . $name, "# left out\n" );
	$left_out[] = $name;
}
array_push( $left_out, 'wp-content/uploads/e2e/.git', 'wp-content/plugins/akismet/.htaccess' );

// Left out because they are not ordinary readable files; the success notice counts one of each.
e2e_file( "{$base}private.txt", 'unreadable' );
chmod( "{$base}private.txt", 0000 );
e2e_file( "{$base}back\\slash.txt", 'backslash' );
e2e_require( symlink( '/etc', "{$base}link-outside" ) && posix_mkfifo( "{$base}pipe", 0600 ), 'link and pipe' );
array_push( $left_out, 'wp-content/uploads/e2e/private.txt', 'wp-content/uploads/e2e/back\\slash.txt', 'wp-content/uploads/e2e/link-outside', 'wp-content/uploads/e2e/pipe' );

// A media library entry with its generated sizes.
$image = imagecreatetruecolor( 900, 600 );
imagefilledrectangle( $image, 100, 100, 500, 400, imagecolorallocate( $image, 200, 30, 90 ) );
$upload = wp_upload_bits( 'e2e-photo.png', null, '' );
imagepng( $image, $upload['file'] );
require_once ABSPATH . 'wp-admin/includes/image.php';
$attachment = wp_insert_attachment( [ 'post_title' => 'E2E photo', 'post_mime_type' => 'image/png' ], $upload['file'], $marker );
wp_update_attachment_metadata( $attachment, wp_generate_attachment_metadata( $attachment, $upload['file'] ) );
set_post_thumbnail( $marker, $attachment );

file_put_contents( '/tmp/e2e-left-out.json', wp_json_encode( $left_out ) );
WP_CLI::success( 'The site to export is ready.' );

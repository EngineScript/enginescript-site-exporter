<?php
/**
 * Prints the site's database as JSON: each table's definition, its columns, and a hash of each row.
 *
 * The export test compares the output of the exported and of the imported site. Rows that change by
 * themselves while an export runs are left out: sessions, transients, WordPress's cron list, and the
 * exporter's own records. MySQL and MariaDB word the same definition differently, so the columns are
 * listed as well, in terms that both share.
 *
 * Usage: php /e2e/database-state.php
 *
 * @package EngineScript_Site_Exporter
 */

mysqli_report( MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT );
$database = new mysqli( getenv( 'WORDPRESS_DB_HOST' ), getenv( 'WORDPRESS_DB_USER' ), getenv( 'WORDPRESS_DB_PASSWORD' ), getenv( 'WORDPRESS_DB_NAME' ) );
$database->set_charset( 'utf8mb4' );

$volatile = [
	'wp_options'  => '/^(cron|_transient_|_site_transient_|sse_|esse_)/',
	'wp_usermeta' => '/^session_tokens$/',
];
$name_key = [
	'wp_options'  => 'option_name',
	'wp_usermeta' => 'meta_key',
];

$columns = 'SELECT COLUMN_NAME, DATA_TYPE, CHARACTER_MAXIMUM_LENGTH, NUMERIC_SCALE, IS_NULLABLE, COLUMN_KEY'
	. ' FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION';
$state   = [];
foreach ( $database->query( 'SHOW TABLES' )->fetch_all() as [ $table ] ) {
	$definition = $database->query( "SHOW CREATE TABLE `{$table}`" )->fetch_row()[1];
	$rows       = [];
	foreach ( $database->query( "SELECT * FROM `{$table}`", MYSQLI_USE_RESULT ) as $row ) {
		if ( isset( $volatile[ $table ] ) && 1 === preg_match( $volatile[ $table ], $row[ $name_key[ $table ] ] ) ) {
			continue;
		}
		$rows[] = ( $row[ $name_key[ $table ] ?? '' ] ?? reset( $row ) ) . ' ' . hash( 'sha256', serialize( $row ) );
	}
	sort( $rows, SORT_STRING );
	$state[ $table ] = [
		// The next number depends on the rows that are left out above.
		'definition' => preg_replace( '/ AUTO_INCREMENT=\d+/', '', $definition ),
		'columns'    => $database->execute_query( $columns, [ $table ] )->fetch_all(),
		'rows'       => $rows,
	];
}

echo json_encode( $state, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE ), "\n";

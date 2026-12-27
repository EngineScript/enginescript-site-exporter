<?php
/**
 * Prints every file and directory of the site as JSON: type, size, permissions, modification time, and hash.
 *
 * The export test compares the output of the exported and of the imported site. Links and special
 * files are listed too, so that one that got into an export is noticed. The export keeps the nine
 * permission bits and drops the set-user-ID, set-group-ID, and sticky bits, so those are not read.
 *
 * Usage: php /e2e/file-state.php
 *
 * @package EngineScript_Site_Exporter
 */

$root  = '/var/www/html';
$state = [];
$items = new RecursiveIteratorIterator(
	new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ),
	RecursiveIteratorIterator::SELF_FIRST,
	RecursiveIteratorIterator::CATCH_GET_CHILD
);

foreach ( $items as $item ) {
	$name  = substr( $item->getPathname(), strlen( $root ) + 1 );
	$entry = [ 'type' => $item->getType() ];

	if ( 'link' !== $entry['type'] ) {
		$entry['mode']  = decoct( $item->getPerms() & 0777 );
		$entry['mtime'] = $item->getMTime();
	}

	// WordPress writes and removes a test file here whenever it chooses how to access files, also during an export.
	if ( 'wp-content' === $name ) {
		unset( $entry['mtime'] );
	}

	if ( 'file' === $entry['type'] ) {
		$entry['size'] = $item->getSize();
		$entry['hash'] = $item->isReadable() ? hash_file( 'sha256', $item->getPathname() ) : 'unreadable';
	}

	$state[ $name ] = $entry;
}

ksort( $state, SORT_STRING );
echo json_encode( $state, JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT ), "\n";

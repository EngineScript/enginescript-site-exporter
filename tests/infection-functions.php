<?php
/**
 * Lets Infection change plain functions too.
 *
 * Infection only looks at code inside classes and passes over functions without a word, so a mistake
 * in one of this plugin's functions would go unreported. The limit is in one class of Infection's: the visitor
 * that notes which function each piece of code belongs to. This file, the "bootstrap" of
 * infection.json5, loads that class with the limit taken out: it treats a function as a method of
 * no particular class. The files in vendor/ stay as they are.
 *
 * An update of Infection that changes one of these places stops the run with a message.
 *
 * @package EngineScript_Site_Exporter
 */

( static function (): void {
	$visitor = 'Infection\PhpParser\Visitor\ReflectionVisitor';
	$file    = dirname( __DIR__ ) . '/vendor/infection/infection/src/PhpParser/Visitor/ReflectionVisitor.php';
	$code    = (string) file_get_contents( $file );

	$changes = [
		// Entering a function outside a class counts as entering a class that has no parents.
		'        if ($node instanceof Node\Stmt\ClassLike) {
            $this->classScopeStack[] = $this->getClassReflectionForNode($node);
        }
'                                                             => '        if ($node instanceof Node\Stmt\ClassLike) {
            $this->classScopeStack[] = $this->getClassReflectionForNode($node);
        } elseif ($node instanceof Node\Stmt\Function_ && $this->functionScopeStack === []) {
            $this->classScopeStack[] = new NullReflection();
            $this->methodName = $node->name->name;
        }
',
		// Its body is visited as well.
		'elseif ($node instanceof Node\Stmt\Function_) {
            return NodeVisitor::DONT_TRAVERSE_CURRENT_AND_CHILDREN;' => 'elseif (false) {
            return null;',
		// Leaving it leaves that class.
		'        if ($node instanceof Node\Stmt\ClassLike) {
            array_pop($this->classScopeStack);' => '        if ($node instanceof Node\Stmt\ClassLike || ($node instanceof Node\Stmt\Function_ && $this->functionScopeStack === [])) {
            array_pop($this->classScopeStack);',
		'        if ($node instanceof Node\Stmt\ClassMethod) {
            return true;' => '        if ($node instanceof Node\Stmt\ClassMethod || $node instanceof Node\Stmt\Function_) {
            return true;',
	];

	$code = str_replace( "\r\n", "\n", $code );
	foreach ( $changes as $original => $changed ) {
		$original = str_replace( "\r\n", "\n", $original );
		if ( 1 !== substr_count( $code, $original ) || class_exists( $visitor, false ) ) {
			throw new RuntimeException( 'Infection has changed: tests/infection-functions.php no longer fits its ReflectionVisitor class.' );
		}
		$code = str_replace( $original, str_replace( "\r\n", "\n", $changed ), $code );
	}

	$copy = (string) tempnam( sys_get_temp_dir(), 'infection' );
	file_put_contents( $copy, $code );
	require $copy;
	unlink( $copy ); /* nosemgrep: php.lang.security.unlink-use.unlink-use */
} )();

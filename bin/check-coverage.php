<?php
/**
 * Fails unless the Clover report shows 100 % of statements and methods covered.
 * Usage: php bin/check-coverage.php build/clover.xml
 *
 * @package Swiss_Shipping_Labels
 */

$report = isset( $argv[1] ) ? simplexml_load_file( $argv[1] ) : false;
if ( false === $report ) {
	fwrite( STDERR, "Cannot read the Clover report.\n" );
	exit( 2 );
}
$metrics = $report->project->metrics;
$pairs   = array(
	'statements' => array( (int) $metrics['coveredstatements'], (int) $metrics['statements'] ),
	'methods'    => array( (int) $metrics['coveredmethods'], (int) $metrics['methods'] ),
);
$failed  = false;
foreach ( $pairs as $name => $pair ) {
	echo "$name: $pair[0]/$pair[1]\n";
	$failed = $failed || $pair[0] < $pair[1];
}
exit( $failed ? 1 : 0 );

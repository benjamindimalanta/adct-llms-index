<?php
require 'C:/xampp/htdocs/autodealsuae/wp-load.php';
$p = get_page_by_path( 'ferrari' );
echo $p ? 'ferrari parent: ' . $p->post_parent . PHP_EOL : 'no ferrari' . PHP_EOL;
$b = get_page_by_path( 'brands' );
if ( $b ) {
	$kids = get_pages( array( 'parent' => $b->ID ) );
	echo 'brand children of Brands page: ' . count( $kids ) . PHP_EOL;
}

<?php
require 'C:/xampp/htdocs/autodealsuae/wp-load.php';

$slugs = array( 'cars', 'brands', 'about-us', 'contact-us', 'export-a-luxury-car-from-dubai-uae', 'happy-customers', 'sold-cars' );
foreach ( $slugs as $slug ) {
	$p = get_page_by_path( $slug );
	if ( $p ) {
		echo $slug . ' => ' . $p->ID . ' (' . $p->post_title . ')' . PHP_EOL;
	}
}

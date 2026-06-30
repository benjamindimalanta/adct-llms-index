<?php
require 'C:/xampp/htdocs/autodealsuae/wp-load.php';
$s = ADCT_LLMS_Settings::get();
$s['brands_taxonomy']           = 'product_brand';
$s['llms']['brands']['mode']    = 'taxonomy';
$s['full']['brands']['mode']    = 'taxonomy';
$s['llms']['brands']['enabled'] = true;
$s['full']['brands']['enabled'] = true;
ADCT_LLMS_Settings::update( $s );
ADCT_LLMS_File_Writer::regenerate_all();
echo substr_count( file_get_contents( ABSPATH . 'llms.txt' ), "\n" ) . " lines\n";

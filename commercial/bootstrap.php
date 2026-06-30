<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'ADCT_LLMS_COMMERCIAL' ) ) {
	define( 'ADCT_LLMS_COMMERCIAL', true );
}

require_once __DIR__ . '/class-adct-llms-license.php';
require_once __DIR__ . '/class-adct-llms-updater.php';

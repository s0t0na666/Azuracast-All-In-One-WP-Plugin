<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }
if ( ! class_exists( 'FLBuilderModule' ) ) { exit; }

final class AZNS_Beaver_Module extends FLBuilderModule {
    public function __construct() {
        parent::__construct([
            'name'=>'AzuraCast Radio',
            'description'=>'Render an AzuraCast station component.',
            'category'=>'AzuraCast',
            'dir'=>AZNS_DIR . 'includes/builders/azns-radio/',
            'url'=>AZNS_URL . 'includes/builders/azns-radio/',
            'partial_refresh'=>false,
        ]);
    }
}

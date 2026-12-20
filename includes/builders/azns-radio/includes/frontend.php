<?php
if (!defined('ABSPATH')) { exit; }
$azns_editor = class_exists('FLBuilderModel') && is_callable(['FLBuilderModel','is_builder_active']) && FLBuilderModel::is_builder_active();
echo AZNS_Builders::get()->render($settings ?? [], $azns_editor); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

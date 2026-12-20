<?php
if (!defined('ABSPATH')) { exit; }

use ET\Builder\Framework\DependencyManagement\Interfaces\DependencyInterface;
use ET\Builder\FrontEnd\Module\Style;
use ET\Builder\Packages\Module\Module;
use ET\Builder\Packages\Module\Options\Element\ElementClassnames;
use ET\Builder\Packages\ModuleLibrary\ModuleRegistration;

/** Divi 5 only; loaded from its dependency-tree hook, never on other themes. */
final class AZNS_Divi_Module implements DependencyInterface {
    public function load() {
        add_action('init', [self::class,'register_module']);
    }

    public static function register_module() {
        if (!class_exists(ModuleRegistration::class)) return;
        ModuleRegistration::register_module(__DIR__, ['render_callback'=>[self::class,'render']]);
    }

    public static function render($attrs, $content, $block, $elements = null) {
        $markup = AZNS_Builders::get()->render(AZNS_Builders::divi_settings($attrs));
        if (!$elements || !class_exists(Module::class)) return $markup;
        return Module::render([
            'orderIndex'=>$block->parsed_block['orderIndex'],
            'storeInstance'=>$block->parsed_block['storeInstance'],
            'attrs'=>$attrs,'elements'=>$elements,'id'=>$block->parsed_block['id'],
            'moduleClassName'=>'azns_divi_radio','name'=>$block->block_type->name,
            'moduleCategory'=>$block->block_type->category,
            'classnamesFunction'=>[self::class,'classnames'],
            'stylesComponent'=>[self::class,'styles'],
            'scriptDataComponent'=>[self::class,'script_data'],
            'children'=>$elements->style_components(['attrName'=>'module']) . '<div class="et_pb_module_inner">' . $markup . '</div>',
        ]);
    }

    public static function classnames($args) {
        $args['classnamesInstance']->add(ElementClassnames::classnames(['attrs'=>$args['attrs']['module']['decoration'] ?? []]));
    }

    public static function styles($args) {
        Style::add([
            'id'=>$args['id'],'name'=>$args['name'],'orderIndex'=>$args['orderIndex'],'storeInstance'=>$args['storeInstance'],
            'styles'=>[$args['elements']->style(['attrName'=>'module'])],
        ]);
    }

    public static function script_data($args) {
        $args['elements']->script_data(['attrName'=>'module']);
    }
}

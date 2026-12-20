<?php
namespace Elementor {
    class Controls_Manager {const TAB_CONTENT='content';const SELECT='select';const NUMBER='number';}
    class Widget_Base {
        public $controls=[]; public $settings=[];
        protected function start_controls_section(...$args) {}
        protected function add_control($key,$params) {$this->controls[$key]=$params;}
        protected function end_controls_section() {}
        protected function get_settings_for_display() {return $this->settings;}
        public function test_controls() {$this->register_controls();}
        public function test_render() {$this->render();}
    }
    class Plugin {public static $instance;}
}
namespace ET\Builder\Framework\DependencyManagement\Interfaces {interface DependencyInterface {public function load();}}
namespace ET\Builder\Packages\ModuleLibrary {
    class ModuleRegistration {public static $metadata;public static $args;public static function register_module($path,$args){self::$metadata=json_decode(file_get_contents($path.'/module.json'),true);self::$args=$args;}}
}
namespace {
    define('ABSPATH',__DIR__);
    define('AZNS_DIR',dirname(__DIR__).'/');define('AZNS_URL','https://example.test/plugin/');define('AZNS_VER','1.8.0');
    function add_action(...$args) {}
    function sanitize_title($v){return strtolower(trim($v));}
    function esc_html($v){return htmlspecialchars($v,ENT_QUOTES,'UTF-8');}
    function verify($c,$m){if(!$c)throw new \RuntimeException($m);}
    require AZNS_DIR.'includes/class-azns-likes.php';
    require AZNS_DIR.'includes/class-azns-shortcodes.php';
    require AZNS_DIR.'includes/class-azns-builders.php';
    class Stations {function all(){return ['radio'=>['shortcode'=>'radio','name'=>'Test & Radio']];}}
    class Renderer {public $call;function render($attributes,$content,$tag){$this->call=[$tag,$attributes];return '<rendered />';}}
    $renderer=new Renderer();
    $builder=new AZNS_Builders(new Stations(),$renderer);
    verify(count(AZNS_Builders::components())===10,'Catalog not reused');
    verify($builder->stations()['radio']==='Test & Radio (radio)','Dynamic station option missing');
    $manager=new class {public $widget;function register($widget){$this->widget=$widget;}};
    $builder->elementor($manager);
    $widget=$manager->widget;$widget->test_controls();
    verify(count($widget->controls)===9 && isset($widget->controls['station']['options']['radio']),'Elementor controls missing');
    $widget->settings=['component'=>'azura_top_tracks','station'=>'all','limit'=>55,'period'=>'30d','show_votes'=>'no'];
    ob_start();$widget->test_render();$html=ob_get_clean();
    verify($html==='<rendered />' && $renderer->call===['azura_top_tracks',['station'=>'all','limit'=>50,'period'=>'30d','show_art'=>'yes','show_votes'=>'no','show_filters'=>'yes']],'Elementor chart renderer options did not pass');
    $builder->beaver(); // inactive builder must never trigger missing-class fatal.
    if (true) {
        class FLBuilderModule {public $args;public function __construct($args){$this->args=$args;}}
        class FLBuilder {public static $module;public static $fields;static function register_module($name,$fields){self::$module=new $name();self::$fields=$fields;}}
    }
    $builder->beaver();
    verify(FLBuilder::$module instanceof AZNS_Beaver_Module && isset(FLBuilder::$fields['general']['sections']['radio']['fields']['station']['options']['radio']),'Beaver module fields not registered');
    $settings=(object)['component'=>'azura_player','station'=>'radio','sticky'=>'yes'];
    ob_start();include FLBuilder::$module->args['dir'].'includes/frontend.php';$html=ob_get_clean();
    verify($html==='<rendered />' && $renderer->call[1]['sticky']==='yes','Beaver must render with sticky option');
    $tree=new class {public $dep;function add_dependency($dep){$this->dep=$dep;}};
    $builder->divi($tree);verify($tree->dep instanceof AZNS_Divi_Module,'Divi dependency registration failed');
    AZNS_Divi_Module::register_module();
    $meta=\ET\Builder\Packages\ModuleLibrary\ModuleRegistration::$metadata;
    verify($meta['name']==='azns/radio-component' && count($meta['attributes'])===10,'Divi metadata missing controls');
    $attrs=['component'=>['innerContent'=>['desktop'=>['value'=>'azura_history']]],'station'=>['innerContent'=>['desktop'=>['value'=>'radio']]],'limit'=>['innerContent'=>['desktop'=>['value'=>'4']]]];
    verify(AZNS_Divi_Module::render($attrs,'',null)==='<rendered />' && $renderer->call===['azura_history',['station'=>'radio','limit'=>4,'native'=>true]],'Divi delegate failed');
    [$tag,$options]=AZNS_Builders::settings(['component'=>'malicious_shortcode','station'=>['bad'],'sticky'=>['yes']]);
    verify($tag==='azura_player' && $options['station']==='' && $options['sticky']==='no','Builder input not allowlisted');
    $before=$renderer->call;$preview=$builder->render(['station'=>'radio'],true);
    verify(str_contains($preview,'Test &amp; Radio') && $renderer->call===$before,'Editor preview must not start a stream');
    echo "Native builder adapter regression tests passed (stubbed APIs).\n";
}

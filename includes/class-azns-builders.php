<?php
if (!defined('ABSPATH')) { exit; }

/** Native builder adapters share an allowlisted renderer and never need raw shortcode input. */
final class AZNS_Builders {
    private static $instance;
    private $stations;
    private $shortcodes;

    public function __construct($stations, $shortcodes) {
        self::$instance = $this;
        $this->stations = $stations;
        $this->shortcodes = $shortcodes;
        add_action('elementor/widgets/register', [$this,'elementor']);
        add_action('init', [$this,'beaver'], 20);
        add_action('divi_module_library_modules_dependency_tree', [$this,'divi']);
        add_action('divi_visual_builder_assets_before_enqueue_scripts', [$this,'divi_assets']);
    }

    public static function get() { return self::$instance; }

    public static function components() {
        $out = [];
        foreach (AZNS_Shortcodes::CATALOG as $group) {
            foreach ($group as $tag => $info) $out[$tag] = $info[0];
        }
        return $out;
    }

    public function stations() {
        $out = [''=>'Default station','all'=>'All enabled stations (Top Tracks only)'];
        foreach ($this->stations->all() as $station) {
            // "all" is reserved by the Top Tracks shortcode.
            if ($station['shortcode'] === 'all') continue;
            $out[$station['shortcode']] = $station['name'] . ' (' . $station['shortcode'] . ')';
        }
        return $out;
    }

    public static function periods() {
        return ['24h'=>'Last 24 hours','7d'=>'Last 7 days','30d'=>'Last 30 days','90d'=>'Last 90 days','365d'=>'Last year','all'=>'All time'];
    }

    public static function settings($raw) {
        $raw = is_object($raw) ? get_object_vars($raw) : (is_array($raw) ? $raw : []);
        $value = static fn($key,$default) => isset($raw[$key]) && is_scalar($raw[$key]) ? (string)$raw[$key] : $default;
        $component = $value('component','azura_player');
        if (!isset(self::components()[$component])) $component = 'azura_player';
        $station = sanitize_title($value('station',''));
        if ($station === 'all' && $component !== 'azura_top_tracks') $station = '';
        $limit = $value('limit','10');
        $attrs = ['station'=>$station,'limit'=>is_numeric($limit) ? max(1,min(50,(int)$limit)) : 10];
        if ($component === 'azura_history') $attrs['native'] = true;
        if ($component === 'azura_player') {
            $attrs['sticky'] = $value('sticky','no') === 'yes' ? 'yes' : 'no';
            $attrs['show_likes'] = $value('show_likes','yes') === 'no' ? 'no' : 'yes';
        }
        if ($component === 'azura_top_tracks') {
            $attrs['period'] = AZNS_Likes::period($value('period','7d'));
            foreach (['show_art','show_votes','show_filters'] as $key) $attrs[$key] = $value($key,'yes') === 'no' ? 'no' : 'yes';
        }
        return [$component,$attrs];
    }

    public function render($raw, $editor = false) {
        [$component,$attrs] = self::settings($raw);
        if ($editor) {
            // AJAX editor previews do not start extra live feeds, audio, or fixed overlays.
            return '<div class="azns-builder-preview"><strong>' . esc_html('AzuraCast ' . self::components()[$component]) . '</strong><p>'
                . esc_html($this->stations()[$attrs['station']] ?? $attrs['station'])
                . ' · Preview on the published page.</p></div>';
        }
        return $this->shortcodes->render($attrs,'',$component);
    }

    public function elementor($manager) {
        if (!class_exists('Elementor\\Widget_Base') || !is_callable([$manager,'register'])) return;
        require_once AZNS_DIR . 'includes/builders/class-azns-elementor.php';
        $manager->register(new AZNS_Elementor_Widget());
    }

    public function divi($tree) {
        if (!interface_exists('ET\\Builder\\Framework\\DependencyManagement\\Interfaces\\DependencyInterface')
            || !is_callable([$tree,'add_dependency'])) return;
        require_once AZNS_DIR . 'includes/builders/divi/class-azns-divi.php';
        $tree->add_dependency(new AZNS_Divi_Module());
    }

    public function divi_assets() {
        if (!function_exists('et_core_is_fb_enabled') || !function_exists('et_builder_d5_enabled')
            || !et_core_is_fb_enabled() || !et_builder_d5_enabled()
            || !class_exists('ET\\Builder\\VisualBuilder\\Assets\\PackageBuildManager')) return;
        \ET\Builder\VisualBuilder\Assets\PackageBuildManager::register_package_build([
            'name'=>'azns-divi-radio','version'=>AZNS_VER,
            'script'=>[
                'src'=>AZNS_URL . 'assets/js/divi.js',
                'deps'=>['react','divi-module-library','wp-hooks','divi-rest'],
                'enqueue_top_window'=>false,'enqueue_app_window'=>true,
            ],
        ]);
    }

    public static function divi_settings($attrs) {
        $raw = [];
        foreach (['component','station','limit','sticky','show_likes','period','show_art','show_votes','show_filters'] as $key) {
            $value = $attrs[$key]['innerContent']['desktop']['value'] ?? null;
            if (is_scalar($value)) $raw[$key] = $value;
        }
        return $raw;
    }

    public function beaver() {
        if (!class_exists('FLBuilder') || !class_exists('FLBuilderModule') || !is_callable(['FLBuilder','register_module'])) return;
        require_once AZNS_DIR . 'includes/builders/azns-radio/class-azns-beaver.php';
        $select = static fn($label,$options,$default) => ['type'=>'select','label'=>$label,'options'=>$options,'default'=>$default];
        $yes_no = ['yes'=>'Yes','no'=>'No'];
        $fields = [
            'component'=>$select('Component', self::components(),'azura_player') + ['toggle'=>[
                'azura_player'=>['fields'=>['sticky','show_likes']],
                'azura_history'=>['fields'=>['limit']],
                'azura_top_tracks'=>['fields'=>['limit','period','show_art','show_votes','show_filters']],
            ]],
            'station'=>$select('Station',$this->stations(),''),
            'limit'=>['type'=>'unit','label'=>'Maximum entries (1–50)','default'=>'10'],
            'sticky'=>$select('Sticky on scroll',$yes_no,'no'),
            'show_likes'=>$select('Show heart if voting enabled',$yes_no,'yes'),
            'period'=>$select('Chart period',self::periods(),'7d'),
            'show_art'=>$select('Show artwork',$yes_no,'yes'),
            'show_votes'=>$select('Show vote counts',$yes_no,'yes'),
            'show_filters'=>$select('Show period filter',$yes_no,'yes'),
        ];
        FLBuilder::register_module('AZNS_Beaver_Module', ['general'=>['title'=>'AzuraCast','sections'=>['radio'=>['title'=>'Radio component','fields'=>$fields]]]]);
    }
}

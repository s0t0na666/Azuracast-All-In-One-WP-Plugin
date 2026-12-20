<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }
if ( ! class_exists( 'Elementor\\Widget_Base' ) ) { exit; }

final class AZNS_Elementor_Widget extends \Elementor\Widget_Base {
    public function get_name(): string { return 'azns-radio-component'; }
    public function get_title(): string { return 'AzuraCast Radio'; }
    public function get_icon(): string { return 'eicon-headphones'; }
    public function get_categories(): array { return ['general']; }
    public function get_keywords(): array { return ['azuracast','radio','stream','charts','player']; }
    protected function is_dynamic_content(): bool { return true; }

    protected function register_controls(): void {
        $builder = AZNS_Builders::get();
        $this->start_controls_section('azns_content',['label'=>'AzuraCast','tab'=>\Elementor\Controls_Manager::TAB_CONTENT]);
        $this->add_control('component',['label'=>'Component','type'=>\Elementor\Controls_Manager::SELECT,'options'=>AZNS_Builders::components(),'default'=>'azura_player']);
        $this->add_control('station',['label'=>'Station','type'=>\Elementor\Controls_Manager::SELECT,'options'=>$builder->stations(),'default'=>'']);
        $this->add_control('limit',['label'=>'Maximum entries','type'=>\Elementor\Controls_Manager::NUMBER,'min'=>1,'max'=>50,'default'=>10,'condition'=>['component'=>['azura_history','azura_top_tracks']]]);
        $this->add_control('period',['label'=>'Chart period','type'=>\Elementor\Controls_Manager::SELECT,'options'=>AZNS_Builders::periods(),'default'=>'7d','condition'=>['component'=>'azura_top_tracks']]);
        foreach (['sticky'=>'Sticky on scroll','show_likes'=>'Show heart if voting enabled','show_art'=>'Show artwork','show_votes'=>'Show vote counts','show_filters'=>'Show period filter'] as $key=>$label) {
            $this->add_control($key,['label'=>$label,'type'=>\Elementor\Controls_Manager::SELECT,'options'=>['yes'=>'Yes','no'=>'No'],'default'=>$key==='sticky'?'no':'yes','condition'=>['component'=>in_array($key,['sticky','show_likes'],true)?'azura_player':'azura_top_tracks']]);
        }
        $this->end_controls_section();
    }

    protected function render(): void {
        $editor = isset(\Elementor\Plugin::$instance->editor) && \Elementor\Plugin::$instance->editor->is_edit_mode();
        // Shared shortcode renderer emits escaped, complete component markup.
        echo AZNS_Builders::get()->render($this->get_settings_for_display(),$editor); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
    }
}

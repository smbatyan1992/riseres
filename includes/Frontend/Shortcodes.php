<?php
/**
 * File: includes/Frontend/Shortcodes.php
 * Namespace: RiseReserve\Frontend
 *
 * Shortcodes:
 *  - [rr_search results_page="/booking"]
 *  - [rr_results]
 */
namespace RiseReserve\Frontend;

if (!defined('ABSPATH')) exit;

class Shortcodes {

    public function hooks() : void {
        add_shortcode('rr_search',  [$this, 'sc_search']);
        add_shortcode('rr_results', [$this, 'sc_results']);
        add_action('wp_enqueue_scripts', [$this, 'assets']);
    }

    public function assets(): void {
        wp_register_style('risereserve-frontend',
            plugins_url('../../assets/css/frontend.css', __FILE__), [], '1.1');
        wp_register_script('risereserve-frontend',
            plugins_url('../../assets/js/frontend-app.js', __FILE__), ['jquery'], '1.2', true);

        wp_localize_script('risereserve-frontend', 'RR_CFG', [
            'rest_root'         => esc_url_raw( rest_url() ),
            'rest_slots'        => esc_url_raw( get_rest_url(null,'risereserve/v1/slots') ),
            'rest_availability' => esc_url_raw( get_rest_url(null,'risereserve/v1/availability') ),
            'rest_booking'      => esc_url_raw( get_rest_url(null,'risereserve/v1/booking') ),
            'rest_cart_add'     => esc_url_raw( rest_url('risereserve/v1/cart/add') ),
            'nonce'             => wp_create_nonce('wp_rest'),
            'currency'          => '€',
            'i18n'              => [
                'no_slots' => __('No available slots.','risereserve'),
                'book'     => __('Book','risereserve'),
            ],
        ]);
    }

    /** [rr_search] — compact bar */
    public function sc_search($atts) : string {
        wp_enqueue_style('risereserve-frontend');
        wp_enqueue_script('risereserve-frontend');

        $a = shortcode_atts([
            'results_page' => '/booking',
            'min_people'   => 1,
            'max_people'   => 30,
            'min_hours'    => 1,
            'max_hours'    => 6,
        ], $atts, 'rr_search');

        ob_start(); ?>
        <div class="rr-searchbar" data-results="<?php echo esc_attr($a['results_page']); ?>">
            <div class="rr-row">
                <div class="rr-field">
                    <label><?php esc_html_e('Date','risereserve'); ?></label>
                    <input type="date" id="rr_s_date">
                </div>
                <div class="rr-field">
                    <label><?php esc_html_e('People','risereserve'); ?></label>
                    <input type="number" id="rr_s_people" min="<?php echo (int)$a['min_people']; ?>" max="<?php echo (int)$a['max_people']; ?>" value="8">
                </div>
                <div class="rr-field">
                    <label><?php esc_html_e('Hours','risereserve'); ?></label>
                    <input type="number" id="rr_s_hours" min="<?php echo (int)$a['min_hours']; ?>" max="<?php echo (int)$a['max_hours']; ?>" value="2">
                </div>
                <div class="rr-field">
                    <button type="button" id="rr_s_submit" class="rr-btn"><?php esc_html_e('Check availability','risereserve'); ?></button>
                </div>
            </div>
        </div>
        <?php
        return ob_get_clean();
    }

    /** [rr_results] — page with cards + slots container */
    public function sc_results() : string {
        wp_enqueue_style('risereserve-frontend');
        wp_enqueue_script('risereserve-frontend');

        ob_start(); ?>
        <div class="rr-results">
            <div class="rr-results-head">
                <div class="rr-head-filters">
                    <input type="date"   id="rr_r_date">
                    <input type="number" id="rr_r_people" min="1" step="1">
                    <input type="number" id="rr_r_hours"  min="1" step="1">
                    <button type="button" id="rr_r_reload" class="rr-btn"><?php esc_html_e('Refresh','risereserve'); ?></button>
                </div>
                <div class="rr-head-summary" id="rr_r_summary"></div>
            </div>

            <div id="rr_r_list"  class="rr-halls"></div>
            <div id="rr_r_empty" class="rr-empty" style="display:none">
                <?php esc_html_e('No available slots.','risereserve'); ?>
            </div>
        </div>
        <?php
        return ob_get_clean();
    }
}
<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Plugin Name:       RiseReserve — Custom Booking Engine
 * Description:       Лёгкий движок бронирований залов/комнат. Готов к гибриду с WooCommerce. Без платных зависимостей.
 * Version:           0.3.62
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            Narek + ChatGPT
 * Text Domain:       risereserve
 * Domain Path:       /languages
 */

// -----------------------------------------------------------------------------
// Константы
// -----------------------------------------------------------------------------
if ( ! defined( 'RISERESERVE_VER' ) )  define( 'RISERESERVE_VER', '0.3.62' );
if ( ! defined( 'RISERESERVE_FILE' ) ) define( 'RISERESERVE_FILE', __FILE__ );
if ( ! defined( 'RISERESERVE_DIR' ) )  define( 'RISERESERVE_DIR', plugin_dir_path( __FILE__ ) );
if ( ! defined( 'RISERESERVE_URL' ) )  define( 'RISERESERVE_URL', plugin_dir_url( __FILE__ ) );

// -----------------------------------------------------------------------------
// Автозагрузчик (загружает классы из includes/*)
// -----------------------------------------------------------------------------
spl_autoload_register( function( $class ){
    if ( strpos( $class, 'RiseReserve\\' ) !== 0 ) return;
    $rel  = str_replace( [ 'RiseReserve\\', '\\' ], [ 'includes/', '/' ], $class ) . '.php';
    $file = RISERESERVE_DIR . $rel;
    if ( file_exists( $file ) ) require_once $file;
});

// Жёсткий логгер даже при WP_DEBUG=false
if (!function_exists('rr_log')) {
    function rr_log($msg){
        try {
            $f = WP_CONTENT_DIR . '/rr_debug.log';
            $line = '['.gmdate('Y-m-d H:i:s').'] [RR] ' . (is_string($msg) ? $msg : json_encode($msg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . PHP_EOL;
            @file_put_contents($f, $line, FILE_APPEND);
        } catch (\Throwable $e) {}
    }
}

// -----------------------------------------------------------------------------
// Активация / деактивация
// -----------------------------------------------------------------------------
register_activation_hook( __FILE__, function(){
    $file = RISERESERVE_DIR . 'includes/Install/Activator.php';
    if ( file_exists( $file ) ) {
        require_once $file;
        if ( class_exists( 'RiseReserve\\Install\\Activator' ) ) {
            RiseReserve\Install\Activator::install();
        }
    }
});
register_deactivation_hook( __FILE__, function(){
    $file = RISERESERVE_DIR . 'includes/Install/Deactivator.php';
    if ( file_exists( $file ) ) {
        require_once $file;
        if ( class_exists( 'RiseReserve\\Install\\Deactivator' ) ) {
            RiseReserve\Install\Deactivator::deactivate();
        }
    }
});

// -----------------------------------------------------------------------------
// Bootstrap
// -----------------------------------------------------------------------------
add_action( 'plugins_loaded', function(){
    // i18n
    load_plugin_textdomain( 'risereserve', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );

    // Явно подключим критичные классы (на случай если автозагрузка не сработает)
    $maybe = [
        RISERESERVE_DIR . 'includes/Domain/Availability.php',
        RISERESERVE_DIR . 'includes/REST/Routes.php',
    ];
    foreach ($maybe as $mf) { if (file_exists($mf)) require_once $mf; }

    // Админка
    if ( is_admin() ) {
        if ( class_exists( 'RiseReserve\\Admin\\Menu' ) )       ( new RiseReserve\Admin\Menu() )->hooks();
        if ( class_exists( 'RiseReserve\\Admin\\Settings' ) )   ( new RiseReserve\Admin\Settings() )->hooks();
        if ( class_exists( 'RiseReserve\\Admin\\HallsCPT' ) )   ( new RiseReserve\Admin\HallsCPT() )->hooks();
        if ( class_exists( 'RiseReserve\\Admin\\HallsSync' ) )  ( new RiseReserve\Admin\HallsSync() )->hooks();
        if ( class_exists( 'RiseReserve\\Admin\\BookingsCPT' ) )( new RiseReserve\Admin\BookingsCPT() )->hooks();
    }

    // REST-маршруты
    if ( class_exists( 'RiseReserve\\REST\\Routes' ) ) {
        ( new RiseReserve\REST\Routes() )->hooks();
    } else {
        rr_log('Routes class not found; REST endpoints will not be available');
    }

    // Shortcodes / Frontend bootstrapper (ниже)
    if ( class_exists( 'RiseReserve\\Frontend\\Shortcodes' ) )  ( new RiseReserve\Frontend\Shortcodes() )->hooks();

    // Woo интеграция
    if ( class_exists( 'RiseReserve\\Integrations\\Woo' ) ) ( new RiseReserve\Integrations\Woo() )->hooks();
});

// -----------------------------------------------------------------------------
// Шорткод + ассеты
// -----------------------------------------------------------------------------
add_shortcode( 'rise_reserve', function( $atts ){
    $atts = shortcode_atts( [ 'class' => 'rr-app' ], $atts, 'rise_reserve' );

    // enqueue assets
    wp_enqueue_style( 'risereserve-frontend', RISERESERVE_URL.'assets/css/frontend.css', [], RISERESERVE_VER );

    wp_enqueue_script( 'risereserve-frontend', RISERESERVE_URL.'assets/js/frontend-app.js', [ 'jquery' ], RISERESERVE_VER, true );

    // Локализация REST-адресов — всегда рабочие (субпапки, plain permalinks и т.д.)
    // wp_localize_script( 'risereserve-frontend', 'RR_CFG', [
    //     'rest_root'         => esc_url_raw( rest_url() ),
    //     'rest_slots'        => esc_url_raw( rest_url('risereserve/v1/slots') ),
    //     'rest_availability' => esc_url_raw( rest_url('risereserve/v1/availability') ),
    //     'rest_cart_add'     => esc_url_raw( rest_url('risereserve/v1/cart/add') ),
    // ]);

    // Разметка, совместимая с frontend-app.js (ids: rr_r_*)
    ob_start(); ?>
    <div id="rr-app" class="<?php echo esc_attr($atts['class']); ?>">
        <div class="rr-searchbar">
            <div class="rr-row">
                <label>Дата:
                    <input type="date" id="rr_r_date" required>
                </label>
                <label>Гостей:
                    <input type="number" id="rr_r_people" min="1" value="2" required>
                </label>
                <label>Часы:
                    <select id="rr_r_hours">
                        <option value="1">1 час</option>
                        <option value="2" selected>2 часа</option>
                        <option value="3">3 часа</option>
                    </select>
                </label>
                <button type="button" id="rr_r_reload">Показать слоты</button>
            </div>
            <div id="rr_r_summary" class="rr-summary"></div>
        </div>

        <div id="rr_r_list" class="rr-list"></div>
        <div id="rr_r_empty" class="rr-empty" style="display:none;">Нет свободных слотов</div>
    </div>
    <?php
    return ob_get_clean();
});

// === Hall mapping metabox: Bookings table hall_id ===
add_action('add_meta_boxes', function(){
    add_meta_box('rr_hall_ids', __('Bookings Table Mapping','risereserve'), function($post){
        if ($post->post_type !== 'rr_hall') return;
        $v = (int) get_post_meta($post->ID, '_rr_table_hall_id', true);
        wp_nonce_field('rr_hall_ids', 'rr_hall_ids_n');
        echo '<p><label for="rr_table_hall_id">'.esc_html__('Table hall_id','risereserve').'</label></p>';
        echo '<input type="number" min="1" style="width:100%;" id="rr_table_hall_id" name="rr_table_hall_id" value="'.esc_attr($v).'">';
        echo '<p class="description">'.esc_html__('Set the numeric hall_id used in your SQL bookings table (e.g., 3).','risereserve').'</p>';
    }, 'rr_hall', 'side', 'default');
});

add_action('save_post_rr_hall', function($post_id){
    if (!isset($_POST['rr_hall_ids_n']) || !wp_verify_nonce($_POST['rr_hall_ids_n'], 'rr_hall_ids')) return;
    if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) return;
    if (!current_user_can('edit_post', $post_id)) return;

    $v = isset($_POST['rr_table_hall_id']) ? (int)$_POST['rr_table_hall_id'] : 0;
    if ($v > 0){
        update_post_meta($post_id, '_rr_table_hall_id',  $v);
        update_post_meta($post_id, '_rr_legacy_hall_id', $v); // alias for compatibility
    } else {
        delete_post_meta($post_id, '_rr_table_hall_id');
        delete_post_meta($post_id, '_rr_legacy_hall_id');
    }
});

// Use _rr_price as the cart line price
add_action('woocommerce_before_calculate_totals', function($cart){
    if (is_admin() && !defined('DOING_AJAX')) return;
    foreach ($cart->get_cart() as $item) {
        if (!empty($item['_rr_price'])) {
            $item['data']->set_price( (float)$item['_rr_price'] );
        }
    }
}, 20);

// Show booking details under the line item
add_filter('woocommerce_get_item_data', function($data, $cart_item){
    foreach (['_rr_title'=>'Details'] as $k=>$label) {
        if (!empty($cart_item[$k])) {
            $data[] = ['name'=>$label, 'value'=>wp_kses_post($cart_item[$k])];
        }
    }
    return $data;
}, 10, 2);


<?php
/**
 * File: includes/Admin/Menu.php
 * Namespace: RiseReserve\Admin
 *
 * Создаёт основное меню плагина "RiseReserve" + подпункты.
 * Делает видимым "Halls" внутри меню плагина (ссылка на список CPT rr_hall).
 */

namespace RiseReserve\Admin;

if ( ! defined('ABSPATH') ) exit;

class Menu {

    public function hooks(){
        add_action( 'admin_menu', [ $this, 'register_menu' ] );
    }

    /**
     * Регистрируем меню и подпункты.
     */
    public function register_menu(){
        // Кто видит меню — администраторы (можно ослабить до 'edit_posts', если надо дать доступ редакторам)
        $cap = 'manage_options';

        // Топ-меню (главная страница плагина)
        add_menu_page(
            __( 'RiseReserve', 'risereserve' ),   // page title
            __( 'RiseReserve', 'risereserve' ),   // menu title
            $cap,                                 // capability
            'risereserve',                        // menu slug
            [ $this, 'render_welcome' ],          // callback
            'dashicons-calendar-alt',             // icon
            26                                    // position
        );

        // --- Подпункты ---

        // 1) Halls (ведёт на стандартный список постов CPT rr_hall)
        // Используем "встроенную" страницу WP: edit.php?post_type=rr_hall
        add_submenu_page(
            'risereserve',                        // parent slug
            __( 'Halls', 'risereserve' ),         // page title
            __( 'Halls', 'risereserve' ),         // menu title
            'edit_posts',                         // capability (редакторам ок)
            'edit.php?post_type=rr_hall'          // menu slug -> встроенная страница
        );

        // 2) Add New Hall (быстрое добавление нового зала)
        add_submenu_page(
            'risereserve',
            __( 'Add New Hall', 'risereserve' ),
            __( 'Add New', 'risereserve' ),
            'edit_posts',
            'post-new.php?post_type=rr_hall'
        );

        // 3) Calendar (пока плейсхолдер — позже дадим UI/JS)
        add_submenu_page(
            'risereserve',
            __( 'Calendar', 'risereserve' ),
            __( 'Calendar', 'risereserve' ),
            $cap,
            'risereserve-calendar',
            [ $this, 'render_calendar' ]
        );

        // 4) Holidays (закрытые дни) — плейсхолдер
        add_submenu_page(
            'risereserve',
            __( 'Holidays', 'risereserve' ),
            __( 'Holidays', 'risereserve' ),
            $cap,
            'risereserve-holidays',
            [ $this, 'render_holidays' ]
        );

        // 5) Price Overrides (скидки/надбавки) — плейсхолдер
        add_submenu_page(
            'risereserve',
            __( 'Price Overrides', 'risereserve' ),
            __( 'Price Overrides', 'risereserve' ),
            $cap,
            'risereserve-overrides',
            [ $this, 'render_overrides' ]
        );

        // 6) Manual Blocks (ручные блокировки) — плейсхолдер
        add_submenu_page(
            'risereserve',
            __( 'Manual Blocks', 'risereserve' ),
            __( 'Manual Blocks', 'risereserve' ),
            $cap,
            'risereserve-blocks',
            [ $this, 'render_blocks' ]
        );

        // 7) Settings (общие настройки плагина) — плейсхолдер
        add_submenu_page(
            'risereserve',
            __( 'Settings', 'risereserve' ),
            __( 'Settings', 'risereserve' ),
            $cap,
            'risereserve-settings',
            [ $this, 'render_settings' ]
        );
    }

    // --- Renderers (пока простые заглушки) ---

    public function render_welcome(){
        echo '<div class="wrap"><h1>RiseReserve</h1>';
        echo '<p>' . esc_html__( 'Добро пожаловать! Выберите подпункт меню для работы.', 'risereserve' ) . '</p>';
        echo '<ul style="list-style:disc;padding-left:18px;">';
        echo '<li>' . esc_html__( 'Halls — управление залами (CPT rr_hall).', 'risereserve' ) . '</li>';
        echo '<li>' . esc_html__( 'Calendar — календарь бронирований (скоро).', 'risereserve' ) . '</li>';
        echo '<li>' . esc_html__( 'Holidays — закрытые дни (скоро).', 'risereserve' ) . '</li>';
        echo '<li>' . esc_html__( 'Price Overrides — индивидуальные цены по датам/часам (скоро).', 'risereserve' ) . '</li>';
        echo '<li>' . esc_html__( 'Manual Blocks — ручные блокировки/бронь по звонку (скоро).', 'risereserve' ) . '</li>';
        echo '<li>' . esc_html__( 'Settings — базовые настройки плагина (скоро).', 'risereserve' ) . '</li>';
        echo '</ul></div>';
    }

    public function render_calendar(){
        echo '<div class="wrap"><h1>' . esc_html__( 'Calendar', 'risereserve' ) . '</h1>';
        echo '<p>' . esc_html__( 'Здесь будет календарь бронирований (v1).', 'risereserve' ) . '</p></div>';
    }

    public function render_holidays(){
        echo '<div class="wrap"><h1>' . esc_html__( 'Holidays', 'risereserve' ) . '</h1>';
        echo '<p>' . esc_html__( 'Здесь будет CRUD для закрытых дней (v1).', 'risereserve' ) . '</p></div>';
    }

    public function render_overrides(){
        echo '<div class="wrap"><h1>' . esc_html__( 'Price Overrides', 'risereserve' ) . '</h1>';
        echo '<p>' . esc_html__( 'Здесь будет управление ценами/скидками по датам/часам (v1).', 'risereserve' ) . '</p></div>';
    }

    public function render_blocks(){
        echo '<div class="wrap"><h1>' . esc_html__( 'Manual Blocks', 'risereserve' ) . '</h1>';
        echo '<p>' . esc_html__( 'Здесь будет создание ручных блокировок (v1).', 'risereserve' ) . '</p></div>';
    }

    public function render_settings(){
        echo '<div class="wrap"><h1>' . esc_html__( 'Settings', 'risereserve' ) . '</h1>';
        echo '<form action="options.php" method="post">';
        settings_fields('risereserve_settings');
        do_settings_sections('risereserve_settings');
        submit_button();
        echo '</form></div>';
    }
}
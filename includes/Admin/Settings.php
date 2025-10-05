<?php
/**
 * File: includes/Admin/Settings.php
 * Namespace: RiseReserve\Admin
 */
namespace RiseReserve\Admin;

if (!defined('ABSPATH')) exit;

class Settings {
    const OPTION_CLEANING_MINUTES = 'risereserve_cleaning_minutes';
    const OPTION_SLOT_STEP_MIN    = 'risereserve_slot_step_minutes';
    const OPTION_HOLD_MIN = 'risereserve_hold_minutes';

    public function hooks(): void {
        add_action('admin_init', [$this, 'register']);
    }

    public function register(): void {
        // Options
        register_setting('risereserve_settings', self::OPTION_CLEANING_MINUTES, [
            'type' => 'integer', 'sanitize_callback' => 'absint', 'default' => 10
        ]);
        register_setting('risereserve_settings', self::OPTION_SLOT_STEP_MIN, [
            'type' => 'integer', 'sanitize_callback' => 'absint', 'default' => 30
        ]);
        register_setting('risereserve_settings', self::OPTION_HOLD_MIN, [
            'type'              => 'integer',
            'sanitize_callback' => 'absint',
            'default'           => 15,
            'show_in_rest'      => false,
        ]);

        // Section
        add_settings_section(
            'risereserve_general',
            __('General', 'risereserve'),
            '__return_false',
            'risereserve_settings'
        );

        // Cleaning minutes
        add_settings_field(
            self::OPTION_CLEANING_MINUTES,
            __('Cleaning time between bookings (minutes)', 'risereserve'),
            function () {
                $v = (int) get_option(self::OPTION_CLEANING_MINUTES, 10);
                echo '<input type="number" min="0" name="'.esc_attr(self::OPTION_CLEANING_MINUTES).'" value="'.esc_attr($v).'" class="small-text" /> ';
                echo '<span class="description">'.esc_html__('Default: 10. Next start = previous end + this gap.', 'risereserve').'</span>';
            },
            'risereserve_settings',
            'risereserve_general'
        );

        // Slot step
        add_settings_field(
            self::OPTION_SLOT_STEP_MIN,
            __('Slot step (minutes)', 'risereserve'),
            function(){
                $v = (int) get_option(self::OPTION_SLOT_STEP_MIN, 30);
                echo '<input type="number" min="5" step="5" name="'.esc_attr(self::OPTION_SLOT_STEP_MIN).'" value="'.esc_attr($v).'" class="small-text" /> ';
                echo '<span class="description">'.esc_html__('Default: 30. How often to propose starting times.', 'risereserve').'</span>';
            },
            'risereserve_settings',
            'risereserve_general'
        );

        add_settings_field(
            'risereserve_hold_minutes',
            __('Cart hold time (minutes)', 'risereserve'),
            function () {
                $v = (int) get_option('risereserve_hold_minutes', 15);
                echo '<input type="number" min="0" step="1" name="risereserve_hold_minutes" value="' . esc_attr($v) . '" class="small-text" />';
                echo ' <span class="description">' . esc_html__('How long to lock a slot after it is added to the cart. 0 = no hold.', 'risereserve') . '</span>';
            },
            'risereserve_settings',
            'risereserve_general'
        );
    }
}
<?php

/**
 * File: includes/Admin/HallsCPT.php
 * Namespace: RiseReserve\Admin
 *
 * CPT: rr_hall
 * Мета:
 * - _rr_capacity     (int)    — вместимость
 * - _rr_base_price   (float)  — базовая цена
 * - _rr_work_hours   (json)   — дефолтные часы для этого зала (перекрывает глобальные)
 * - _rr_active       (bool)   — активен ли зал
 * - _rr_day_hours    (json)   — пер-дневные часы/закрытия: { "YYYY-MM-DD": { closed:1, start:"HH:MM", end:"HH:MM" } }
 * - _rr_day_prices   (json)   — пер-дневные цены:       { "YYYY-MM-DD": { price_type:"fixed|percent", amount:float } }
 */

namespace RiseReserve\Admin;

if (! defined('ABSPATH')) exit;

class HallsCPT
{

    public function hooks()
    {
        add_action('init', [$this, 'register_cpt']);
        add_action('init', [$this, 'register_meta']);
        add_action('add_meta_boxes', [$this, 'add_boxes']);
        add_action('save_post_rr_hall', [$this, 'save_meta'], 10, 2);

        // Только на экране редактирования залов грузим календарь/скрипты
        add_action('admin_enqueue_scripts', [$this, 'enqueue_hall_assets']);

        // Колонки в списке
        add_filter('manage_rr_hall_posts_columns', [$this, 'cols']);
        add_action('manage_rr_hall_posts_custom_column', [$this, 'col_content'], 10, 2);
    }

    /** Регистрируем CPT rr_hall */
    public function register_cpt()
    {
        $labels = [
            'name'               => __('Halls', 'risereserve'),
            'singular_name'      => __('Hall', 'risereserve'),
            'add_new'            => __('Add Hall', 'risereserve'),
            'add_new_item'       => __('Add New Hall', 'risereserve'),
            'edit_item'          => __('Edit Hall', 'risereserve'),
            'new_item'           => __('New Hall', 'risereserve'),
            'view_item'          => __('View Hall', 'risereserve'),
            'search_items'       => __('Search Halls', 'risereserve'),
            'not_found'          => __('No halls found', 'risereserve'),
            'not_found_in_trash' => __('No halls found in Trash', 'risereserve'),
            'menu_name'          => __('Halls', 'risereserve'),
        ];

        $args = [
            'labels'             => $labels,
            'public'             => false,
            'show_ui'            => true,
            'show_in_menu'       => false, // показываем через наше меню
            'supports'           => ['title', 'thumbnail'],
            'capability_type'    => 'post',
            'map_meta_cap'       => true,
            'has_archive'        => false,
            'rewrite'            => false,
            'show_in_rest'       => false,
        ];

        register_post_type('rr_hall', $args);
    }

    /** Регистрируем все нужные мета */
    public function register_meta()
    {
        // База
        register_post_meta('rr_hall', '_rr_capacity', [
            'type'              => 'integer',
            'single'            => true,
            'default'           => 0,
            'show_in_rest'      => false,
            'sanitize_callback' => function ($v) {
                return max(0, intval($v));
            },
            'auth_callback'     => function () {
                return current_user_can('edit_posts');
            },
        ]);

        register_post_meta('rr_hall', '_rr_base_price', [
            'type'              => 'number',
            'single'            => true,
            'default'           => 0,
            'show_in_rest'      => false,
            'sanitize_callback' => function ($v) {
                return (float) $v;
            },
            'auth_callback'     => function () {
                return current_user_can('edit_posts');
            },
        ]);

        register_post_meta('rr_hall', '_rr_work_hours', [
            'type'              => 'string', // JSON
            'single'            => true,
            'default'           => '',
            'show_in_rest'      => false,
            'sanitize_callback' => function ($v) {
                $v = trim((string)$v);
                if ($v === '') return '';
                json_decode($v);
                return (json_last_error() === JSON_ERROR_NONE) ? $v : '';
            },
            'auth_callback'     => function () {
                return current_user_can('edit_posts');
            },
        ]);

        register_post_meta('rr_hall', '_rr_active', [
            'type'              => 'boolean',
            'single'            => true,
            'default'           => true,
            'show_in_rest'      => false,
            'sanitize_callback' => function ($v) {
                return (bool)$v;
            },
            'auth_callback'     => function () {
                return current_user_can('edit_posts');
            },
        ]);

        // Пер-дневные настройки
        register_post_meta('rr_hall', '_rr_day_hours', [
            'type'              => 'string', // JSON
            'single'            => true,
            'default'           => '',
            'show_in_rest'      => false,
            'sanitize_callback' => function ($v) {
                $v = trim((string)$v);
                if ($v === '') return '';
                json_decode($v);
                return (json_last_error() === JSON_ERROR_NONE) ? $v : '';
            },
            'auth_callback'     => function () {
                return current_user_can('edit_posts');
            },
        ]);

        register_post_meta('rr_hall', '_rr_day_prices', [
            'type'              => 'string', // JSON
            'single'            => true,
            'default'           => '',
            'show_in_rest'      => false,
            'sanitize_callback' => function ($v) {
                $v = trim((string)$v);
                if ($v === '') return '';
                json_decode($v);
                return (json_last_error() === JSON_ERROR_NONE) ? $v : '';
            },
            'auth_callback'     => function () {
                return current_user_can('edit_posts');
            },
        ]);
    }

    /** Метабоксы */
    public function add_boxes()
    {
        add_meta_box(
            'rr_hall_details',
            __('Hall Details', 'risereserve'),
            [$this, 'box_details'],
            'rr_hall',
            'normal',
            'high'
        );

        add_meta_box(
            'rr_hall_hours',
            __('Working Hours (per hall, optional JSON)', 'risereserve'),
            [$this, 'box_hours'],
            'rr_hall',
            'normal',
            'default'
        );

        add_meta_box(
            'rr_hall_status',
            __('Status', 'risereserve'),
            [$this, 'box_status'],
            'rr_hall',
            'side',
            'high'
        );

        // ✳️ Новый метабокс — календарь и настройки по датам
        add_meta_box(
            'rr_hall_schedule_pricing',
            __('Schedule & Pricing (per date)', 'risereserve'),
            [$this, 'box_schedule_pricing'],
            'rr_hall',
            'normal',
            'default'
        );
    }

    /** Детали */
    public function box_details($post)
    {
        $cap   = (int) get_post_meta($post->ID, '_rr_capacity', true);
        $price = get_post_meta($post->ID, '_rr_base_price', true);
        wp_nonce_field('rr_hall_save', 'rr_hall_nonce');
?>
        <table class="form-table">
            <tr>
                <th><label for="rr_capacity"><?php _e('Capacity', 'risereserve'); ?></label></th>
                <td><input type="number" min="0" step="1" id="rr_capacity" name="rr_capacity" value="<?php echo esc_attr($cap); ?>" class="small-text" /></td>
            </tr>
            <tr>
                <th><label for="rr_base_price"><?php _e('Base Price', 'risereserve'); ?></label></th>
                <td><input type="number" step="0.01" id="rr_base_price" name="rr_base_price" value="<?php echo esc_attr($price); ?>" class="regular-text" /></td>
            </tr>
        </table>
    <?php
    }

    /** Часы работы JSON (пер-зал) */
    public function box_hours($post)
    {
        $json = (string) get_post_meta($post->ID, '_rr_work_hours', true);
        if ($json === '') {
            $json = '{"mon":{"start":"12:00","end":"01:00"},"tue":{"start":"12:00","end":"01:00"},"wed":{"start":"12:00","end":"01:00"},"thu":{"start":"12:00","end":"01:00"},"fri":{"start":"12:00","end":"03:00"},"sat":{"start":"12:00","end":"03:00"},"sun":{"start":"12:00","end":"01:00"}}';
        }
    ?>
        <p class="description"><?php _e('Optional per-hall hours. Leave empty to use default plugin Settings. JSON format.', 'risereserve'); ?></p>
        <textarea name="rr_work_hours" id="rr_work_hours" class="large-text code" rows="6"><?php echo esc_textarea($json); ?></textarea>
        <p class="description"><?php _e('Cross-midnight supported (e.g. 12:00 → 01:00).', 'risereserve'); ?></p>
    <?php
    }

    /** Вкл/выкл зал */
    public function box_status($post)
    {
        $active = (bool) get_post_meta($post->ID, '_rr_active', true);
    ?>
        <label>
            <input type="checkbox" name="rr_active" value="1" <?php checked($active, true); ?> />
            <?php _e('Active hall (available for booking)', 'risereserve'); ?>
        </label>
    <?php
    }

    /** Новый метабокс: календарь + настройки по дате */
    public function box_schedule_pricing($post)
    {
        $day_hours  = (string) get_post_meta($post->ID, '_rr_day_hours', true);
        $day_prices = (string) get_post_meta($post->ID, '_rr_day_prices', true);
        wp_nonce_field('rr_hall_save', 'rr_hall_nonce');

    ?>
        <style>
            .rr-grid {
                display: grid;
                grid-template-columns: 1fr 1fr;
                gap: 16px;
            }

            .rr-field {
                margin-bottom: 8px;
            }

            .rr-list {
                max-height: 220px;
                overflow: auto;
                border: 1px solid #ddd;
                padding: 8px;
                background: #fff;
            }

            .rr-list-item {
                display: flex;
                justify-content: space-between;
                align-items: center;
                padding: 6px 0;
                border-bottom: 1px solid #eee;
            }

            .rr-badge {
                padding: 2px 6px;
                border-radius: 4px;
                font-size: 11px;
                background: #f0f0f0;
            }

            .rr-actions button {
                margin-left: 6px;
            }
        </style>

        <div class="rr-grid">
            <div>
                <p class="description"><strong><?php _e('Calendar', 'risereserve'); ?></strong></p>
                <div id="rr-datepicker"></div>
                <p class="description"><?php _e('Click a date to edit its schedule and pricing.', 'risereserve'); ?></p>
            </div>
            <div>
                <p class="description"><strong><?php _e('Selected date settings', 'risereserve'); ?></strong></p>

                <div class="rr-field">
                    <p style="margin-top:8px">
                        <label>
                            <input type="checkbox" id="rr_block_day" />
                            <?php _e('Block the whole day (no bookings)', 'risereserve'); ?>
                        </label>
                    </p>
                    <label><strong><?php _e('Price override (whole day, optional)', 'risereserve'); ?></strong></label><br />
                    <select id="rr_price_type" name="rr_price_type">
                        <option value=""><?php _e('None', 'risereserve'); ?></option>
                        <option value="fixed"><?php _e('Fixed hourly price', 'risereserve'); ?></option>
                        <option value="percent"><?php _e('Percent vs base', 'risereserve'); ?></option>
                    </select>
                    <input type="number" step="0.01" id="rr_price_amount" name="rr_price_amount" class="small-text" placeholder="0.00" />
                </div>

                <div class="rr-field" style="border:1px solid #e5e5e5; padding:10px; border-radius:6px;">
                    <p><strong><?php _e('Advanced: price rules for time ranges (this date)', 'risereserve'); ?></strong></p>
                    <div style="display:flex; gap:6px; align-items:center; flex-wrap:wrap;">
                        <label>
                            <input type="checkbox" id="rr_rule_block" />
                            <?php _e('Block this time range', 'risereserve'); ?>
                        </label>
                        <label><?php _e('From', 'risereserve'); ?> <input type="time" id="rr_rule_from" /></label>
                        <label><?php _e('To', 'risereserve'); ?> <input type="time" id="rr_rule_to" /></label>
                        <label>
                            <select id="rr_rule_type">
                                <option value="fixed"><?php _e('Fixed', 'risereserve'); ?></option>
                                <option value="percent"><?php _e('Percent', 'risereserve'); ?></option>
                            </select>
                        </label>
                        <label><?php _e('Amount', 'risereserve'); ?> <input type="number" step="0.01" id="rr_rule_amount" class="small-text" placeholder="0.00" /></label>
                        <button type="button" class="button" id="rr_add_rule"><?php _e('Add rule', 'risereserve'); ?></button>
                    </div>
                    <div id="rr_rules_list" class="rr-list" style="margin-top:8px;"></div>
                    <p class="description"><?php _e('If rules are added for this date, they will override the day-wide price for slots whose midpoint falls within a rule range.', 'risereserve'); ?></p>
                </div>


                <div class="rr-field">
                    <button type="button" class="button button-primary" id="rr_save_date"><?php _e('Save date settings', 'risereserve'); ?></button>
                    <button type="button" class="button" id="rr_remove_date"><?php _e('Clear / remove for this date', 'risereserve'); ?></button>
                </div>

                <hr />

                <p><strong><?php _e('Modified dates', 'risereserve'); ?>:</strong></p>
                <div id="rr_modified_list" class="rr-list"></div>
            </div>
        </div>

        <!-- скрытые поля для JSON -->
        <input type="hidden" name="rr_day_hours_json" id="rr_day_hours_json" value="<?php echo esc_attr($day_hours); ?>" />
        <input type="hidden" name="rr_day_prices_json" id="rr_day_prices_json" value="<?php echo esc_attr($day_prices); ?>" />

        <script>
            window.RR_HALL_DAYDATA = {
                hours: <?php echo $day_hours ? $day_hours : '{}' ?>,
                prices: <?php echo $day_prices ? $day_prices : '{}' ?>
            };
        </script>
<?php
    }

    /** Сохранение мета */
    public function save_meta($post_id, $post)
    {
        if (! isset($_POST['rr_hall_nonce']) || ! wp_verify_nonce($_POST['rr_hall_nonce'], 'rr_hall_save')) return;
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) return;
        if (! current_user_can('edit_post', $post_id)) return;

        // ---- Простой блок полей
        if (isset($_POST['rr_capacity'])) {
            update_post_meta($post_id, '_rr_capacity', max(0, intval($_POST['rr_capacity'])));
        }
        if (isset($_POST['rr_base_price'])) {
            update_post_meta($post_id, '_rr_base_price', (float) $_POST['rr_base_price']);
        }
        // Working hours JSON (per hall)
        // Working hours JSON (per hall) — САМОСТОЯТЕЛЬНАЯ, НАДЁЖНАЯ САНИТИЗАЦИЯ
        if (array_key_exists('rr_work_hours', $_POST)) {
            // Вытаскиваем сырое из формы и снимаем слэши от WP
            $raw = wp_unslash((string) $_POST['rr_work_hours']);
            $raw = trim($raw);

            if ($raw === '') {
                // Пусто — стираем мету
                update_post_meta($post_id, '_rr_work_hours', '');
            } else {
                // Нормализуем переносы строк (на всякий)
                $norm = preg_replace("/\r\n|\r|\n/", "\n", $raw);
                $arr  = json_decode($norm, true);

                if (json_last_error() === JSON_ERROR_NONE && is_array($arr)) {
                    // (опционально) Мягкая проверка ключей mon..sun
                    $ok = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];
                    $valid = true;
                    foreach ($arr as $k => $_) {
                        if (! in_array($k, $ok, true)) {
                            $valid = false;
                            break;
                        }
                    }
                    // Сохраняем НОРМАЛИЗОВАННЫЙ JSON (без «умных» кавычек)
                    update_post_meta($post_id, '_rr_work_hours', wp_slash(wp_json_encode($arr)));
                } else {
                    // Невалидный JSON — не перетираем старое, но залогируем
                    if (defined('WP_DEBUG') && WP_DEBUG) {
                        error_log('[RR save_meta] rr_work_hours invalid JSON: ' . json_last_error_msg());
                    }
                    // Можно сохранить «как есть» в отдельный ключ для диагностики:
                    // update_post_meta( $post_id, '_rr_work_hours_raw_invalid', $raw );
                }
            }
        }


        update_post_meta($post_id, '_rr_active', isset($_POST['rr_active']) ? 1 : 0);

        // ---- Хелперы
        $decode_json = function ($raw) {
            // WP экранирует POST — сперва распакуем
            $raw = is_string($raw) ? wp_unslash($raw) : '';
            $raw = trim($raw);
            if ($raw === '') return [];
            $arr = json_decode($raw, true);
            return (json_last_error() === JSON_ERROR_NONE && is_array($arr)) ? $arr : [];
        };

        // очистка "по одной дате"
        $clean_one_hours = function ($date, $h) {
            $date = preg_replace('~[^0-9\-]~', '', (string)$date);
            if (! preg_match('~^\d{4}-\d{2}-\d{2}$~', $date)) return null;
            if (! is_array($h)) return null;
            $row = [];
            if (! empty($h['closed'])) $row['closed'] = 1;
            if (! empty($h['start']))  $row['start']  = substr((string)$h['start'], 0, 5);
            if (! empty($h['end']))    $row['end']    = substr((string)$h['end'],   0, 5);
            return $row ?: null;
        };
        $clean_one_prices = function($date, $p){
    $date = preg_replace('~[^0-9\-]~','', (string)$date);
    if (!preg_match('~^\d{4}-\d{2}-\d{2}$~', $date)) return null;

    // If it's already an object with day + rules, normalize and return.
    if (is_array($p) && isset($p['price_type']) || isset($p['rules']) || isset($p['block_day'])) {
        $out = [];
        if (!empty($p['price_type']) && in_array($p['price_type'], ['fixed','percent'], true)) {
            $out['price_type'] = (string)$p['price_type'];
            $out['amount']     = isset($p['amount']) ? (float)$p['amount'] : 0.0;
        }
        if (!empty($p['block_day'])) $out['block_day'] = 1;

        $rules = [];
        if (!empty($p['rules']) && is_array($p['rules'])) {
            foreach ($p['rules'] as $r) {
                if (!is_array($r)) continue;
                $from = isset($r['from']) ? substr((string)$r['from'], 0, 5) : '';
                $to   = isset($r['to'])   ? substr((string)$r['to'],   0, 5) : '';
                if (!$from || !$to) continue;
                $row = ['from'=>$from,'to'=>$to];
                if (!empty($r['type']) && in_array($r['type'], ['fixed','percent'], true)) {
                    $row['type']   = (string)$r['type'];
                    $row['amount'] = isset($r['amount']) ? (float)$r['amount'] : 0.0;
                }
                if (!empty($r['block'])) $row['block'] = 1;
                $rules[] = $row;
            }
        }
        if ($rules) $out['rules'] = $rules;

        return $out ?: null;
    }

    // Pure rules array (legacy)
    if (is_array($p) && array_key_exists(0, $p)) {
        $rules = [];
        foreach ($p as $r) {
            if (!is_array($r)) continue;
            $from = isset($r['from']) ? substr((string)$r['from'], 0, 5) : '';
            $to   = isset($r['to'])   ? substr((string)$r['to'],   0, 5) : '';
            if (!$from || !$to) continue;
            $row = ['from'=>$from,'to'=>$to];
            if (!empty($r['type']) && in_array($r['type'], ['fixed','percent'], true)) {
                $row['type']   = (string)$r['type'];
                $row['amount'] = isset($r['amount']) ? (float)$r['amount'] : 0.0;
            }
            if (!empty($r['block'])) $row['block'] = 1;
            $rules[] = $row;
        }
        return $rules ?: null;
    }

    // Pure day object (legacy)
    if (is_array($p)) {
        $out = [];
        if (!empty($p['price_type']) && in_array($p['price_type'], ['fixed','percent'], true)) {
            $out['price_type'] = (string)$p['price_type'];
            $out['amount']     = isset($p['amount']) ? (float)$p['amount'] : 0.0;
        }
        if (!empty($p['block_day'])) $out['block_day'] = 1;
        return $out ?: null;
    }

    return null;
};



        // merge «по датам» + поддержка удаления (tombstone)
        $per_date_merge = function (array $existing, $posted, callable $clean_one) {
            if (! is_array($posted)) $posted = [];
            $merged = is_array($existing) ? $existing : [];
            foreach ($posted as $date => $value) {
                // tombstone: null | '' | [] => удалить дату
                if ($value === null || $value === '' || (is_array($value) && empty($value))) {
                    unset($merged[$date]);
                    continue;
                }
                $clean = $clean_one($date, $value);
                if ($clean === null) unset($merged[$date]);
                else $merged[$date] = $clean;
            }
            ksort($merged);
            return $merged;
        };

        // ---- Текущее состояние
        $existing_hours  = $decode_json(get_post_meta($post_id, '_rr_day_hours',  true));
        $existing_prices = $decode_json(get_post_meta($post_id, '_rr_day_prices', true));

        // ---- Прилёт из формы (скрытые поля)
        $posted_hours_map  = $decode_json($_POST['rr_day_hours_json']  ?? '');
        $posted_prices_map = $decode_json($_POST['rr_day_prices_json'] ?? '');

        // ---- Fallback (если JS не отработал) — соберём ОДНУ дату из UI (только дневная цена)
        if (empty($posted_hours_map) && empty($posted_prices_map)) {
            $dt = sanitize_text_field((string)($_POST['rr_selected_date'] ?? ''));
            if ($dt && preg_match('~^\d{4}-\d{2}-\d{2}$~', $dt)) {
                $oneH = [];
                $closed = ! empty($_POST['rr_closed']) ? 1 : 0;
                $start  = trim((string)($_POST['rr_open_time']  ?? ''));
                $end    = trim((string)($_POST['rr_close_time'] ?? ''));
                if ($closed || $start !== '' || $end !== '') {
                    $oneH[$dt] = ['closed' => $closed];
                    if ($start !== '') $oneH[$dt]['start'] = substr($start, 0, 5);
                    if ($end   !== '') $oneH[$dt]['end']   = substr($end,   0, 5);
                }
                $posted_hours_map = $oneH;

                $oneP = [];
                $pt  = sanitize_text_field((string)($_POST['rr_price_type'] ?? ''));
                $amt = (float)($_POST['rr_price_amount'] ?? 0);
                if ($pt === 'fixed' || $pt === 'percent') {
                    $oneP[$dt] = ['price_type' => $pt, 'amount' => $amt];
                }
                $posted_prices_map = $oneP;
            }
        }

        // DEBUG: логируем приход полей
        if (defined('WP_DEBUG') && WP_DEBUG) {
            $has_field = isset($_POST['rr_work_hours']) ? 1 : 0;
            $len_field = isset($_POST['rr_work_hours']) ? strlen((string)$_POST['rr_work_hours']) : 0;
            error_log('[RR save_meta] rr_work_hours present=' . $has_field . ' len=' . $len_field);
        }


        // ---- Итоговый MERGE
        $merged_hours  = $per_date_merge(is_array($existing_hours) ? $existing_hours : [],   $posted_hours_map,  $clean_one_hours);
        $merged_prices = $per_date_merge(is_array($existing_prices) ? $existing_prices : [], $posted_prices_map, $clean_one_prices);

        // ---- Сохраняем (1 раз)
        update_post_meta($post_id, '_rr_day_hours',  $merged_hours  ? wp_json_encode($merged_hours)  : '');
        update_post_meta($post_id, '_rr_day_prices', $merged_prices ? wp_json_encode($merged_prices) : '');
    }




    /** Подключаем ассеты только на экране залов */
    public function enqueue_hall_assets($hook)
    {
        $screen = get_current_screen();
        if (! $screen || $screen->post_type !== 'rr_hall') return;

        // jQuery UI datepicker
        wp_enqueue_script('jquery-ui-datepicker');
        // простая тема для datepicker
        wp_enqueue_style('jquery-ui-smoothness', 'https://code.jquery.com/ui/1.13.2/themes/smoothness/jquery-ui.css');

        // Наши файлы
        wp_enqueue_style('risereserve-admin', RISERESERVE_URL . 'assets/css/admin.css', [], RISERESERVE_VER);
        wp_enqueue_script('risereserve-hall-cal', RISERESERVE_URL . 'assets/js/hall-calendar.js', ['jquery', 'jquery-ui-datepicker'], RISERESERVE_VER, true);
    }

    // Колонки списка
    public function cols($cols)
    {
        $cols['rr_capacity'] = __('Capacity', 'risereserve');
        $cols['rr_price']    = __('Base Price', 'risereserve');
        $cols['rr_is_active'] = __('Active', 'risereserve');
        return $cols;
    }
    public function col_content($col, $post_id)
    {
        if ($col === 'rr_capacity') {
            echo esc_html(get_post_meta($post_id, '_rr_capacity', true) ?: 0);
        } elseif ($col === 'rr_price') {
            $p = get_post_meta($post_id, '_rr_base_price', true);
            echo $p !== '' ? esc_html($p) : '—';
        } elseif ($col === 'rr_is_active') {
            $a = (bool) get_post_meta($post_id, '_rr_active', true);
            echo $a ? '✓' : '—';
        }
    }
}

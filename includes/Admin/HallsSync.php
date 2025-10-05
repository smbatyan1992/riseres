<?php
/**
 * Sync rr_hall CPT <-> wp_riseres_halls
 * - При сохранении rr_hall: INSERT/UPDATE строки в таблице и сохраняем её ID в мета `_rr_table_hall_id`
 * - При удалении rr_hall: удаляем строку из таблицы (или деактивируем)
 */

namespace RiseReserve\Admin;

if ( ! defined('ABSPATH') ) exit;

class HallsSync {

    public function hooks(): void
    {
        // Синхронизация при сохранении зала
        add_action('save_post_rr_hall', [$this, 'sync_on_save'], 10, 3);

        // Очистка: если зал удаляется — чистим запись в таблице (или помечаем неактивным)
        add_action('before_delete_post', [$this, 'on_delete'], 10, 1);
        add_action('wp_trash_post',       [$this, 'on_trash'],  10, 1);
        add_action('untrash_post',        [$this, 'on_untrash'],10, 1);
    }

    /**
     * Синхронизируем таблицу при сохранении CPT rr_hall
     */
    public function sync_on_save(int $post_id, \WP_Post $post, bool $update): void
    {
        if ($post->post_type !== 'rr_hall') return;
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) return;

        global $wpdb;
        $tbl = $wpdb->prefix . 'riseres_halls';

        // Данные из поста/мета
        $title      = sanitize_text_field($post->post_title ?: '');
        $slug       = sanitize_title($post->post_name ?: $title);
        $capacity   = (int) get_post_meta($post_id, '_rr_capacity', true);      // если нет — будет 0
        $base_price = (float) get_post_meta($post_id, '_rr_base_price', true);  // если нет — будет 0.0
        $is_active  = (int) get_post_meta($post_id, '_rr_active', true);        // 1/0
        $is_active  = $is_active ? 1 : 0;

        // work_hours: берём JSON из одного из ключей (какой у вас используется)
        $work_hours = get_post_meta($post_id, '_rr_work_hours', true);
        if ($work_hours === '') {
            $work_hours = get_post_meta($post_id, '_rr_pricing_json', true); // fallback, если у вас там расписание
        }
        $work_hours = is_string($work_hours) ? trim($work_hours) : '';
        // легкая валидация JSON
        if ($work_hours !== '') {
            json_decode($work_hours);
            if (json_last_error() !== JSON_ERROR_NONE) {
                $work_hours = '';
            }
        }

        // Пробуем взять уже связанный ID строки таблицы
        $row_id = (int) get_post_meta($post_id, '_rr_table_hall_id', true);

        // Если строки нет — INSERT, иначе UPDATE
        if ($row_id <= 0) {
            $ins = $wpdb->insert(
                $tbl,
                [
                    'title'      => $title,
                    'slug'       => $slug,
                    'capacity'   => $capacity,
                    'base_price' => $base_price,
                    'work_hours' => $work_hours,
                    'is_active'  => $is_active,
                    'created_at' => current_time('mysql'),
                    'updated_at' => current_time('mysql'),
                ],
                ['%s','%s','%d','%f','%s','%d','%s','%s']
            );

            if ($ins) {
                $row_id = (int) $wpdb->insert_id;
                update_post_meta($post_id, '_rr_table_hall_id', $row_id);
            } else {
                if (function_exists('rr_log')) rr_log('[RR] INSERT hall failed: ' . $wpdb->last_error);
            }
        } else {
            $upd = $wpdb->update(
                $tbl,
                [
                    'title'      => $title,
                    'slug'       => $slug,
                    'capacity'   => $capacity,
                    'base_price' => $base_price,
                    'work_hours' => $work_hours,
                    'is_active'  => $is_active,
                    'updated_at' => current_time('mysql'),
                ],
                ['id' => $row_id],
                ['%s','%s','%d','%f','%s','%d','%s'],
                ['%d']
            );

            if ($upd === false && function_exists('rr_log')) {
                rr_log('[RR] UPDATE hall failed: ' . $wpdb->last_error);
            }
        }
    }

    /**
     * Если зал удаляют окончательно — удаляем строку таблицы
     */
    public function on_delete(int $post_id): void
    {
        $post = get_post($post_id);
        if (!$post || $post->post_type !== 'rr_hall') return;

        global $wpdb;
        $tbl = $wpdb->prefix . 'riseres_halls';
        $row_id = (int) get_post_meta($post_id, '_rr_table_hall_id', true);
        if ($row_id > 0) {
            $wpdb->delete($tbl, ['id' => $row_id], ['%d']);
            delete_post_meta($post_id, '_rr_table_hall_id');
        }
    }

    /**
     * Если зал отправили в корзину — помечаем неактивным
     */
    public function on_trash(int $post_id): void
    {
        $post = get_post($post_id);
        if (!$post || $post->post_type !== 'rr_hall') return;

        global $wpdb;
        $tbl = $wpdb->prefix . 'riseres_halls';
        $row_id = (int) get_post_meta($post_id, '_rr_table_hall_id', true);
        if ($row_id > 0) {
            $wpdb->update($tbl, ['is_active' => 0, 'updated_at' => current_time('mysql')], ['id' => $row_id], ['%d','%s'], ['%d']);
        }
    }

    /**
     * Если зал вернули из корзины — активируем
     */
    public function on_untrash(int $post_id): void
    {
        $post = get_post($post_id);
        if (!$post || $post->post_type !== 'rr_hall') return;

        global $wpdb;
        $tbl = $wpdb->prefix . 'riseres_halls';
        $row_id = (int) get_post_meta($post_id, '_rr_table_hall_id', true);
        if ($row_id > 0) {
            $wpdb->update($tbl, ['is_active' => 1, 'updated_at' => current_time('mysql')], ['id' => $row_id], ['%d','%s'], ['%d']);
        }
    }
}
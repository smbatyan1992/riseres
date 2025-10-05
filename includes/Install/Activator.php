<?php
/**
 * File: includes/Install/Activator.php
 * Namespace: RiseReserve\Install
 */
namespace RiseReserve\Install;

if ( ! defined('ABSPATH') ) exit;

class Activator {

    public static function install() {
        self::create_tables_with_dbdelta();
        self::migrate_columns(); // самодиагностика и точечные ALTER-ы для старых схем
    }

    private static function create_tables_with_dbdelta() {
        global $wpdb;

        $charset_collate = $wpdb->get_charset_collate();
        $pre             = $wpdb->prefix . 'riseres_';

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $sql = [];

        // ---------------------------
        // Halls (залы)
        // ---------------------------
        $sql[] = "CREATE TABLE {$pre}halls (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            title VARCHAR(191) NOT NULL,
            slug VARCHAR(191) NOT NULL,
            capacity INT UNSIGNED DEFAULT 0,
            base_price DECIMAL(10,2) DEFAULT 0,
            work_hours LONGTEXT NULL,
            is_active TINYINT(1) DEFAULT 1,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY slug (slug)
        ) $charset_collate;";

        // ---------------------------
        // Packages (опционально, оставляем как было)
        // ---------------------------
        $sql[] = "CREATE TABLE {$pre}packages (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            hall_id BIGINT UNSIGNED NOT NULL,
            title VARCHAR(191) NOT NULL,
            duration_minutes INT UNSIGNED NOT NULL,
            price DECIMAL(10,2) NOT NULL,
            meta LONGTEXT NULL,
            PRIMARY KEY (id),
            KEY hall_id (hall_id),
            CONSTRAINT fk_packages_hall
              FOREIGN KEY (hall_id) REFERENCES {$pre}halls(id)
              ON DELETE CASCADE
        ) $charset_collate;";

        // ---------------------------
        // Price overrides (оставляем как было)
        // ---------------------------
        $sql[] = "CREATE TABLE {$pre}price_overrides (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            hall_id BIGINT UNSIGNED NOT NULL,
            date DATE NOT NULL,
            start_time TIME NULL,
            end_time TIME NULL,
            price_type ENUM('fixed','percent') NOT NULL DEFAULT 'fixed',
            amount DECIMAL(10,2) NOT NULL,
            reason VARCHAR(191) NULL,
            PRIMARY KEY (id),
            KEY hall_date (hall_id, date),
            CONSTRAINT fk_overrides_hall
              FOREIGN KEY (hall_id) REFERENCES {$pre}halls(id)
              ON DELETE CASCADE
        ) $charset_collate;";

        // ---------------------------
        // Holidays (как было)
        // ---------------------------
        $sql[] = "CREATE TABLE {$pre}holidays (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            date DATE NOT NULL,
            reason VARCHAR(191) NULL,
            PRIMARY KEY (id),
            UNIQUE KEY date_unique (date)
        ) $charset_collate;";

        // ---------------------------
        // Blocks (как было)
        // ---------------------------
        $sql[] = "CREATE TABLE {$pre}blocks (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            hall_id BIGINT UNSIGNED NULL,
            start_datetime DATETIME NOT NULL,
            end_datetime DATETIME NOT NULL,
            source ENUM('manual','phone','system') DEFAULT 'manual',
            reason VARCHAR(191) NULL,
            PRIMARY KEY (id),
            KEY hall_time (hall_id, start_datetime),
            CONSTRAINT fk_blocks_hall
              FOREIGN KEY (hall_id) REFERENCES {$pre}halls(id)
              ON DELETE SET NULL
        ) $charset_collate;";

        // ---------------------------
        // Bookings — СХЕМА ПОД ТЕКУЩИЙ КОД
        // (минимально необходимый набор полей, которые использует BookingService)
        // ---------------------------
        $sql[] = "CREATE TABLE {$pre}bookings (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            hall_id BIGINT UNSIGNED NOT NULL,
            `date` DATE NOT NULL,
            from_time CHAR(5) NOT NULL,
            to_time CHAR(5) NOT NULL,
            order_id BIGINT UNSIGNED NOT NULL,
            status VARCHAR(20) NOT NULL,
            duration INT NOT NULL DEFAULT 0,
            total DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            created_at DATETIME NOT NULL,
            paid_at DATETIME NULL,
            PRIMARY KEY (id),
            KEY hall_date (hall_id, `date`),
            CONSTRAINT fk_bookings_hall
              FOREIGN KEY (hall_id) REFERENCES {$pre}halls(id)
              ON DELETE RESTRICT ON UPDATE CASCADE
        ) $charset_collate;";

        // ---------------------------
        // Booking items — СХЕМА ПОД ТЕКУЩИЙ КОД
        // ---------------------------
        $sql[] = "CREATE TABLE {$pre}booking_items (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            booking_id BIGINT UNSIGNED NOT NULL,
            title VARCHAR(255) NOT NULL,
            price DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            PRIMARY KEY (id),
            KEY booking_id (booking_id),
            CONSTRAINT fk_items_booking
              FOREIGN KEY (booking_id) REFERENCES {$pre}bookings(id)
              ON DELETE CASCADE
        ) $charset_collate;";

        // ---------------------------
        // Settings (как было)
        // ---------------------------
        $sql[] = "CREATE TABLE {$pre}settings (
            option_key VARCHAR(191) NOT NULL,
            option_value LONGTEXT NULL,
            PRIMARY KEY (option_key)
        ) $charset_collate;";

        foreach ($sql as $q) {
            dbDelta($q);
        }
    }

    /**
     * Самолечащая миграция: добавим недостающие колонки в старых установках,
     * чтобы код (который использует `date`/`from_time`/`to_time`/`title`/`price`) не падал.
     */
    private static function migrate_columns() {
        global $wpdb;
        $b = $wpdb->prefix . 'riseres_bookings';
        $i = $wpdb->prefix . 'riseres_booking_items';

        // --- bookings: ensure date/from_time/to_time/order_id/status/duration/total/created_at/paid_at
        $cols_b = $wpdb->get_col( "SHOW COLUMNS FROM $b", 0 );
        if (is_array($cols_b)) {
            $cols_map = array_flip($cols_b);

            if (!isset($cols_map['date'])) {
                $wpdb->query("ALTER TABLE $b ADD COLUMN `date` DATE NOT NULL AFTER hall_id");
            }
            if (!isset($cols_map['from_time'])) {
                $wpdb->query("ALTER TABLE $b ADD COLUMN `from_time` CHAR(5) NOT NULL AFTER `date`");
            }
            if (!isset($cols_map['to_time'])) {
                $wpdb->query("ALTER TABLE $b ADD COLUMN `to_time` CHAR(5) NOT NULL AFTER `from_time`");
            }
            if (!isset($cols_map['order_id'])) {
                $wpdb->query("ALTER TABLE $b ADD COLUMN `order_id` BIGINT UNSIGNED NOT NULL AFTER `to_time`");
            }
            if (!isset($cols_map['status'])) {
                $wpdb->query("ALTER TABLE $b ADD COLUMN `status` VARCHAR(20) NOT NULL AFTER `order_id`");
            }
            if (!isset($cols_map['duration'])) {
                $wpdb->query("ALTER TABLE $b ADD COLUMN `duration` INT NOT NULL DEFAULT 0 AFTER `status`");
            }
            if (!isset($cols_map['total'])) {
                $wpdb->query("ALTER TABLE $b ADD COLUMN `total` DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER `duration`");
            }
            if (!isset($cols_map['created_at'])) {
                $wpdb->query("ALTER TABLE $b ADD COLUMN `created_at` DATETIME NOT NULL AFTER `total`");
            }
            if (!isset($cols_map['paid_at'])) {
                $wpdb->query("ALTER TABLE $b ADD COLUMN `paid_at` DATETIME NULL AFTER `created_at`");
            }

            // Индекс на (hall_id, date)
            $have_idx = $wpdb->get_var("SHOW INDEX FROM $b WHERE Key_name = 'hall_date'");
            if (!$have_idx) {
                $wpdb->query("ALTER TABLE $b ADD KEY hall_date (hall_id, `date`)");
            }
        }

        // --- booking_items: ensure title/price
        $cols_i = $wpdb->get_col( "SHOW COLUMNS FROM $i", 0 );
        if (is_array($cols_i)) {
            $cols_map_i = array_flip($cols_i);
            if (!isset($cols_map_i['title'])) {
                $wpdb->query("ALTER TABLE $i ADD COLUMN `title` VARCHAR(255) NOT NULL AFTER booking_id");
            }
            if (!isset($cols_map_i['price'])) {
                $wpdb->query("ALTER TABLE $i ADD COLUMN `price` DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER title");
            }
        }
    }
}
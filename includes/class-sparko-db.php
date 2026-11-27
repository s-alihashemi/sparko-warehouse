<?php
/**
 * Database schema installer and versioned upgrade manager.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Sparko_WH_DB {

	public function table( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . 'sparko_' . $name;
	}

	public function install_or_upgrade(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset = $wpdb->get_charset_collate();

		$warehouses = $this->table( 'warehouses' );
		$items      = $this->table( 'items' );
		$contacts   = $this->table( 'contacts' );
		$documents  = $this->table( 'documents' );
		$ledger     = $this->table( 'ledger' );
		$audit      = $this->table( 'audit_log' );

		$sql = array();

		$sql[] = "CREATE TABLE {$warehouses} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			code VARCHAR(32) NOT NULL,
			name VARCHAR(150) NOT NULL,
			address TEXT NULL,
			manager_name VARCHAR(120) NULL,
			is_active TINYINT(1) NOT NULL DEFAULT 1,
			created_at DATETIME NOT NULL,
			PRIMARY KEY (id),
			UNIQUE KEY uq_warehouse_code (code)
		) {$charset};";

		$sql[] = "CREATE TABLE {$items} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			sku VARCHAR(64) NOT NULL,
			barcode VARCHAR(64) NULL,
			name VARCHAR(200) NOT NULL,
			category VARCHAR(120) NOT NULL DEFAULT 'General',
			unit VARCHAR(32) NOT NULL DEFAULT 'pcs',
			allow_decimal TINYINT(1) NOT NULL DEFAULT 0,
			min_stock DECIMAL(18,4) NOT NULL DEFAULT 0,
			reorder_point DECIMAL(18,4) NOT NULL DEFAULT 0,
			unit_cost DECIMAL(18,2) NOT NULL DEFAULT 0,
			image_url TEXT NULL,
			notes TEXT NULL,
			is_archived TINYINT(1) NOT NULL DEFAULT 0,
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY (id),
			UNIQUE KEY uq_item_sku (sku),
			KEY idx_item_barcode (barcode),
			KEY idx_item_category (category),
			KEY idx_item_archived (is_archived)
		) {$charset};";

		$sql[] = "CREATE TABLE {$contacts} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			type VARCHAR(24) NOT NULL DEFAULT 'supplier',
			name VARCHAR(160) NOT NULL,
			phone VARCHAR(64) NULL,
			notes TEXT NULL,
			created_at DATETIME NOT NULL,
			PRIMARY KEY (id),
			KEY idx_contact_type (type)
		) {$charset};";

		$sql[] = "CREATE TABLE {$documents} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			doc_number VARCHAR(48) NOT NULL,
			doc_type VARCHAR(24) NOT NULL,
			status VARCHAR(24) NOT NULL DEFAULT 'draft',
			warehouse_id BIGINT UNSIGNED NOT NULL,
			target_warehouse_id BIGINT UNSIGNED NULL,
			contact_id BIGINT UNSIGNED NULL,
			reference_doc_id BIGINT UNSIGNED NULL,
			doc_date DATE NOT NULL,
			notes TEXT NULL,
			created_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
			finalized_by BIGINT UNSIGNED NULL,
			finalized_at DATETIME NULL,
			created_at DATETIME NOT NULL,
			PRIMARY KEY (id),
			UNIQUE KEY uq_doc_number (doc_number),
			KEY idx_doc_type_status (doc_type, status),
			KEY idx_doc_warehouse (warehouse_id),
			KEY idx_doc_date (doc_date)
		) {$charset};";

		$sql[] = "CREATE TABLE {$ledger} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			document_id BIGINT UNSIGNED NOT NULL,
			item_id BIGINT UNSIGNED NOT NULL,
			warehouse_id BIGINT UNSIGNED NOT NULL,
			qty_delta DECIMAL(18,4) NOT NULL,
			unit_cost DECIMAL(18,2) NOT NULL DEFAULT 0,
			line_note VARCHAR(255) NULL,
			is_posted TINYINT(1) NOT NULL DEFAULT 0,
			created_at DATETIME NOT NULL,
			PRIMARY KEY (id),
			KEY idx_ledger_doc (document_id),
			KEY idx_ledger_item_wh (item_id, warehouse_id, is_posted),
			KEY idx_ledger_created (created_at)
		) {$charset};";

		$sql[] = "CREATE TABLE {$audit} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			action VARCHAR(64) NOT NULL,
			entity_type VARCHAR(48) NOT NULL,
			entity_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			details TEXT NULL,
			created_at DATETIME NOT NULL,
			PRIMARY KEY (id),
			KEY idx_audit_action (action),
			KEY idx_audit_created (created_at)
		) {$charset};";

		foreach ( $sql as $statement ) {
			dbDelta( $statement );
		}

		update_option( 'sparko_wh_db_version', SPARKO_WH_DB_VERSION );
	}

	public function seed_defaults(): void {
		global $wpdb;
		$wh_table = $this->table( 'warehouses' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wh_table}" );
		if ( 0 === $count ) {
			$wpdb->insert(
				$wh_table,
				array(
					'code'         => 'WH-MAIN',
					'name'         => 'Main Warehouse',
					'address'      => 'Headquarters',
					'manager_name' => 'Warehouse Manager',
					'is_active'    => 1,
					'created_at'   => current_time( 'mysql' ),
				),
				array( '%s', '%s', '%s', '%s', '%d', '%s' )
			);
		}

		if ( false === get_option( 'sparko_wh_settings' ) ) {
			$is_fa = 0 === strpos( (string) get_locale(), 'fa' );
			add_option(
				'sparko_wh_settings',
				array(
					'company_name'             => get_bloginfo( 'name' ) ?: 'Sparko Warehouse',
					'company_address'          => '',
					'company_logo_url'         => '',
					'currency_label'           => $is_fa ? 'IRT' : 'USD',
					'calendar_mode'            => $is_fa ? 'jalali' : 'gregorian',
					'doc_prefix'               => 'SPK',
					'allow_negative_stock'     => 0,
					'wc_sync_enabled'          => 0,
					'wc_warehouse_id'          => 1,
					'delete_data_on_uninstall' => 0,
				)
			);
		}
	}
}

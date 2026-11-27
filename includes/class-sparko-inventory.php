<?php
/**
 * Core inventory, multi-warehouse ledger, stocktake, Kardex, and CSV engine.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Sparko_WH_Inventory {

	public const DOC_TYPES = array(
		'initial'    => 'Opening Balance',
		'receipt'    => 'Stock Receipt (In)',
		'issue'      => 'Stock Issue (Out)',
		'transfer'   => 'Warehouse Transfer',
		'adjustment' => 'Stocktake Adjustment',
		'return_in'  => 'Return Inbound',
		'return_out' => 'Return Outbound',
		'reversal'   => 'Reversal Document',
	);

	public const DOC_STATUSES = array(
		'draft'     => 'Draft',
		'finalized' => 'Finalized',
		'reversed'  => 'Reversed',
	);

	private Sparko_WH_DB $db;

	public function __construct( Sparko_WH_DB $db ) {
		$this->db = $db;
	}

	public function get_settings(): array {
		$defaults = array(
			'company_name'             => 'Sparko Warehouse',
			'company_address'          => '',
			'company_logo_url'         => '',
			'currency_label'           => 'USD',
			'calendar_mode'            => 'gregorian',
			'doc_prefix'               => 'SPK',
			'allow_negative_stock'     => 0,
			'wc_sync_enabled'          => 0,
			'wc_warehouse_id'          => 1,
			'delete_data_on_uninstall' => 0,
		);
		$saved = get_option( 'sparko_wh_settings', array() );
		return wp_parse_args( is_array( $saved ) ? $saved : array(), $defaults );
	}

	public function save_settings( array $input ): void {
		$current = $this->get_settings();
		$curr_in = sanitize_text_field( (string) ( $input['currency_label'] ?? $current['currency_label'] ) );
		$cal_in  = sanitize_text_field( (string) ( $input['calendar_mode'] ?? $current['calendar_mode'] ) );
		$clean   = array(
			'company_name'             => sanitize_text_field( $input['company_name'] ?? $current['company_name'] ),
			'company_address'          => sanitize_textarea_field( $input['company_address'] ?? $current['company_address'] ),
			'company_logo_url'         => esc_url_raw( $input['company_logo_url'] ?? $current['company_logo_url'] ),
			'currency_label'           => in_array( $curr_in, array( 'USD', 'EUR', 'IRT', 'IRR' ), true ) ? $curr_in : 'USD',
			'calendar_mode'            => in_array( $cal_in, array( 'gregorian', 'jalali' ), true ) ? $cal_in : 'gregorian',
			'doc_prefix'               => strtoupper( preg_replace( '/[^A-Za-z0-9_-]/', '', (string) ( $input['doc_prefix'] ?? 'SPK' ) ) ) ?: 'SPK',
			'allow_negative_stock'     => empty( $input['allow_negative_stock'] ) ? 0 : 1,
			'wc_sync_enabled'          => empty( $input['wc_sync_enabled'] ) ? 0 : 1,
			'wc_warehouse_id'          => max( 1, (int) ( $input['wc_warehouse_id'] ?? 1 ) ),
			'delete_data_on_uninstall' => empty( $input['delete_data_on_uninstall'] ) ? 0 : 1,
		);
		update_option( 'sparko_wh_settings', $clean );
		$this->log_audit( 'update_settings', 'settings', 0, 'Updated plugin settings' );
	}

	public function log_audit( string $action, string $entity_type, int $entity_id, string $details ): void {
		global $wpdb;
		$wpdb->insert(
			$this->db->table( 'audit_log' ),
			array(
				'user_id'     => get_current_user_id(),
				'action'      => $action,
				'entity_type' => $entity_type,
				'entity_id'   => $entity_id,
				'details'     => $details,
				'created_at'  => current_time( 'mysql' ),
			),
			array( '%d', '%s', '%s', '%d', '%s', '%s' )
		);
	}

	public function get_audit_logs( int $limit = 50 ): array {
		global $wpdb;
		$table = $this->db->table( 'audit_log' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} ORDER BY id DESC LIMIT %d", max( 1, $limit ) ) );
	}

	// ------------------------------------------------------------------
	// Warehouses
	// ------------------------------------------------------------------

	public function get_warehouses( bool $only_active = false ): array {
		global $wpdb;
		$table = $this->db->table( 'warehouses' );
		$where = $only_active ? 'WHERE is_active = 1' : '';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_results( "SELECT * FROM {$table} {$where} ORDER BY id ASC" );
	}

	public function create_warehouse( array $data ) {
		global $wpdb;
		$code = strtoupper( sanitize_text_field( Sparko_WH_Jalali::to_latin_digits( (string) ( $data['code'] ?? '' ) ) ) );
		$name = sanitize_text_field( (string) ( $data['name'] ?? '' ) );
		if ( '' === $code || '' === $name ) {
			return new WP_Error( 'invalid_wh', __( 'Warehouse code and name are required.', 'sparko-warehouse' ) );
		}

		$table = $this->db->table( 'warehouses' );
		$ok    = $wpdb->insert(
			$table,
			array(
				'code'         => $code,
				'name'         => $name,
				'address'      => sanitize_textarea_field( (string) ( $data['address'] ?? '' ) ),
				'manager_name' => sanitize_text_field( (string) ( $data['manager_name'] ?? '' ) ),
				'is_active'    => 1,
				'created_at'   => current_time( 'mysql' ),
			),
			array( '%s', '%s', '%s', '%s', '%d', '%s' )
		);

		if ( false === $ok ) {
			return new WP_Error( 'duplicate_wh', __( 'Warehouse code already exists or could not be saved.', 'sparko-warehouse' ) );
		}
		$wh_id = (int) $wpdb->insert_id;
		$this->log_audit( 'create_warehouse', 'warehouse', $wh_id, "Created warehouse {$name} ({$code})" );
		return $wh_id;
	}

	// ------------------------------------------------------------------
	// Contacts
	// ------------------------------------------------------------------

	public function get_contacts(): array {
		global $wpdb;
		$table = $this->db->table( 'contacts' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_results( "SELECT * FROM {$table} ORDER BY id DESC" );
	}

	public function create_contact( array $data ) {
		global $wpdb;
		$name = sanitize_text_field( (string) ( $data['name'] ?? '' ) );
		if ( '' === $name ) {
			return new WP_Error( 'invalid_contact', __( 'Contact name is required.', 'sparko-warehouse' ) );
		}
		$type = in_array( $data['type'] ?? '', array( 'supplier', 'recipient', 'both' ), true ) ? $data['type'] : 'supplier';

		$wpdb->insert(
			$this->db->table( 'contacts' ),
			array(
				'type'       => $type,
				'name'       => $name,
				'phone'      => sanitize_text_field( Sparko_WH_Jalali::to_latin_digits( (string) ( $data['phone'] ?? '' ) ) ),
				'notes'      => sanitize_textarea_field( (string) ( $data['notes'] ?? '' ) ),
				'created_at' => current_time( 'mysql' ),
			),
			array( '%s', '%s', '%s', '%s', '%s' )
		);
		$id = (int) $wpdb->insert_id;
		$this->log_audit( 'create_contact', 'contact', $id, "Created contact {$name}" );
		return $id;
	}

	// ------------------------------------------------------------------
	// Items & Stock Queries
	// ------------------------------------------------------------------

	public function get_item_by_sku( string $sku ) {
		global $wpdb;
		$table = $this->db->table( 'items' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE sku = %s", $sku ) );
	}

	public function get_items( array $filters = array() ): array {
		global $wpdb;
		$items_t  = $this->db->table( 'items' );
		$ledger_t = $this->db->table( 'ledger' );

		$search   = trim( Sparko_WH_Jalali::to_latin_digits( (string) ( $filters['search'] ?? '' ) ) );
		$category = trim( (string) ( $filters['category'] ?? '' ) );
		$wh_id    = (int) ( $filters['warehouse_id'] ?? 0 );
		$archived = isset( $filters['archived'] ) ? (int) $filters['archived'] : 0;

		$where_parts = array( $wpdb->prepare( 'i.is_archived = %d', $archived ) );
		if ( '' !== $search ) {
			$like          = '%' . $wpdb->esc_like( $search ) . '%';
			$where_parts[] = $wpdb->prepare( '(i.name LIKE %s OR i.sku LIKE %s OR i.barcode LIKE %s)', $like, $like, $like );
		}
		if ( '' !== $category ) {
			$where_parts[] = $wpdb->prepare( 'i.category = %s', $category );
		}
		$where_sql = implode( ' AND ', $where_parts );

		$wh_join_cond = $wh_id > 0 ? $wpdb->prepare( 'AND l.warehouse_id = %d', $wh_id ) : '';

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$sql = "SELECT i.*, COALESCE(SUM(CASE WHEN l.is_posted = 1 {$wh_join_cond} THEN l.qty_delta ELSE 0 END), 0) AS stock_qty
				FROM {$items_t} i
				LEFT JOIN {$ledger_t} l ON l.item_id = i.id
				WHERE {$where_sql}
				GROUP BY i.id
				ORDER BY i.id DESC";

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$rows = $wpdb->get_results( $sql );

		$stock_filter = (string) ( $filters['stock_status'] ?? '' );
		if ( 'low' === $stock_filter ) {
			return array_values( array_filter( $rows, static fn( $r ) => (float) $r->stock_qty > 0 && (float) $r->min_stock > 0 && (float) $r->stock_qty <= (float) $r->min_stock ) );
		}
		if ( 'out' === $stock_filter ) {
			return array_values( array_filter( $rows, static fn( $r ) => (float) $r->stock_qty <= 0 ) );
		}
		return $rows;
	}

	public function get_categories(): array {
		global $wpdb;
		$table = $this->db->table( 'items' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_col( "SELECT DISTINCT category FROM {$table} ORDER BY category ASC" );
	}

	public function get_stock( int $item_id, int $warehouse_id = 0 ): float {
		global $wpdb;
		$ledger = $this->db->table( 'ledger' );
		if ( $warehouse_id > 0 ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$qty = $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(qty_delta), 0) FROM {$ledger} WHERE item_id = %d AND warehouse_id = %d AND is_posted = 1", $item_id, $warehouse_id ) );
		} else {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$qty = $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(qty_delta), 0) FROM {$ledger} WHERE item_id = %d AND is_posted = 1", $item_id ) );
		}
		return (float) $qty;
	}

	public function create_or_update_item( array $data ) {
		global $wpdb;
		$item_id = (int) ( $data['id'] ?? 0 );
		$sku     = strtoupper( sanitize_text_field( Sparko_WH_Jalali::to_latin_digits( (string) ( $data['sku'] ?? '' ) ) ) );
		$name    = sanitize_text_field( (string) ( $data['name'] ?? '' ) );
		if ( '' === $sku || '' === $name ) {
			return new WP_Error( 'invalid_item', __( 'Item name and unique SKU are required.', 'sparko-warehouse' ) );
		}

		$fields = array(
			'sku'           => $sku,
			'barcode'       => sanitize_text_field( Sparko_WH_Jalali::to_latin_digits( (string) ( $data['barcode'] ?? '' ) ) ),
			'name'          => $name,
			'category'      => sanitize_text_field( (string) ( $data['category'] ?? 'General' ) ) ?: 'General',
			'unit'          => sanitize_text_field( (string) ( $data['unit'] ?? 'pcs' ) ) ?: 'pcs',
			'allow_decimal' => empty( $data['allow_decimal'] ) ? 0 : 1,
			'min_stock'     => max( 0.0, (float) Sparko_WH_Jalali::to_latin_digits( (string) ( $data['min_stock'] ?? 0 ) ) ),
			'reorder_point' => max( 0.0, (float) Sparko_WH_Jalali::to_latin_digits( (string) ( $data['reorder_point'] ?? 0 ) ) ),
			'unit_cost'     => max( 0.0, (float) Sparko_WH_Jalali::to_latin_digits( (string) ( $data['unit_cost'] ?? 0 ) ) ),
			'notes'         => sanitize_textarea_field( (string) ( $data['notes'] ?? '' ) ),
			'updated_at'    => current_time( 'mysql' ),
		);
		$table  = $this->db->table( 'items' );

		if ( $item_id > 0 ) {
			$ok = $wpdb->update( $table, $fields, array( 'id' => $item_id ) );
			if ( false === $ok ) {
				return new WP_Error( 'item_update_failed', __( 'Failed to update item; SKU may already exist.', 'sparko-warehouse' ) );
			}
			$this->log_audit( 'update_item', 'item', $item_id, "Updated item {$name} ({$sku})" );
			return $item_id;
		}

		$fields['is_archived'] = 0;
		$fields['created_at']  = current_time( 'mysql' );
		$ok                    = $wpdb->insert( $table, $fields );
		if ( false === $ok ) {
			return new WP_Error( 'duplicate_sku', __( 'An item with this SKU already exists.', 'sparko-warehouse' ) );
		}
		$new_id = (int) $wpdb->insert_id;
		$this->log_audit( 'create_item', 'item', $new_id, "Created item {$name} ({$sku})" );
		return $new_id;
	}

	public function toggle_archive_item( int $item_id, bool $archive ): void {
		global $wpdb;
		$wpdb->update(
			$this->db->table( 'items' ),
			array( 'is_archived' => $archive ? 1 : 0, 'updated_at' => current_time( 'mysql' ) ),
			array( 'id' => $item_id ),
			array( '%d', '%s' ),
			array( '%d' )
		);
		$this->log_audit( $archive ? 'archive_item' : 'restore_item', 'item', $item_id, $archive ? 'Archived item' : 'Restored item' );
	}

	// ------------------------------------------------------------------
	// Documents & Immutable Double-Entry Ledger
	// ------------------------------------------------------------------

	private function generate_doc_number( string $doc_type ): string {
		global $wpdb;
		$settings = $this->get_settings();
		$prefix   = $settings['doc_prefix'] ?: 'SPK';
		$date_str = str_replace( array( '-', '/' ), '', Sparko_WH_Jalali::format_date( current_time( 'Y-m-d' ), $settings['calendar_mode'] ) );
		$tag      = strtoupper( substr( $doc_type, 0, 3 ) );
		$docs_t   = $this->db->table( 'documents' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$next_seq = (int) $wpdb->get_var( "SELECT COALESCE(MAX(id), 0) + 1 FROM {$docs_t}" );
		return sprintf( '%s-%s-%s-%04d', $prefix, $tag, $date_str, $next_seq );
	}

	public function create_document( array $payload ) {
		global $wpdb;
		$doc_type     = sanitize_text_field( (string) ( $payload['doc_type'] ?? 'receipt' ) );
		$warehouse_id = (int) ( $payload['warehouse_id'] ?? 1 );
		$target_wh_id = ! empty( $payload['target_warehouse_id'] ) ? (int) $payload['target_warehouse_id'] : null;
		$contact_id   = ! empty( $payload['contact_id'] ) ? (int) $payload['contact_id'] : null;
		$ref_doc_id   = ! empty( $payload['reference_doc_id'] ) ? (int) $payload['reference_doc_id'] : null;
		$doc_date     = sanitize_text_field( (string) ( $payload['doc_date'] ?? current_time( 'Y-m-d' ) ) );
		$notes        = sanitize_textarea_field( (string) ( $payload['notes'] ?? '' ) );
		$finalize     = ! empty( $payload['finalize'] );
		$raw_lines    = is_array( $payload['lines'] ?? null ) ? $payload['lines'] : array();

		if ( ! isset( self::DOC_TYPES[ $doc_type ] ) ) {
			return new WP_Error( 'invalid_doc_type', __( 'Invalid document type.', 'sparko-warehouse' ) );
		}
		if ( 'transfer' === $doc_type && ( ! $target_wh_id || $target_wh_id === $warehouse_id ) ) {
			return new WP_Error( 'invalid_transfer_wh', __( 'Destination warehouse must differ from source warehouse.', 'sparko-warehouse' ) );
		}

		$normalized_lines = array();
		foreach ( $raw_lines as $line ) {
			$item_id = (int) ( $line['item_id'] ?? 0 );
			$qty     = (float) Sparko_WH_Jalali::to_latin_digits( (string) ( $line['qty'] ?? 0 ) );
			if ( $item_id <= 0 || 0.0 === $qty ) {
				continue;
			}
			$normalized_lines[] = array(
				'item_id'   => $item_id,
				'qty'       => $qty,
				'unit_cost' => max( 0.0, (float) Sparko_WH_Jalali::to_latin_digits( (string) ( $line['unit_cost'] ?? 0 ) ) ),
				'line_note' => sanitize_text_field( (string) ( $line['line_note'] ?? '' ) ),
			);
		}

		if ( empty( $normalized_lines ) ) {
			return new WP_Error( 'empty_lines', __( 'Provide at least one valid line item with non-zero quantity.', 'sparko-warehouse' ) );
		}

		$doc_number = $this->generate_doc_number( $doc_type );
		$wpdb->insert(
			$this->db->table( 'documents' ),
			array(
				'doc_number'          => $doc_number,
				'doc_type'            => $doc_type,
				'status'              => 'draft',
				'warehouse_id'        => $warehouse_id,
				'target_warehouse_id' => $target_wh_id,
				'contact_id'          => $contact_id,
				'reference_doc_id'    => $ref_doc_id,
				'doc_date'            => $doc_date,
				'notes'               => $notes,
				'created_by'          => get_current_user_id(),
				'created_at'          => current_time( 'mysql' ),
			)
		);
		$doc_id = (int) $wpdb->insert_id;

		$ledger_t = $this->db->table( 'ledger' );
		$now      = current_time( 'mysql' );
		foreach ( $normalized_lines as $ln ) {
			if ( 'transfer' === $doc_type ) {
				$abs_qty = abs( $ln['qty'] );
				$wpdb->insert(
					$ledger_t,
					array(
						'document_id'  => $doc_id,
						'item_id'      => $ln['item_id'],
						'warehouse_id' => $warehouse_id,
						'qty_delta'    => -$abs_qty,
						'unit_cost'    => $ln['unit_cost'],
						'line_note'    => $ln['line_note'] ?: 'Transfer Out',
						'is_posted'    => 0,
						'created_at'   => $now,
					)
				);
				$wpdb->insert(
					$ledger_t,
					array(
						'document_id'  => $doc_id,
						'item_id'      => $ln['item_id'],
						'warehouse_id' => $target_wh_id,
						'qty_delta'    => $abs_qty,
						'unit_cost'    => $ln['unit_cost'],
						'line_note'    => $ln['line_note'] ?: 'Transfer In',
						'is_posted'    => 0,
						'created_at'   => $now,
					)
				);
			} else {
				$sign  = in_array( $doc_type, array( 'issue', 'return_out' ), true ) ? -1.0 : 1.0;
				$delta = ( 'adjustment' === $doc_type || 'reversal' === $doc_type ) ? $ln['qty'] : $sign * abs( $ln['qty'] );
				$wpdb->insert(
					$ledger_t,
					array(
						'document_id'  => $doc_id,
						'item_id'      => $ln['item_id'],
						'warehouse_id' => $warehouse_id,
						'qty_delta'    => $delta,
						'unit_cost'    => $ln['unit_cost'],
						'line_note'    => $ln['line_note'],
						'is_posted'    => 0,
						'created_at'   => $now,
					)
				);
			}
		}

		$this->log_audit( 'create_document', 'document', $doc_id, "Created draft document {$doc_number}" );

		if ( $finalize ) {
			$fin = $this->finalize_document( $doc_id );
			if ( is_wp_error( $fin ) ) {
				return $fin;
			}
		}

		return $doc_id;
	}

	public function finalize_document( int $doc_id ) {
		global $wpdb;
		$docs_t   = $this->db->table( 'documents' );
		$ledger_t = $this->db->table( 'ledger' );
		$items_t  = $this->db->table( 'items' );

		$wpdb->query( 'START TRANSACTION' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$doc = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$docs_t} WHERE id = %d FOR UPDATE", $doc_id ) );
		if ( ! $doc || 'draft' !== $doc->status ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'not_draft', __( 'Only draft documents can be finalized.', 'sparko-warehouse' ) );
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$lines     = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$ledger_t} WHERE document_id = %d", $doc_id ) );
		$allow_neg = ! empty( $this->get_settings()['allow_negative_stock'] );

		if ( ! $allow_neg ) {
			foreach ( $lines as $line ) {
				if ( (float) $line->qty_delta < 0 ) {
					$current = $this->get_stock( (int) $line->item_id, (int) $line->warehouse_id );
					if ( ( $current + (float) $line->qty_delta ) < -0.0001 ) {
						// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
						$item_name = $wpdb->get_var( $wpdb->prepare( "SELECT name FROM {$items_t} WHERE id = %d", $line->item_id ) );
						$wpdb->query( 'ROLLBACK' );
						return new WP_Error(
							'negative_stock',
							sprintf( 'Insufficient stock for "%s" in target warehouse (available: %s).', $item_name, Sparko_WH_Jalali::format_qty( $current, true ) )
						);
					}
				}
			}
		}

		$wpdb->update( $ledger_t, array( 'is_posted' => 1 ), array( 'document_id' => $doc_id ), array( '%d' ), array( '%d' ) );
		$wpdb->update(
			$docs_t,
			array(
				'status'       => 'finalized',
				'finalized_by' => get_current_user_id(),
				'finalized_at' => current_time( 'mysql' ),
			),
			array( 'id' => $doc_id )
		);
		$wpdb->query( 'COMMIT' );

		$this->log_audit( 'finalize_document', 'document', $doc_id, "Finalized document {$doc->doc_number}" );
		return true;
	}

	public function reverse_document( int $doc_id, string $reason ) {
		global $wpdb;
		$docs_t   = $this->db->table( 'documents' );
		$ledger_t = $this->db->table( 'ledger' );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$doc = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$docs_t} WHERE id = %d", $doc_id ) );
		if ( ! $doc || 'finalized' !== $doc->status ) {
			return new WP_Error( 'cannot_reverse', __( 'Only finalized documents can be reversed.', 'sparko-warehouse' ) );
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$orig_lines = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$ledger_t} WHERE document_id = %d", $doc_id ) );
		$rev_number = $this->generate_doc_number( 'reversal' );
		$wpdb->insert(
			$docs_t,
			array(
				'doc_number'       => $rev_number,
				'doc_type'         => 'reversal',
				'status'           => 'finalized',
				'warehouse_id'     => (int) $doc->warehouse_id,
				'reference_doc_id' => $doc_id,
				'doc_date'         => current_time( 'Y-m-d' ),
				'notes'            => 'Reversal for ' . $doc->doc_number . ' — Reason: ' . sanitize_text_field( $reason ),
				'created_by'       => get_current_user_id(),
				'finalized_by'     => get_current_user_id(),
				'finalized_at'     => current_time( 'mysql' ),
				'created_at'       => current_time( 'mysql' ),
			)
		);
		$rev_id = (int) $wpdb->insert_id;

		foreach ( $orig_lines as $ol ) {
			$wpdb->insert(
				$ledger_t,
				array(
					'document_id'  => $rev_id,
					'item_id'      => (int) $ol->item_id,
					'warehouse_id' => (int) $ol->warehouse_id,
					'qty_delta'    => -(float) $ol->qty_delta,
					'unit_cost'    => (float) $ol->unit_cost,
					'line_note'    => 'Reversal of ' . $doc->doc_number,
					'is_posted'    => 1,
					'created_at'   => current_time( 'mysql' ),
				)
			);
		}

		$wpdb->update( $docs_t, array( 'status' => 'reversed' ), array( 'id' => $doc_id ), array( '%s' ), array( '%d' ) );
		$this->log_audit( 'reverse_document', 'document', $doc_id, "Reversed {$doc->doc_number} via {$rev_number}: {$reason}" );
		return $rev_id;
	}

	public function get_documents( int $limit = 40 ): array {
		global $wpdb;
		$docs_t = $this->db->table( 'documents' );
		$wh_t   = $this->db->table( 'warehouses' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$sql = $wpdb->prepare(
			"SELECT d.*, w.name AS warehouse_name, tw.name AS target_warehouse_name
			 FROM {$docs_t} d
			 LEFT JOIN {$wh_t} w ON w.id = d.warehouse_id
			 LEFT JOIN {$wh_t} tw ON tw.id = d.target_warehouse_id
			 ORDER BY d.id DESC
			 LIMIT %d",
			max( 1, $limit )
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return $wpdb->get_results( $sql );
	}

	public function get_document_with_lines( int $doc_id ): ?array {
		global $wpdb;
		$docs_t   = $this->db->table( 'documents' );
		$ledger_t = $this->db->table( 'ledger' );
		$items_t  = $this->db->table( 'items' );
		$wh_t     = $this->db->table( 'warehouses' );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$doc = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT d.*, w.name AS warehouse_name FROM {$docs_t} d LEFT JOIN {$wh_t} w ON w.id = d.warehouse_id WHERE d.id = %d",
				$doc_id
			)
		);
		if ( ! $doc ) {
			return null;
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$lines = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT l.*, i.name AS item_name, i.sku, i.unit, i.allow_decimal, w.name AS warehouse_name
				 FROM {$ledger_t} l
				 JOIN {$items_t} i ON i.id = l.item_id
				 JOIN {$wh_t} w ON w.id = l.warehouse_id
				 WHERE l.document_id = %d
				 ORDER BY l.id ASC",
				$doc_id
			)
		);
		return array( 'document' => $doc, 'lines' => $lines );
	}

	// ------------------------------------------------------------------
	// Dashboard, Kardex & CSV
	// ------------------------------------------------------------------

	public function get_dashboard_stats(): array {
		global $wpdb;
		$items = $this->get_items( array( 'archived' => 0 ) );
		$low   = 0;
		$out   = 0;
		$value = 0.0;

		foreach ( $items as $item ) {
			$qty = (float) $item->stock_qty;
			if ( $qty <= 0 ) {
				++$out;
			} elseif ( (float) $item->min_stock > 0 && $qty <= (float) $item->min_stock ) {
				++$low;
			}
			if ( $qty > 0 ) {
				$value += $qty * (float) $item->unit_cost;
			}
		}

		$docs_t = $this->db->table( 'documents' );
		$today  = current_time( 'Y-m-d' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$today_docs = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$docs_t} WHERE doc_date = %s AND status = 'finalized'", $today ) );

		$ledger_t = $this->db->table( 'ledger' );
		$items_t  = $this->db->table( 'items' );
		$wh_t     = $this->db->table( 'warehouses' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$recent_ledger = $wpdb->get_results(
			"SELECT l.*, i.name AS item_name, i.unit, i.allow_decimal, d.doc_number, d.doc_type, d.doc_date, w.name AS warehouse_name
			 FROM {$ledger_t} l
			 JOIN {$documents_t} d ON d.id = l.document_id
			 JOIN {$items_t} i ON i.id = l.item_id
			 JOIN {$wh_t} w ON w.id = l.warehouse_id
			 WHERE l.is_posted = 1
			 ORDER BY l.id DESC
			 LIMIT 10"
		);

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$daily = $wpdb->get_results(
			"SELECT d.doc_date,
					SUM(CASE WHEN l.qty_delta > 0 THEN l.qty_delta ELSE 0 END) AS qty_in,
					SUM(CASE WHEN l.qty_delta < 0 THEN ABS(l.qty_delta) ELSE 0 END) AS qty_out
			 FROM {$ledger_t} l
			 JOIN {$docs_t} d ON d.id = l.document_id
			 WHERE l.is_posted = 1
			 GROUP BY d.doc_date
			 ORDER BY d.doc_date DESC
			 LIMIT 7"
		);

		return array(
			'total_items'     => count( $items ),
			'low_stock'       => $low,
			'out_of_stock'    => $out,
			'today_docs'      => $today_docs,
			'inventory_value' => $value,
			'recent_ledger'   => $recent_ledger,
			'daily_chart'     => array_reverse( $daily ?: array() ),
		);
	}

	public function get_kardex( int $item_id, int $warehouse_id = 0, string $from_date = '', string $to_date = '' ): array {
		global $wpdb;
		$ledger_t = $this->db->table( 'ledger' );
		$docs_t   = $this->db->table( 'documents' );
		$wh_t     = $this->db->table( 'warehouses' );

		$where = array( 'l.is_posted = 1', $wpdb->prepare( 'l.item_id = %d', $item_id ) );
		if ( $warehouse_id > 0 ) {
			$where[] = $wpdb->prepare( 'l.warehouse_id = %d', $warehouse_id );
		}
		if ( '' !== $to_date ) {
			$where[] = $wpdb->prepare( 'd.doc_date <= %s', $to_date );
		}
		$where_sql = implode( ' AND ', $where );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			"SELECT l.*, d.doc_number, d.doc_type, d.doc_date, d.notes AS doc_notes, w.name AS warehouse_name
			 FROM {$ledger_t} l
			 JOIN {$docs_t} d ON d.id = l.document_id
			 JOIN {$wh_t} w ON w.id = l.warehouse_id
			 WHERE {$where_sql}
			 ORDER BY d.doc_date ASC, l.id ASC"
		);

		$opening  = 0.0;
		$running  = 0.0;
		$filtered = array();
		foreach ( $rows as $row ) {
			$delta = (float) $row->qty_delta;
			if ( '' !== $from_date && $row->doc_date < $from_date ) {
				$opening += $delta;
				$running += $delta;
				continue;
			}
			$running          += $delta;
			$row->running_qty  = $running;
			$filtered[]        = $row;
		}

		return array(
			'opening_balance' => $opening,
			'closing_balance' => $running,
			'rows'            => $filtered,
		);
	}

	public function import_items_csv( string $tmp_path, int $warehouse_id = 1 ): array {
		$handle = fopen( $tmp_path, 'r' );
		if ( false === $handle ) {
			return array( 'imported' => 0, 'errors' => array( __( 'Unable to read CSV file.', 'sparko-warehouse' ) ) );
		}

		$header     = fgetcsv( $handle );
		$imported   = 0;
		$errors     = array();
		$init_lines = array();
		$row_num    = 1;

		if ( is_array( $header ) && ! empty( $header[0] ) ) {
			$header[0] = preg_replace( '/^\xEF\xBB\xBF/', '', $header[0] );
		}

		while ( false !== ( $cols = fgetcsv( $handle ) ) ) {
			++$row_num;
			if ( count( $cols ) < 2 ) {
				continue;
			}
			$sku       = trim( (string) ( $cols[0] ?? '' ) );
			$name      = trim( (string) ( $cols[1] ?? '' ) );
			$category  = trim( (string) ( $cols[2] ?? 'General' ) );
			$unit      = trim( (string) ( $cols[3] ?? 'pcs' ) );
			$min_stock = (float) Sparko_WH_Jalali::to_latin_digits( (string) ( $cols[4] ?? '0' ) );
			$init_qty  = (float) Sparko_WH_Jalali::to_latin_digits( (string) ( $cols[5] ?? '0' ) );
			$unit_cost = (float) Sparko_WH_Jalali::to_latin_digits( (string) ( $cols[6] ?? '0' ) );

			$res = $this->create_or_update_item(
				array(
					'sku'       => $sku,
					'name'      => $name,
					'category'  => $category,
					'unit'      => $unit,
					'min_stock' => $min_stock,
					'unit_cost' => $unit_cost,
				)
			);
			if ( is_wp_error( $res ) ) {
				$errors[] = "Row {$row_num}: " . $res->get_error_message();
				continue;
			}
			++$imported;
			if ( $init_qty > 0 ) {
				$init_lines[] = array(
					'item_id'   => (int) $res,
					'qty'       => $init_qty,
					'unit_cost' => $unit_cost,
					'line_note' => 'CSV Bulk Import',
				);
			}
		}
		fclose( $handle );

		if ( ! empty( $init_lines ) ) {
			$this->create_document(
				array(
					'doc_type'     => 'initial',
					'warehouse_id' => $warehouse_id,
					'doc_date'     => current_time( 'Y-m-d' ),
					'notes'        => 'Opening stock from CSV bulk import',
					'lines'        => $init_lines,
					'finalize'     => true,
				)
			);
		}

		return array( 'imported' => $imported, 'errors' => $errors );
	}
}

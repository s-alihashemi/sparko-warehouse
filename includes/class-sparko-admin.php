<?php
/**
 * WordPress Admin UI controller for Sparko Warehouse.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Sparko_WH_Admin {

	private Sparko_WH_Inventory $inventory;
	private string $notice_msg  = '';
	private string $notice_type = 'ok';

	public function __construct( Sparko_WH_Inventory $inventory ) {
		$this->inventory = $inventory;
	}

	public function register_hooks(): void {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_init', array( $this, 'handle_exports' ) );
	}

	public function register_menu(): void {
		add_menu_page(
			__( 'Sparko Warehouse', 'sparko-warehouse' ),
			__( 'Sparko Warehouse', 'sparko-warehouse' ),
			Sparko_WH_Roles::CAP_VIEW,
			'sparko-warehouse',
			array( $this, 'render_page' ),
			'dashicons-archive',
			26
		);
	}

	public function enqueue_assets( string $hook ): void {
		if ( false === strpos( $hook, 'sparko-warehouse' ) ) {
			return;
		}
		wp_enqueue_style( 'sparko-wh-admin', SPARKO_WH_URL . 'assets/css/admin.css', array(), SPARKO_WH_VERSION );
		wp_enqueue_script( 'sparko-wh-admin', SPARKO_WH_URL . 'assets/js/admin.js', array(), SPARKO_WH_VERSION, true );
	}

	public function handle_exports(): void {
		if ( ! isset( $_GET['page'], $_GET['sparko_export'] ) || 'sparko-warehouse' !== $_GET['page'] ) {
			return;
		}
		if ( ! current_user_can( Sparko_WH_Roles::CAP_VIEW ) && ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized request.', 'sparko-warehouse' ) );
		}
		check_admin_referer( 'sparko_export_csv' );

		$items = $this->inventory->get_items( array( 'archived' => 0 ) );
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="sparko-inventory-' . gmdate( 'Y-m-d' ) . '.csv"' );

		$out = fopen( 'php://output', 'w' );
		// UTF-8 BOM ensures Excel handles Unicode & RTL text cleanly.
		fwrite( $out, "\xEF\xBB\xBF" );
		fputcsv( $out, array( 'SKU', 'Item Name', 'Category', 'Unit', 'Current Stock', 'Min Stock', 'Unit Cost' ) );
		foreach ( $items as $item ) {
			fputcsv(
				$out,
				array(
					$item->sku,
					$item->name,
					$item->category,
					$item->unit,
					$item->stock_qty,
					$item->min_stock,
					$item->unit_cost,
				)
			);
		}
		fclose( $out );
		exit;
	}

	private function handle_post_actions(): void {
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || empty( $_POST['sparko_action'] ) ) {
			return;
		}

		$action = sanitize_text_field( wp_unslash( $_POST['sparko_action'] ) );
		$idem   = sanitize_text_field( wp_unslash( $_POST['sparko_idem'] ?? '' ) );

		if ( '' !== $idem && ! Sparko_WH_Roles::claim_idempotency_token( $idem ) ) {
			$this->set_notice( __( 'Duplicate submission ignored.', 'sparko-warehouse' ), 'err' );
			return;
		}

		switch ( $action ) {
			case 'save_item':
				Sparko_WH_Roles::verify_request( Sparko_WH_Roles::CAP_OPERATE, 'sparko_save_item' );
				$res = $this->inventory->create_or_update_item( wp_unslash( $_POST ) );
				$this->handle_result( $res, __( 'Item saved successfully.', 'sparko-warehouse' ) );
				break;

			case 'archive_item':
				Sparko_WH_Roles::verify_request( Sparko_WH_Roles::CAP_OPERATE, 'sparko_archive_item' );
				$this->inventory->toggle_archive_item( (int) ( $_POST['item_id'] ?? 0 ), ! empty( $_POST['archive'] ) );
				$this->set_notice( __( 'Item archive state updated.', 'sparko-warehouse' ) );
				break;

			case 'import_csv':
				Sparko_WH_Roles::verify_request( Sparko_WH_Roles::CAP_OPERATE, 'sparko_import_csv' );
				if ( empty( $_FILES['csv_file']['tmp_name'] ) ) {
					$this->set_notice( __( 'Please select a CSV file.', 'sparko-warehouse' ), 'err' );
					break;
				}
				$wh_id = max( 1, (int) ( $_POST['warehouse_id'] ?? 1 ) );
				$res   = $this->inventory->import_items_csv( $_FILES['csv_file']['tmp_name'], $wh_id );
				$msg   = sprintf( '%d item(s) imported.', (int) $res['imported'] );
				if ( ! empty( $res['errors'] ) ) {
					$msg .= ' Errors: ' . implode( ' | ', array_slice( $res['errors'], 0, 3 ) );
				}
				$this->set_notice( $msg, empty( $res['errors'] ) ? 'ok' : 'err' );
				break;

			case 'create_warehouse':
				Sparko_WH_Roles::verify_request( Sparko_WH_Roles::CAP_SETTINGS, 'sparko_create_warehouse' );
				$res = $this->inventory->create_warehouse( wp_unslash( $_POST ) );
				$this->handle_result( $res, __( 'Warehouse created successfully.', 'sparko-warehouse' ) );
				break;

			case 'create_document':
				Sparko_WH_Roles::verify_request( Sparko_WH_Roles::CAP_OPERATE, 'sparko_create_document' );
				$finalize = ! empty( $_POST['finalize_now'] );
				if ( $finalize && ! current_user_can( Sparko_WH_Roles::CAP_FINALIZE ) && ! current_user_can( 'manage_options' ) ) {
					$finalize = false;
				}
				$lines   = array();
				$item_id = (array) ( $_POST['line_item_id'] ?? array() );
				$qty     = (array) ( $_POST['line_qty'] ?? array() );
				$cost    = (array) ( $_POST['line_cost'] ?? array() );
				$note    = (array) ( $_POST['line_note'] ?? array() );
				foreach ( $item_id as $idx => $iid ) {
					$lines[] = array(
						'item_id'   => (int) $iid,
						'qty'       => wp_unslash( $qty[ $idx ] ?? 0 ),
						'unit_cost' => wp_unslash( $cost[ $idx ] ?? 0 ),
						'line_note' => wp_unslash( $note[ $idx ] ?? '' ),
					);
				}
				$res = $this->inventory->create_document(
					array(
						'doc_type'            => sanitize_text_field( wp_unslash( $_POST['doc_type'] ?? 'receipt' ) ),
						'warehouse_id'        => (int) ( $_POST['warehouse_id'] ?? 1 ),
						'target_warehouse_id' => (int) ( $_POST['target_warehouse_id'] ?? 0 ),
						'contact_id'          => (int) ( $_POST['contact_id'] ?? 0 ),
						'doc_date'            => sanitize_text_field( wp_unslash( $_POST['doc_date'] ?? current_time( 'Y-m-d' ) ) ),
						'notes'               => sanitize_textarea_field( wp_unslash( $_POST['notes'] ?? '' ) ),
						'lines'               => $lines,
						'finalize'            => $finalize,
					)
				);
				$this->handle_result( $res, $finalize ? __( 'Document finalized and posted to ledger.', 'sparko-warehouse' ) : __( 'Draft document created.', 'sparko-warehouse' ) );
				break;

			case 'finalize_document':
				Sparko_WH_Roles::verify_request( Sparko_WH_Roles::CAP_FINALIZE, 'sparko_finalize_doc' );
				$res = $this->inventory->finalize_document( (int) ( $_POST['doc_id'] ?? 0 ) );
				$this->handle_result( $res, __( 'Document finalized successfully.', 'sparko-warehouse' ) );
				break;

			case 'reverse_document':
				Sparko_WH_Roles::verify_request( Sparko_WH_Roles::CAP_FINALIZE, 'sparko_reverse_doc' );
				$reason = sanitize_text_field( wp_unslash( $_POST['reverse_reason'] ?? 'System adjustment' ) );
				$res    = $this->inventory->reverse_document( (int) ( $_POST['doc_id'] ?? 0 ), $reason );
				$this->handle_result( $res, __( 'Reversal document posted.', 'sparko-warehouse' ) );
				break;

			case 'submit_stocktake':
				Sparko_WH_Roles::verify_request( Sparko_WH_Roles::CAP_FINALIZE, 'sparko_stocktake' );
				$wh_id   = max( 1, (int) ( $_POST['warehouse_id'] ?? 1 ) );
				$counted = (array) ( $_POST['counted_qty'] ?? array() );
				$lines   = array();
				foreach ( $counted as $iid => $raw_val ) {
					if ( '' === trim( (string) $raw_val ) ) {
						continue;
					}
					$actual  = (float) Sparko_WH_Jalali::to_latin_digits( wp_unslash( (string) $raw_val ) );
					$current = $this->inventory->get_stock( (int) $iid, $wh_id );
					$diff    = $actual - $current;
					if ( abs( $diff ) > 0.0001 ) {
						$lines[] = array(
							'item_id'   => (int) $iid,
							'qty'       => $diff,
							'unit_cost' => 0,
							'line_note' => 'Stocktake variance adjustment',
						);
					}
				}
				if ( empty( $lines ) ) {
					$this->set_notice( __( 'No variances detected for adjustment.', 'sparko-warehouse' ) );
					break;
				}
				$res = $this->inventory->create_document(
					array(
						'doc_type'     => 'adjustment',
						'warehouse_id' => $wh_id,
						'doc_date'     => current_time( 'Y-m-d' ),
						'notes'        => sanitize_text_field( wp_unslash( $_POST['stocktake_note'] ?? 'Stocktake adjustment' ) ),
						'lines'        => $lines,
						'finalize'     => true,
					)
				);
				$this->handle_result( $res, __( 'Stocktake adjustment document posted.', 'sparko-warehouse' ) );
				break;

			case 'create_contact':
				Sparko_WH_Roles::verify_request( Sparko_WH_Roles::CAP_OPERATE, 'sparko_create_contact' );
				$res = $this->inventory->create_contact( wp_unslash( $_POST ) );
				$this->handle_result( $res, __( 'Contact added successfully.', 'sparko-warehouse' ) );
				break;

			case 'save_settings':
				Sparko_WH_Roles::verify_request( Sparko_WH_Roles::CAP_SETTINGS, 'sparko_save_settings' );
				$this->inventory->save_settings( wp_unslash( $_POST ) );
				$this->set_notice( __( 'Settings saved.', 'sparko-warehouse' ) );
				break;
		}
	}

	private function handle_result( $res, string $success_msg ): void {
		if ( is_wp_error( $res ) ) {
			$this->set_notice( $res->get_error_message(), 'err' );
		} else {
			$this->set_notice( $success_msg, 'ok' );
		}
	}

	private function set_notice( string $msg, string $type = 'ok' ): void {
		$this->notice_msg  = $msg;
		$this->notice_type = $type;
	}

	private function fmt_date( ?string $date ): string {
		$settings = $this->inventory->get_settings();
		$cal      = $settings['calendar_mode'] ?? 'gregorian';
		return Sparko_WH_Jalali::format_date( $date, $cal, false );
	}

	public function render_page(): void {
		$this->handle_post_actions();

		$tab      = sanitize_key( $_GET['tab'] ?? 'dashboard' );
		$settings = $this->inventory->get_settings();
		$rtl_cls  = is_rtl() ? 'is-rtl' : 'is-ltr';
		$tabs     = array(
			'dashboard'  => __( 'Dashboard', 'sparko-warehouse' ),
			'items'      => __( 'Items', 'sparko-warehouse' ),
			'documents'  => __( 'Documents & Ledger', 'sparko-warehouse' ),
			'warehouses' => __( 'Warehouses', 'sparko-warehouse' ),
			'stocktake'  => __( 'Stocktake', 'sparko-warehouse' ),
			'reports'    => __( 'Kardex & Reports', 'sparko-warehouse' ),
			'contacts'   => __( 'Contacts', 'sparko-warehouse' ),
			'settings'   => __( 'Settings & Audit', 'sparko-warehouse' ),
		);

		echo '<div class="wrap sparko-wh-wrap ' . esc_attr( $rtl_cls ) . '">';
		echo '<div class="sparko-wh-header">';
		echo '<div class="sparko-wh-brand">';
		echo '<h1>Sparko Warehouse — ' . esc_html( $settings['company_name'] ) . '</h1>';
		echo '<p>Multi-warehouse inventory ledger, Kardex & stocktake engine | Date: ' . esc_html( $this->fmt_date( current_time( 'Y-m-d' ) ) ) . '</p>';
		echo '</div>';
		echo '<div class="sparko-no-print">';
		echo '<a class="sparko-btn sparko-btn-primary" href="' . esc_url( admin_url( 'admin.php?page=sparko-warehouse&tab=documents' ) ) . '">+ New Document</a>';
		echo '</div>';
		echo '</div>';

		echo '<nav class="sparko-wh-nav">';
		foreach ( $tabs as $slug => $label ) {
			$url   = admin_url( 'admin.php?page=sparko-warehouse&tab=' . $slug );
			$class = ( $tab === $slug ) ? 'is-active' : '';
			echo '<a class="' . esc_attr( $class ) . '" href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a>';
		}
		echo '</nav>';

		if ( '' !== $this->notice_msg ) {
			$cls = 'err' === $this->notice_type ? 'sparko-notice-err' : 'sparko-notice-ok';
			echo '<div class="sparko-notice ' . esc_attr( $cls ) . '">' . esc_html( $this->notice_msg ) . '</div>';
		}

		switch ( $tab ) {
			case 'items':
				$this->render_items_tab();
				break;
			case 'documents':
				$this->render_documents_tab();
				break;
			case 'warehouses':
				$this->render_warehouses_tab();
				break;
			case 'stocktake':
				$this->render_stocktake_tab();
				break;
			case 'reports':
				$this->render_reports_tab();
				break;
			case 'contacts':
				$this->render_contacts_tab();
				break;
			case 'settings':
				$this->render_settings_tab();
				break;
			default:
				$this->render_dashboard_tab();
				break;
		}

		echo '</div>';
	}

	private function render_dashboard_tab(): void {
		$stats    = $this->inventory->get_dashboard_stats();
		$settings = $this->inventory->get_settings();
		$currency = $settings['currency_label'];

		echo '<div class="sparko-kpi-grid">';
		$kpis = array(
			array( 'Active Items', (string) $stats['total_items'], 'sparko-kpi-navy' ),
			array( 'Low Stock', (string) $stats['low_stock'], 'sparko-kpi-accent' ),
			array( 'Out of Stock', (string) $stats['out_of_stock'], 'sparko-kpi-accent' ),
			array( 'Finalized Today', (string) $stats['today_docs'], 'sparko-kpi-navy' ),
			array( 'Estimated Inventory Value', Sparko_WH_Jalali::format_money( (float) $stats['inventory_value'], $currency ), 'sparko-kpi-navy' ),
		);
		foreach ( $kpis as $kpi ) {
			echo '<div class="sparko-card ' . esc_attr( $kpi[2] ) . '">';
			echo '<div class="sparko-kpi-label">' . esc_html( $kpi[0] ) . '</div>';
			echo '<div class="sparko-kpi-value">' . esc_html( $kpi[1] ) . '</div>';
			echo '</div>';
		}
		echo '</div>';

		echo '<div class="sparko-two-col">';
		echo '<div class="sparko-card"><h3>Recent Ledger Movements</h3>';
		echo '<table class="sparko-wh-table"><thead><tr><th>Document</th><th>Item</th><th>Warehouse</th><th>Delta</th><th>Date</th></tr></thead><tbody>';
		if ( empty( $stats['recent_ledger'] ) ) {
			echo '<tr><td colspan="5">No ledger movements posted yet.</td></tr>';
		} else {
			foreach ( $stats['recent_ledger'] as $row ) {
				$delta = (float) $row->qty_delta;
				$badge = $delta >= 0 ? 'sparko-badge-ok' : 'sparko-badge-warn';
				$sign  = $delta >= 0 ? '+' : '';
				echo '<tr>';
				echo '<td><code>' . esc_html( $row->doc_number ) . '</code></td>';
				echo '<td>' . esc_html( $row->item_name ) . '</td>';
				echo '<td>' . esc_html( $row->warehouse_name ) . '</td>';
				echo '<td><span class="sparko-badge ' . esc_attr( $badge ) . '">' . esc_html( $sign . Sparko_WH_Jalali::format_qty( $delta, (bool) $row->allow_decimal ) . ' ' . $row->unit ) . '</span></td>';
				echo '<td>' . esc_html( $this->fmt_date( $row->doc_date ) ) . '</td>';
				echo '</tr>';
			}
		}
		echo '</tbody></table></div>';

		echo '<div class="sparko-card"><h3>7-Day Inbound vs. Outbound Flow</h3>';
		$max_val = 1.0;
		foreach ( $stats['daily_chart'] as $day ) {
			$max_val = max( $max_val, (float) $day->qty_in, (float) $day->qty_out );
		}
		echo '<div class="sparko-chart-bars">';
		if ( empty( $stats['daily_chart'] ) ) {
			echo '<p>No activity data recorded yet.</p>';
		} else {
			foreach ( $stats['daily_chart'] as $day ) {
				$h_in  = max( 4, (int) round( ( (float) $day->qty_in / $max_val ) * 100 ) );
				$h_out = max( 4, (int) round( ( (float) $day->qty_out / $max_val ) * 100 ) );
				echo '<div class="sparko-chart-day">';
				echo '<div class="sparko-bar-pair">';
				echo '<div class="sparko-bar-in" style="height:' . esc_attr( (string) $h_in ) . 'px" title="In: ' . esc_attr( (string) $day->qty_in ) . '"></div>';
				echo '<div class="sparko-bar-out" style="height:' . esc_attr( (string) $h_out ) . 'px" title="Out: ' . esc_attr( (string) $day->qty_out ) . '"></div>';
				echo '</div>';
				echo '<span>' . esc_html( substr( $this->fmt_date( $day->doc_date ), 5 ) ) . '</span>';
				echo '</div>';
			}
		}
		echo '</div>';
		echo '<p style="font-size:12px;color:#64748b;margin-top:8px;">Navy: Inbound &nbsp;|&nbsp; Orange: Outbound</p>';
		echo '</div>';
		echo '</div>';
	}

	private function render_items_tab(): void {
		$search     = sanitize_text_field( wp_unslash( $_GET['s_item'] ?? '' ) );
		$wh_filter  = (int) ( $_GET['wh'] ?? 0 );
		$show_arch  = ! empty( $_GET['archived'] ) ? 1 : 0;
		$warehouses = $this->inventory->get_warehouses( true );
		$items      = $this->inventory->get_items(
			array(
				'search'       => $search,
				'warehouse_id' => $wh_filter,
				'archived'     => $show_arch,
			)
		);

		echo '<div class="sparko-two-col">';
		echo '<div class="sparko-card"><h3>Add New Item</h3>';
		echo '<form method="post" class="sparko-guard-submit">';
		wp_nonce_field( 'sparko_save_item', 'sparko_nonce' );
		echo '<input type="hidden" name="sparko_action" value="save_item" />';
		echo '<input type="hidden" name="sparko_idem" value="' . esc_attr( wp_generate_uuid4() ) . '" />';
		echo '<div class="sparko-form-grid">';
		echo '<div class="sparko-field"><label>Item Name *</label><input type="text" name="name" required /></div>';
		echo '<div class="sparko-field"><label>Unique SKU *</label><input type="text" name="sku" required placeholder="e.g. SPK-101" /></div>';
		echo '<div class="sparko-field"><label>Barcode</label><input type="text" name="barcode" /></div>';
		echo '<div class="sparko-field"><label>Category</label><input type="text" name="category" value="General" /></div>';
		echo '<div class="sparko-field"><label>Unit</label><select name="unit"><option>pcs</option><option>box</option><option>kg</option><option>m</option><option>L</option></select></div>';
		echo '<div class="sparko-field"><label>Min Stock</label><input type="text" name="min_stock" value="5" /></div>';
		echo '<div class="sparko-field"><label>Unit Cost</label><input type="text" name="unit_cost" value="0" /></div>';
		echo '<div class="sparko-field"><label><input type="checkbox" name="allow_decimal" value="1" /> Allow Decimal Qty</label></div>';
		echo '</div>';
		echo '<button type="submit" class="sparko-btn sparko-btn-primary">Save Item</button>';
		echo '</form></div>';

		echo '<div class="sparko-card"><h3>Bulk CSV Import &amp; Export</h3>';
		echo '<form method="post" enctype="multipart/form-data" class="sparko-guard-submit">';
		wp_nonce_field( 'sparko_import_csv', 'sparko_nonce' );
		echo '<input type="hidden" name="sparko_action" value="import_csv" />';
		echo '<p style="font-size:12px;color:#475569;">CSV columns: <code>SKU, Name, Category, Unit, Min Stock, Initial Qty, Unit Cost</code></p>';
		echo '<div class="sparko-form-grid">';
		echo '<div class="sparko-field"><label>CSV File</label><input type="file" name="csv_file" accept=".csv" required /></div>';
		echo '<div class="sparko-field"><label>Opening Stock Warehouse</label><select name="warehouse_id">';
		foreach ( $warehouses as $wh ) {
			echo '<option value="' . esc_attr( (string) $wh->id ) . '">' . esc_html( $wh->name ) . '</option>';
		}
		echo '</select></div></div>';
		echo '<button type="submit" class="sparko-btn sparko-btn-navy">Import CSV</button> ';
		$export_url = wp_nonce_url( admin_url( 'admin.php?page=sparko-warehouse&sparko_export=items' ), 'sparko_export_csv' );
		echo '<a class="sparko-btn" href="' . esc_url( $export_url ) . '">Export CSV</a>';
		echo '</form></div>';
		echo '</div>';

		echo '<div class="sparko-card">';
		echo '<form method="get" style="display:flex;gap:10px;flex-wrap:wrap;margin-bottom:14px;">';
		echo '<input type="hidden" name="page" value="sparko-warehouse" />';
		echo '<input type="hidden" name="tab" value="items" />';
		echo '<input id="sparko-item-search" type="text" name="s_item" value="' . esc_attr( $search ) . '" placeholder="Search by name, SKU, or barcode (Press /)" style="min-width:260px;" />';
		echo '<select name="wh"><option value="0">All Warehouses</option>';
		foreach ( $warehouses as $wh ) {
			echo '<option value="' . esc_attr( (string) $wh->id ) . '" ' . selected( $wh_filter, (int) $wh->id, false ) . '>' . esc_html( $wh->name ) . '</option>';
		}
		echo '</select>';
		echo '<label style="display:flex;align-items:center;gap:4px;"><input type="checkbox" name="archived" value="1" ' . checked( $show_arch, 1, false ) . ' /> Show Archived</label>';
		echo '<button type="submit" class="sparko-btn">Filter</button>';
		echo '</form>';

		echo '<table class="sparko-wh-table"><thead><tr><th>SKU</th><th>Name</th><th>Category</th><th>On Hand</th><th>Min Stock</th><th>Status</th><th>Actions</th></tr></thead><tbody>';
		if ( empty( $items ) ) {
			echo '<tr><td colspan="7">No items found.</td></tr>';
		} else {
			foreach ( $items as $item ) {
				$qty   = (float) $item->stock_qty;
				$min   = (float) $item->min_stock;
				$badge = $qty <= 0 ? array( 'Out of Stock', 'sparko-badge-danger' ) : ( $min > 0 && $qty <= $min ? array( 'Low Stock', 'sparko-badge-warn' ) : array( 'Healthy', 'sparko-badge-ok' ) );
				echo '<tr>';
				echo '<td><code>' . esc_html( $item->sku ) . '</code></td>';
				echo '<td><strong>' . esc_html( $item->name ) . '</strong>' . ( $item->barcode ? '<br><small style="color:#64748b">Barcode: ' . esc_html( $item->barcode ) . '</small>' : '' ) . '</td>';
				echo '<td>' . esc_html( $item->category ) . '</td>';
				echo '<td>' . esc_html( Sparko_WH_Jalali::format_qty( $qty, (bool) $item->allow_decimal ) . ' ' . $item->unit ) . '</td>';
				echo '<td>' . esc_html( Sparko_WH_Jalali::format_qty( $min, (bool) $item->allow_decimal ) ) . '</td>';
				echo '<td><span class="sparko-badge ' . esc_attr( $badge[1] ) . '">' . esc_html( $badge[0] ) . '</span></td>';
				echo '<td><form method="post" style="display:inline;">';
				wp_nonce_field( 'sparko_archive_item', 'sparko_nonce' );
				echo '<input type="hidden" name="sparko_action" value="archive_item" />';
				echo '<input type="hidden" name="item_id" value="' . esc_attr( (string) $item->id ) . '" />';
				echo '<input type="hidden" name="archive" value="' . ( $show_arch ? '0' : '1' ) . '" />';
				echo '<button type="submit" class="sparko-btn">' . ( $show_arch ? 'Restore' : 'Archive' ) . '</button>';
				echo '</form></td>';
				echo '</tr>';
			}
		}
		echo '</tbody></table></div>';
	}

	private function render_documents_tab(): void {
		$print_id = (int) ( $_GET['print_doc'] ?? 0 );
		if ( $print_id > 0 ) {
			$this->render_printable_document( $print_id );
			return;
		}

		$items      = $this->inventory->get_items( array( 'archived' => 0 ) );
		$warehouses = $this->inventory->get_warehouses( true );
		$contacts   = $this->inventory->get_contacts();
		$docs       = $this->inventory->get_documents( 40 );

		echo '<div class="sparko-card"><h3>Create Inventory Document (Receipt / Issue / Transfer / Return)</h3>';
		echo '<form method="post" class="sparko-guard-submit">';
		wp_nonce_field( 'sparko_create_document', 'sparko_nonce' );
		echo '<input type="hidden" name="sparko_action" value="create_document" />';
		echo '<input type="hidden" name="sparko_idem" value="' . esc_attr( wp_generate_uuid4() ) . '" />';

		echo '<div class="sparko-form-grid">';
		echo '<div class="sparko-field"><label>Document Type</label><select id="sparko-doc-type" name="doc_type">';
		foreach ( Sparko_WH_Inventory::DOC_TYPES as $key => $label ) {
			if ( 'reversal' === $key ) {
				continue;
			}
			echo '<option value="' . esc_attr( $key ) . '">' . esc_html( $label ) . '</option>';
		}
		echo '</select></div>';

		echo '<div class="sparko-field"><label>Source / Primary Warehouse</label><select name="warehouse_id">';
		foreach ( $warehouses as $wh ) {
			echo '<option value="' . esc_attr( (string) $wh->id ) . '">' . esc_html( $wh->name ) . '</option>';
		}
		echo '</select></div>';

		echo '<div class="sparko-field" id="sparko-target-wh-wrap"><label>Destination Warehouse (Transfer)</label><select name="target_warehouse_id"><option value="">— Select —</option>';
		foreach ( $warehouses as $wh ) {
			echo '<option value="' . esc_attr( (string) $wh->id ) . '">' . esc_html( $wh->name ) . '</option>';
		}
		echo '</select></div>';

		echo '<div class="sparko-field"><label>Contact</label><select name="contact_id"><option value="">— Optional —</option>';
		foreach ( $contacts as $ct ) {
			echo '<option value="' . esc_attr( (string) $ct->id ) . '">' . esc_html( $ct->name ) . '</option>';
		}
		echo '</select></div>';

		echo '<div class="sparko-field"><label>Document Date</label><input type="date" name="doc_date" value="' . esc_attr( current_time( 'Y-m-d' ) ) . '" /></div>';
		echo '<div class="sparko-field"><label>Notes / Reference</label><input type="text" name="notes" placeholder="PO number or reference note" /></div>';
		echo '</div>';

		echo '<div id="sparko-doc-lines">';
		echo '<div class="sparko-form-grid sparko-doc-line-row">';
		echo '<div class="sparko-field"><label>Item</label><select name="line_item_id[]">';
		foreach ( $items as $it ) {
			echo '<option value="' . esc_attr( (string) $it->id ) . '">' . esc_html( $it->name . ' (' . $it->sku . ')' ) . '</option>';
		}
		echo '</select></div>';
		echo '<div class="sparko-field"><label>Quantity</label><input type="number" step="any" name="line_qty[]" value="1" required /></div>';
		echo '<div class="sparko-field"><label>Unit Cost</label><input type="number" step="any" name="line_cost[]" value="0" /></div>';
		echo '<div class="sparko-field"><label>Line Note</label><input type="text" name="line_note[]" /></div>';
		echo '</div></div>';

		echo '<div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin-top:10px;">';
		echo '<button type="button" id="sparko-add-line" class="sparko-btn">+ Add Line Item</button>';
		echo '<label><input type="checkbox" name="finalize_now" value="1" checked /> Finalize immediately</label>';
		echo '<button type="submit" class="sparko-btn sparko-btn-primary">Submit Document</button>';
		echo '</div></form></div>';

		echo '<div class="sparko-card"><h3>Document History</h3>';
		echo '<table class="sparko-wh-table"><thead><tr><th>Doc #</th><th>Type</th><th>Warehouse</th><th>Date</th><th>Status</th><th>Actions</th></tr></thead><tbody>';
		foreach ( $docs as $doc ) {
			$status_lbl = Sparko_WH_Inventory::DOC_STATUSES[ $doc->status ] ?? $doc->status;
			$badge      = 'finalized' === $doc->status ? 'sparko-badge-ok' : ( 'reversed' === $doc->status ? 'sparko-badge-danger' : 'sparko-badge-muted' );
			echo '<tr>';
			echo '<td><code>' . esc_html( $doc->doc_number ) . '</code></td>';
			echo '<td>' . esc_html( Sparko_WH_Inventory::DOC_TYPES[ $doc->doc_type ] ?? $doc->doc_type ) . '</td>';
			echo '<td>' . esc_html( $doc->warehouse_name . ( $doc->target_warehouse_name ? ' -> ' . $doc->target_warehouse_name : '' ) ) . '</td>';
			echo '<td>' . esc_html( $this->fmt_date( $doc->doc_date ) ) . '</td>';
			echo '<td><span class="sparko-badge ' . esc_attr( $badge ) . '">' . esc_html( $status_lbl ) . '</span></td>';
			echo '<td>';
			echo '<a class="sparko-btn" href="' . esc_url( admin_url( 'admin.php?page=sparko-warehouse&tab=documents&print_doc=' . $doc->id ) ) . '">Print</a> ';
			if ( 'draft' === $doc->status ) {
				echo '<form method="post" style="display:inline;">';
				wp_nonce_field( 'sparko_finalize_doc', 'sparko_nonce' );
				echo '<input type="hidden" name="sparko_action" value="finalize_document" />';
				echo '<input type="hidden" name="doc_id" value="' . esc_attr( (string) $doc->id ) . '" />';
				echo '<button type="submit" class="sparko-btn sparko-btn-primary">Finalize</button></form>';
			} elseif ( 'finalized' === $doc->status ) {
				echo '<form method="post" style="display:inline;">';
				wp_nonce_field( 'sparko_reverse_doc', 'sparko_nonce' );
				echo '<input type="hidden" name="sparko_action" value="reverse_document" />';
				echo '<input type="hidden" name="doc_id" value="' . esc_attr( (string) $doc->id ) . '" />';
				echo '<input type="hidden" name="reverse_reason" value="Manual reversal" />';
				echo '<button type="submit" class="sparko-btn">Reverse</button></form>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table></div>';
	}

	private function render_printable_document( int $doc_id ): void {
		$bundle = $this->inventory->get_document_with_lines( $doc_id );
		if ( ! $bundle ) {
			echo '<div class="sparko-notice sparko-notice-err">Document not found.</div>';
			return;
		}
		$doc      = $bundle['document'];
		$lines    = $bundle['lines'];
		$settings = $this->inventory->get_settings();

		echo '<div class="sparko-card">';
		echo '<div style="display:flex;justify-content:space-between;align-items:center;border-bottom:2px solid #0f172a;padding-bottom:12px;margin-bottom:16px;">';
		echo '<div><h2 style="margin:0;">' . esc_html( $settings['company_name'] ) . '</h2><p style="margin:4px 0;color:#475569;">' . esc_html( $settings['company_address'] ) . '</p></div>';
		echo '<div><strong>Doc #: ' . esc_html( $doc->doc_number ) . '</strong><br>Date: ' . esc_html( $this->fmt_date( $doc->doc_date ) ) . '<br>Type: ' . esc_html( Sparko_WH_Inventory::DOC_TYPES[ $doc->doc_type ] ?? $doc->doc_type ) . '</div>';
		echo '</div>';
		echo '<table class="sparko-wh-table"><thead><tr><th>SKU</th><th>Item</th><th>Warehouse</th><th>Qty Delta</th><th>Note</th></tr></thead><tbody>';
		foreach ( $lines as $ln ) {
			echo '<tr><td><code>' . esc_html( $ln->sku ) . '</code></td><td>' . esc_html( $ln->item_name ) . '</td><td>' . esc_html( $ln->warehouse_name ) . '</td><td>' . esc_html( Sparko_WH_Jalali::format_qty( (float) $ln->qty_delta, (bool) $ln->allow_decimal ) . ' ' . $ln->unit ) . '</td><td>' . esc_html( $ln->line_note ) . '</td></tr>';
		}
		echo '</tbody></table>';
		echo '<div class="sparko-no-print" style="margin-top:16px;">';
		echo '<button type="button" class="sparko-btn sparko-btn-primary" onclick="window.print()">Print Document</button> ';
		echo '<a class="sparko-btn" href="' . esc_url( admin_url( 'admin.php?page=sparko-warehouse&tab=documents' ) ) . '">Back</a>';
		echo '</div></div>';
	}

	private function render_warehouses_tab(): void {
		$warehouses = $this->inventory->get_warehouses();
		echo '<div class="sparko-two-col">';
		echo '<div class="sparko-card"><h3>Add Warehouse</h3><form method="post" class="sparko-guard-submit">';
		wp_nonce_field( 'sparko_create_warehouse', 'sparko_nonce' );
		echo '<input type="hidden" name="sparko_action" value="create_warehouse" />';
		echo '<div class="sparko-form-grid">';
		echo '<div class="sparko-field"><label>Code *</label><input type="text" name="code" required placeholder="WH-02" /></div>';
		echo '<div class="sparko-field"><label>Name *</label><input type="text" name="name" required /></div>';
		echo '<div class="sparko-field"><label>Manager</label><input type="text" name="manager_name" /></div>';
		echo '<div class="sparko-field"><label>Address</label><input type="text" name="address" /></div>';
		echo '</div><button type="submit" class="sparko-btn sparko-btn-primary">Create Warehouse</button></form></div>';

		echo '<div class="sparko-card"><h3>Warehouses</h3><table class="sparko-wh-table"><thead><tr><th>Code</th><th>Name</th><th>Manager</th><th>Address</th></tr></thead><tbody>';
		foreach ( $warehouses as $wh ) {
			echo '<tr><td><code>' . esc_html( $wh->code ) . '</code></td><td>' . esc_html( $wh->name ) . '</td><td>' . esc_html( $wh->manager_name ) . '</td><td>' . esc_html( $wh->address ) . '</td></tr>';
		}
		echo '</tbody></table></div></div>';
	}

	private function render_stocktake_tab(): void {
		$warehouses = $this->inventory->get_warehouses( true );
		$wh_id      = max( 1, (int) ( $_GET['st_wh'] ?? $warehouses[0]->id ?? 1 ) );
		$items      = $this->inventory->get_items( array( 'warehouse_id' => $wh_id, 'archived' => 0 ) );

		echo '<div class="sparko-card"><h3>Stocktake Count Sheet &amp; Variance Adjustment</h3>';
		echo '<form method="get" style="margin-bottom:14px;"><input type="hidden" name="page" value="sparko-warehouse" /><input type="hidden" name="tab" value="stocktake" />';
		echo '<label>Warehouse: </label><select name="st_wh" onchange="this.form.submit()">';
		foreach ( $warehouses as $wh ) {
			echo '<option value="' . esc_attr( (string) $wh->id ) . '" ' . selected( $wh_id, (int) $wh->id, false ) . '>' . esc_html( $wh->name ) . '</option>';
		}
		echo '</select></form>';

		echo '<form method="post" class="sparko-guard-submit">';
		wp_nonce_field( 'sparko_stocktake', 'sparko_nonce' );
		echo '<input type="hidden" name="sparko_action" value="submit_stocktake" />';
		echo '<input type="hidden" name="warehouse_id" value="' . esc_attr( (string) $wh_id ) . '" />';
		echo '<input type="hidden" name="sparko_idem" value="' . esc_attr( wp_generate_uuid4() ) . '" />';
		echo '<table class="sparko-wh-table"><thead><tr><th>SKU</th><th>Item</th><th>System Stock</th><th>Physical Count</th></tr></thead><tbody>';
		foreach ( $items as $it ) {
			echo '<tr><td><code>' . esc_html( $it->sku ) . '</code></td><td>' . esc_html( $it->name ) . '</td><td>' . esc_html( Sparko_WH_Jalali::format_qty( (float) $it->stock_qty, (bool) $it->allow_decimal ) . ' ' . $it->unit ) . '</td>';
			echo '<td><input type="text" name="counted_qty[' . esc_attr( (string) $it->id ) . ']" placeholder="Leave blank if unchanged" /></td></tr>';
		}
		echo '</tbody></table>';
		echo '<div style="margin-top:12px;display:flex;gap:10px;align-items:center;"><input type="text" name="stocktake_note" value="Periodic stocktake reconciliation" style="min-width:260px;" /><button type="submit" class="sparko-btn sparko-btn-primary">Approve &amp; Post Adjustment</button></div>';
		echo '</form></div>';
	}

	private function render_reports_tab(): void {
		$items      = $this->inventory->get_items( array( 'archived' => 0 ) );
		$warehouses = $this->inventory->get_warehouses( true );
		$item_id    = (int) ( $_GET['k_item'] ?? ( $items[0]->id ?? 0 ) );
		$wh_id      = (int) ( $_GET['k_wh'] ?? 0 );
		$kardex     = $item_id > 0 ? $this->inventory->get_kardex( $item_id, $wh_id ) : array( 'opening_balance' => 0, 'closing_balance' => 0, 'rows' => array() );

		echo '<div class="sparko-card"><h3>Item Kardex Ledger</h3>';
		echo '<form method="get" style="display:flex;gap:10px;flex-wrap:wrap;margin-bottom:14px;">';
		echo '<input type="hidden" name="page" value="sparko-warehouse" /><input type="hidden" name="tab" value="reports" />';
		echo '<select name="k_item">';
		foreach ( $items as $it ) {
			echo '<option value="' . esc_attr( (string) $it->id ) . '" ' . selected( $item_id, (int) $it->id, false ) . '>' . esc_html( $it->name . ' (' . $it->sku . ')' ) . '</option>';
		}
		echo '</select>';
		echo '<select name="k_wh"><option value="0">All Warehouses</option>';
		foreach ( $warehouses as $wh ) {
			echo '<option value="' . esc_attr( (string) $wh->id ) . '" ' . selected( $wh_id, (int) $wh->id, false ) . '>' . esc_html( $wh->name ) . '</option>';
		}
		echo '</select>';
		echo '<button type="submit" class="sparko-btn sparko-btn-navy">View Kardex</button> ';
		echo '<button type="button" class="sparko-btn" onclick="window.print()">Print Report</button>';
		echo '</form>';

		echo '<table class="sparko-wh-table"><thead><tr><th>Date</th><th>Doc #</th><th>Type</th><th>Warehouse</th><th>Delta</th><th>Running Balance</th></tr></thead><tbody>';
		if ( empty( $kardex['rows'] ) ) {
			echo '<tr><td colspan="6">No movements recorded for this item.</td></tr>';
		} else {
			foreach ( $kardex['rows'] as $row ) {
				$delta = (float) $row->qty_delta;
				echo '<tr>';
				echo '<td>' . esc_html( $this->fmt_date( $row->doc_date ) ) . '</td>';
				echo '<td><code>' . esc_html( $row->doc_number ) . '</code></td>';
				echo '<td>' . esc_html( Sparko_WH_Inventory::DOC_TYPES[ $row->doc_type ] ?? $row->doc_type ) . '</td>';
				echo '<td>' . esc_html( $row->warehouse_name ) . '</td>';
				echo '<td>' . esc_html( ( $delta >= 0 ? '+' : '' ) . Sparko_WH_Jalali::format_qty( $delta, true ) ) . '</td>';
				echo '<td><strong>' . esc_html( Sparko_WH_Jalali::format_qty( (float) $row->running_qty, true ) ) . '</strong></td>';
				echo '</tr>';
			}
		}
		echo '</tbody></table></div>';
	}

	private function render_contacts_tab(): void {
		$contacts = $this->inventory->get_contacts();
		echo '<div class="sparko-two-col">';
		echo '<div class="sparko-card"><h3>Add Contact</h3><form method="post" class="sparko-guard-submit">';
		wp_nonce_field( 'sparko_create_contact', 'sparko_nonce' );
		echo '<input type="hidden" name="sparko_action" value="create_contact" />';
		echo '<div class="sparko-form-grid">';
		echo '<div class="sparko-field"><label>Name *</label><input type="text" name="name" required /></div>';
		echo '<div class="sparko-field"><label>Type</label><select name="type"><option value="supplier">Supplier</option><option value="recipient">Recipient</option><option value="both">Both</option></select></div>';
		echo '<div class="sparko-field"><label>Phone</label><input type="text" name="phone" /></div>';
		echo '<div class="sparko-field"><label>Notes</label><input type="text" name="notes" /></div>';
		echo '</div><button type="submit" class="sparko-btn sparko-btn-primary">Save Contact</button></form></div>';

		echo '<div class="sparko-card"><h3>Suppliers &amp; Recipients</h3><table class="sparko-wh-table"><thead><tr><th>Name</th><th>Type</th><th>Phone</th><th>Notes</th></tr></thead><tbody>';
		foreach ( $contacts as $ct ) {
			echo '<tr><td>' . esc_html( $ct->name ) . '</td><td>' . esc_html( ucfirst( $ct->type ) ) . '</td><td>' . esc_html( $ct->phone ) . '</td><td>' . esc_html( $ct->notes ) . '</td></tr>';
		}
		echo '</tbody></table></div></div>';
	}

	private function render_settings_tab(): void {
		$settings   = $this->inventory->get_settings();
		$warehouses = $this->inventory->get_warehouses( true );
		$logs       = $this->inventory->get_audit_logs( 30 );

		echo '<div class="sparko-two-col">';
		echo '<div class="sparko-card"><h3>Organization &amp; System Settings</h3><form method="post">';
		wp_nonce_field( 'sparko_save_settings', 'sparko_nonce' );
		echo '<input type="hidden" name="sparko_action" value="save_settings" />';
		echo '<div class="sparko-form-grid">';
		echo '<div class="sparko-field"><label>Organization Name</label><input type="text" name="company_name" value="' . esc_attr( $settings['company_name'] ) . '" /></div>';
		echo '<div class="sparko-field"><label>Document Prefix</label><input type="text" name="doc_prefix" value="' . esc_attr( $settings['doc_prefix'] ) . '" /></div>';
		echo '<div class="sparko-field"><label>Currency</label><select name="currency_label">';
		foreach ( array( 'USD', 'EUR', 'IRT', 'IRR' ) as $cur ) {
			echo '<option value="' . esc_attr( $cur ) . '" ' . selected( $settings['currency_label'], $cur, false ) . '>' . esc_html( $cur ) . '</option>';
		}
		echo '</select></div>';
		echo '<div class="sparko-field"><label>Calendar Mode</label><select name="calendar_mode"><option value="gregorian" ' . selected( $settings['calendar_mode'], 'gregorian', false ) . '>Gregorian (ISO)</option><option value="jalali" ' . selected( $settings['calendar_mode'], 'jalali', false ) . '>Jalali (Solar Hijri)</option></select></div>';
		echo '<div class="sparko-field"><label>Default WooCommerce Warehouse</label><select name="wc_warehouse_id">';
		foreach ( $warehouses as $wh ) {
			echo '<option value="' . esc_attr( (string) $wh->id ) . '" ' . selected( (int) $settings['wc_warehouse_id'], (int) $wh->id, false ) . '>' . esc_html( $wh->name ) . '</option>';
		}
		echo '</select></div>';
		echo '<div class="sparko-field"><label>Print Header Address</label><input type="text" name="company_address" value="' . esc_attr( $settings['company_address'] ) . '" /></div>';
		echo '</div>';
		echo '<p><label><input type="checkbox" name="allow_negative_stock" value="1" ' . checked( $settings['allow_negative_stock'], 1, false ) . ' /> Allow negative stock (not recommended)</label></p>';
		echo '<p><label><input type="checkbox" name="wc_sync_enabled" value="1" ' . checked( $settings['wc_sync_enabled'], 1, false ) . ' /> Enable automatic WooCommerce order stock sync (matched by SKU)</label></p>';
		echo '<p><label><input type="checkbox" name="delete_data_on_uninstall" value="1" ' . checked( $settings['delete_data_on_uninstall'], 1, false ) . ' /> Remove all Sparko database tables when uninstalling plugin</label></p>';
		echo '<button type="submit" class="sparko-btn sparko-btn-primary">Save Settings</button></form></div>';

		echo '<div class="sparko-card"><h3>Audit Trail</h3>';
		echo '<table class="sparko-wh-table"><thead><tr><th>Action</th><th>Details</th><th>Timestamp</th></tr></thead><tbody>';
		foreach ( $logs as $log ) {
			echo '<tr><td><code>' . esc_html( $log->action ) . '</code></td><td>' . esc_html( $log->details ) . '</td><td>' . esc_html( $this->fmt_date( $log->created_at ) ) . '</td></tr>';
		}
		echo '</tbody></table></div></div>';
	}
}

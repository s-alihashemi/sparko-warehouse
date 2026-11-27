<?php
/**
 * WordPress Admin UI controller for Sparko Warehouse (Persian RTL).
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
			'انبار اسپارکو',
			'انبار اسپارکو',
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
			wp_die( 'دسترسی غیرمجاز' );
		}
		check_admin_referer( 'sparko_export_csv' );

		$items = $this->inventory->get_items( array( 'archived' => 0 ) );
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="sparko-inventory-' . gmdate( 'Y-m-d' ) . '.csv"' );

		$out = fopen( 'php://output', 'w' );
		// UTF-8 BOM ensures Excel opens Persian columns cleanly.
		fwrite( $out, "\xEF\xBB\xBF" );
		fputcsv( $out, array( 'SKU', 'نام کالا', 'دسته‌بندی', 'واحد', 'موجودی فعلی', 'حداقل موجودی', 'قیمت واحد' ) );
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
			$this->set_notice( 'درخواست تکراری نادیده گرفته شد.', 'err' );
			return;
		}

		switch ( $action ) {
			case 'save_item':
				Sparko_WH_Roles::verify_request( Sparko_WH_Roles::CAP_OPERATE, 'sparko_save_item' );
				$res = $this->inventory->create_or_update_item( wp_unslash( $_POST ) );
				$this->handle_result( $res, 'اطلاعات کالا با موفقیت ذخیره شد.' );
				break;

			case 'archive_item':
				Sparko_WH_Roles::verify_request( Sparko_WH_Roles::CAP_OPERATE, 'sparko_archive_item' );
				$this->inventory->toggle_archive_item( (int) ( $_POST['item_id'] ?? 0 ), ! empty( $_POST['archive'] ) );
				$this->set_notice( 'وضعیت بایگانی کالا به‌روزرسانی شد.' );
				break;

			case 'import_csv':
				Sparko_WH_Roles::verify_request( Sparko_WH_Roles::CAP_OPERATE, 'sparko_import_csv' );
				if ( empty( $_FILES['csv_file']['tmp_name'] ) ) {
					$this->set_notice( 'لطفاً یک فایل CSV انتخاب کنید.', 'err' );
					break;
				}
				$wh_id = max( 1, (int) ( $_POST['warehouse_id'] ?? 1 ) );
				$res   = $this->inventory->import_items_csv( $_FILES['csv_file']['tmp_name'], $wh_id );
				$msg   = sprintf( '%s کالا وارد شد.', Sparko_WH_Jalali::to_persian_digits( (string) $res['imported'] ) );
				if ( ! empty( $res['errors'] ) ) {
					$msg .= ' خطاها: ' . implode( ' | ', array_slice( $res['errors'], 0, 3 ) );
				}
				$this->set_notice( $msg, empty( $res['errors'] ) ? 'ok' : 'err' );
				break;

			case 'create_warehouse':
				Sparko_WH_Roles::verify_request( Sparko_WH_Roles::CAP_SETTINGS, 'sparko_create_warehouse' );
				$res = $this->inventory->create_warehouse( wp_unslash( $_POST ) );
				$this->handle_result( $res, 'انبار جدید با موفقیت ثبت شد.' );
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
				$this->handle_result( $res, $finalize ? 'سند با موفقیت ثبت قطعی شد.' : 'پیش‌نویس سند ایجاد شد.' );
				break;

			case 'finalize_document':
				Sparko_WH_Roles::verify_request( Sparko_WH_Roles::CAP_FINALIZE, 'sparko_finalize_doc' );
				$res = $this->inventory->finalize_document( (int) ( $_POST['doc_id'] ?? 0 ) );
				$this->handle_result( $res, 'سند با موفقیت قطعی شد.' );
				break;

			case 'reverse_document':
				Sparko_WH_Roles::verify_request( Sparko_WH_Roles::CAP_FINALIZE, 'sparko_reverse_doc' );
				$reason = sanitize_text_field( wp_unslash( $_POST['reverse_reason'] ?? 'اصلاح سند' ) );
				$res    = $this->inventory->reverse_document( (int) ( $_POST['doc_id'] ?? 0 ), $reason );
				$this->handle_result( $res, 'سند معکوس اصلاحی صادر و ثبت شد.' );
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
							'line_note' => 'مغایرت شمارش انبارگردانی',
						);
					}
				}
				if ( empty( $lines ) ) {
					$this->set_notice( 'هیچ مغایرتی برای تعدیل یافت نشد.' );
					break;
				}
				$res = $this->inventory->create_document(
					array(
						'doc_type'     => 'adjustment',
						'warehouse_id' => $wh_id,
						'doc_date'     => current_time( 'Y-m-d' ),
						'notes'        => sanitize_text_field( wp_unslash( $_POST['stocktake_note'] ?? 'تعدیل انبارگردانی' ) ),
						'lines'        => $lines,
						'finalize'     => true,
					)
				);
				$this->handle_result( $res, 'سند تعدیل انبارگردانی با موفقیت ثبت شد.' );
				break;

			case 'create_contact':
				Sparko_WH_Roles::verify_request( Sparko_WH_Roles::CAP_OPERATE, 'sparko_create_contact' );
				$res = $this->inventory->create_contact( wp_unslash( $_POST ) );
				$this->handle_result( $res, 'طرف حساب جدید ثبت شد.' );
				break;

			case 'save_settings':
				Sparko_WH_Roles::verify_request( Sparko_WH_Roles::CAP_SETTINGS, 'sparko_save_settings' );
				$this->inventory->save_settings( wp_unslash( $_POST ) );
				$this->set_notice( 'تنظیمات افزونه ذخیره شد.' );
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

	public function render_page(): void {
		$this->handle_post_actions();

		$tab      = sanitize_key( $_GET['tab'] ?? 'dashboard' );
		$settings = $this->inventory->get_settings();
		$tabs     = array(
			'dashboard'  => 'داشبورد',
			'items'      => 'کالاها',
			'documents'  => 'اسناد و گردش',
			'warehouses' => 'انبارها',
			'stocktake'  => 'انبارگردانی',
			'reports'    => 'گزارش و کاردکس',
			'contacts'   => 'طرف‌های تجاری',
			'settings'   => 'تنظیمات و وقایع',
		);

		echo '<div class="wrap sparko-wh-wrap">';
		echo '<div class="sparko-wh-header">';
		echo '<div class="sparko-wh-brand">';
		echo '<h1>انبار اسپارکو — ' . esc_html( $settings['company_name'] ) . '</h1>';
		echo '<p>سامانه یکپارچه مدیریت کالا، اسناد انبار، کاردکس و انبارگردانی | امروز: ' . esc_html( Sparko_WH_Jalali::format_date( current_time( 'Y-m-d' ) ) ) . '</p>';
		echo '</div>';
		echo '<div class="sparko-no-print">';
		echo '<a class="sparko-btn sparko-btn-primary" href="' . esc_url( admin_url( 'admin.php?page=sparko-warehouse&tab=documents' ) ) . '">+ ثبت سند جدید</a>';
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
			array( 'کل اقلام فعال', Sparko_WH_Jalali::to_persian_digits( (string) $stats['total_items'] ), 'sparko-kpi-navy' ),
			array( 'اقلام کم‌موجود', Sparko_WH_Jalali::to_persian_digits( (string) $stats['low_stock'] ), 'sparko-kpi-accent' ),
			array( 'اقلام ناموجود', Sparko_WH_Jalali::to_persian_digits( (string) $stats['out_of_stock'] ), 'sparko-kpi-accent' ),
			array( 'اسناد قطعی امروز', Sparko_WH_Jalali::to_persian_digits( (string) $stats['today_docs'] ), 'sparko-kpi-navy' ),
			array( 'ارزش برآوردی موجودی', Sparko_WH_Jalali::format_money( (float) $stats['inventory_value'], $currency ), 'sparko-kpi-navy' ),
		);
		foreach ( $kpis as $kpi ) {
			echo '<div class="sparko-card ' . esc_attr( $kpi[2] ) . '">';
			echo '<div class="sparko-kpi-label">' . esc_html( $kpi[0] ) . '</div>';
			echo '<div class="sparko-kpi-value">' . esc_html( $kpi[1] ) . '</div>';
			echo '</div>';
		}
		echo '</div>';

		echo '<div class="sparko-two-col">';
		echo '<div class="sparko-card"><h3>آخرین گردش‌های ثبت‌شده</h3>';
		echo '<table class="sparko-wh-table"><thead><tr><th>سند</th><th>کالا</th><th>انبار</th><th>مقدار</th><th>تاریخ</th></tr></thead><tbody>';
		if ( empty( $stats['recent_ledger'] ) ) {
			echo '<tr><td colspan="5">هنوز گردشی ثبت نشده است.</td></tr>';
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
				echo '<td>' . esc_html( Sparko_WH_Jalali::format_date( $row->doc_date ) ) . '</td>';
				echo '</tr>';
			}
		}
		echo '</tbody></table></div>';

		echo '<div class="sparko-card"><h3>نمودار ورود و خروج ۷ روز اخیر</h3>';
		$max_val = 1.0;
		foreach ( $stats['daily_chart'] as $day ) {
			$max_val = max( $max_val, (float) $day->qty_in, (float) $day->qty_out );
		}
		echo '<div class="sparko-chart-bars">';
		if ( empty( $stats['daily_chart'] ) ) {
			echo '<p>داده‌ای برای نمایش نمودار موجود نیست.</p>';
		} else {
			foreach ( $stats['daily_chart'] as $day ) {
				$h_in  = max( 4, (int) round( ( (float) $day->qty_in / $max_val ) * 100 ) );
				$h_out = max( 4, (int) round( ( (float) $day->qty_out / $max_val ) * 100 ) );
				echo '<div class="sparko-chart-day">';
				echo '<div class="sparko-bar-pair">';
				echo '<div class="sparko-bar-in" style="height:' . esc_attr( (string) $h_in ) . 'px" title="ورود: ' . esc_attr( (string) $day->qty_in ) . '"></div>';
				echo '<div class="sparko-bar-out" style="height:' . esc_attr( (string) $h_out ) . 'px" title="خروج: ' . esc_attr( (string) $day->qty_out ) . '"></div>';
				echo '</div>';
				echo '<span>' . esc_html( substr( Sparko_WH_Jalali::format_date( $day->doc_date ), 5 ) ) . '</span>';
				echo '</div>';
			}
		}
		echo '</div>';
		echo '<p style="font-size:12px;color:#64748b;margin-top:8px;">آبی: ورود کالا &nbsp;|&nbsp; نارنجی: خروج کالا</p>';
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
		echo '<div class="sparko-card"><h3>ثبت کالای جدید</h3>';
		echo '<form method="post" class="sparko-guard-submit">';
		wp_nonce_field( 'sparko_save_item', 'sparko_nonce' );
		echo '<input type="hidden" name="sparko_action" value="save_item" />';
		echo '<input type="hidden" name="sparko_idem" value="' . esc_attr( wp_generate_uuid4() ) . '" />';
		echo '<div class="sparko-form-grid">';
		echo '<div class="sparko-field"><label>نام کالا *</label><input type="text" name="name" required /></div>';
		echo '<div class="sparko-field"><label>کد یکتا (SKU) *</label><input type="text" name="sku" required placeholder="مثال: SPK-101" /></div>';
		echo '<div class="sparko-field"><label>بارکد</label><input type="text" name="barcode" /></div>';
		echo '<div class="sparko-field"><label>دسته‌بندی</label><input type="text" name="category" value="عمومی" /></div>';
		echo '<div class="sparko-field"><label>واحد</label><select name="unit"><option>عدد</option><option>بسته</option><option>کیلوگرم</option><option>متر</option><option>لیتر</option></select></div>';
		echo '<div class="sparko-field"><label>حداقل موجودی</label><input type="text" name="min_stock" value="5" /></div>';
		echo '<div class="sparko-field"><label>قیمت واحد</label><input type="text" name="unit_cost" value="0" /></div>';
		echo '<div class="sparko-field"><label><input type="checkbox" name="allow_decimal" value="1" /> مجاز به مقدار اعشاری</label></div>';
		echo '</div>';
		echo '<button type="submit" class="sparko-btn sparko-btn-primary">ذخیره کالا</button>';
		echo '</form></div>';

		echo '<div class="sparko-card"><h3>ورود / خروجی گروهی CSV</h3>';
		echo '<form method="post" enctype="multipart/form-data" class="sparko-guard-submit">';
		wp_nonce_field( 'sparko_import_csv', 'sparko_nonce' );
		echo '<input type="hidden" name="sparko_action" value="import_csv" />';
		echo '<p style="font-size:12px;color:#475569;">ستون‌های CSV: <code>SKU, نام کالا, دسته‌بندی, واحد, حداقل موجودی, موجودی اولیه, قیمت</code></p>';
		echo '<div class="sparko-form-grid">';
		echo '<div class="sparko-field"><label>فایل CSV</label><input type="file" name="csv_file" accept=".csv" required /></div>';
		echo '<div class="sparko-field"><label>انبار مقصد موجودی اولیه</label><select name="warehouse_id">';
		foreach ( $warehouses as $wh ) {
			echo '<option value="' . esc_attr( (string) $wh->id ) . '">' . esc_html( $wh->name ) . '</option>';
		}
		echo '</select></div></div>';
		echo '<button type="submit" class="sparko-btn sparko-btn-navy">ورود از CSV</button> ';
		$export_url = wp_nonce_url( admin_url( 'admin.php?page=sparko-warehouse&sparko_export=items' ), 'sparko_export_csv' );
		echo '<a class="sparko-btn" href="' . esc_url( $export_url ) . '">خروجی CSV اکسل</a>';
		echo '</form></div>';
		echo '</div>';

		echo '<div class="sparko-card">';
		echo '<form method="get" style="display:flex;gap:10px;flex-wrap:wrap;margin-bottom:14px;">';
		echo '<input type="hidden" name="page" value="sparko-warehouse" />';
		echo '<input type="hidden" name="tab" value="items" />';
		echo '<input id="sparko-item-search" type="text" name="s_item" value="' . esc_attr( $search ) . '" placeholder="جست‌وجو با نام، SKU یا بارکد (کلید /)" style="min-width:260px;" />';
		echo '<select name="wh"><option value="0">همه انبارها</option>';
		foreach ( $warehouses as $wh ) {
			echo '<option value="' . esc_attr( (string) $wh->id ) . '" ' . selected( $wh_filter, (int) $wh->id, false ) . '>' . esc_html( $wh->name ) . '</option>';
		}
		echo '</select>';
		echo '<label style="display:flex;align-items:center;gap:4px;"><input type="checkbox" name="archived" value="1" ' . checked( $show_arch, 1, false ) . ' /> نمایش بایگانی‌شده‌ها</label>';
		echo '<button type="submit" class="sparko-btn">فیلتر</button>';
		echo '</form>';

		echo '<table class="sparko-wh-table"><thead><tr><th>SKU</th><th>نام کالا</th><th>دسته</th><th>موجودی</th><th>حداقل</th><th>وضعیت</th><th>عملیات</th></tr></thead><tbody>';
		if ( empty( $items ) ) {
			echo '<tr><td colspan="7">کالایی یافت نشد.</td></tr>';
		} else {
			foreach ( $items as $item ) {
				$qty   = (float) $item->stock_qty;
				$min   = (float) $item->min_stock;
				$badge = $qty <= 0 ? array( 'ناموجود', 'sparko-badge-danger' ) : ( $min > 0 && $qty <= $min ? array( 'کم‌موجود', 'sparko-badge-warn' ) : array( 'مطلوب', 'sparko-badge-ok' ) );
				echo '<tr>';
				echo '<td><code>' . esc_html( $item->sku ) . '</code></td>';
				echo '<td><strong>' . esc_html( $item->name ) . '</strong>' . ( $item->barcode ? '<br><small style="color:#64748b">بارکد: ' . esc_html( $item->barcode ) . '</small>' : '' ) . '</td>';
				echo '<td>' . esc_html( $item->category ) . '</td>';
				echo '<td>' . esc_html( Sparko_WH_Jalali::format_qty( $qty, (bool) $item->allow_decimal ) . ' ' . $item->unit ) . '</td>';
				echo '<td>' . esc_html( Sparko_WH_Jalali::format_qty( $min, (bool) $item->allow_decimal ) ) . '</td>';
				echo '<td><span class="sparko-badge ' . esc_attr( $badge[1] ) . '">' . esc_html( $badge[0] ) . '</span></td>';
				echo '<td><form method="post" style="display:inline;">';
				wp_nonce_field( 'sparko_archive_item', 'sparko_nonce' );
				echo '<input type="hidden" name="sparko_action" value="archive_item" />';
				echo '<input type="hidden" name="item_id" value="' . esc_attr( (string) $item->id ) . '" />';
				echo '<input type="hidden" name="archive" value="' . ( $show_arch ? '0' : '1' ) . '" />';
				echo '<button type="submit" class="sparko-btn">' . ( $show_arch ? 'بازگردانی' : 'بایگانی' ) . '</button>';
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

		echo '<div class="sparko-card"><h3>صدور سند انبار (ورود / خروج / انتقال / برگشت)</h3>';
		echo '<form method="post" class="sparko-guard-submit">';
		wp_nonce_field( 'sparko_create_document', 'sparko_nonce' );
		echo '<input type="hidden" name="sparko_action" value="create_document" />';
		echo '<input type="hidden" name="sparko_idem" value="' . esc_attr( wp_generate_uuid4() ) . '" />';

		echo '<div class="sparko-form-grid">';
		echo '<div class="sparko-field"><label>نوع سند</label><select id="sparko-doc-type" name="doc_type">';
		foreach ( Sparko_WH_Inventory::DOC_TYPES as $key => $label ) {
			if ( 'reversal' === $key ) {
				continue;
			}
			echo '<option value="' . esc_attr( $key ) . '">' . esc_html( $label ) . '</option>';
		}
		echo '</select></div>';

		echo '<div class="sparko-field"><label>انبار مبدأ / اصلی</label><select name="warehouse_id">';
		foreach ( $warehouses as $wh ) {
			echo '<option value="' . esc_attr( (string) $wh->id ) . '">' . esc_html( $wh->name ) . '</option>';
		}
		echo '</select></div>';

		echo '<div class="sparko-field" id="sparko-target-wh-wrap"><label>انبار مقصد (انتقال)</label><select name="target_warehouse_id"><option value="">— انتخاب —</option>';
		foreach ( $warehouses as $wh ) {
			echo '<option value="' . esc_attr( (string) $wh->id ) . '">' . esc_html( $wh->name ) . '</option>';
		}
		echo '</select></div>';

		echo '<div class="sparko-field"><label>طرف حساب</label><select name="contact_id"><option value="">— بدون طرف حساب —</option>';
		foreach ( $contacts as $ct ) {
			echo '<option value="' . esc_attr( (string) $ct->id ) . '">' . esc_html( $ct->name ) . '</option>';
		}
		echo '</select></div>';

		echo '<div class="sparko-field"><label>تاریخ سند</label><input type="date" name="doc_date" value="' . esc_attr( current_time( 'Y-m-d' ) ) . '" /></div>';
		echo '<div class="sparko-field"><label>توضیحات سند</label><input type="text" name="notes" placeholder="شرح یا شماره فاکتور مرجع" /></div>';
		echo '</div>';

		echo '<div id="sparko-doc-lines">';
		echo '<div class="sparko-form-grid sparko-doc-line-row">';
		echo '<div class="sparko-field"><label>کالا</label><select name="line_item_id[]">';
		foreach ( $items as $it ) {
			echo '<option value="' . esc_attr( (string) $it->id ) . '">' . esc_html( $it->name . ' (' . $it->sku . ')' ) . '</option>';
		}
		echo '</select></div>';
		echo '<div class="sparko-field"><label>مقدار</label><input type="number" step="any" name="line_qty[]" value="1" required /></div>';
		echo '<div class="sparko-field"><label>بهای واحد</label><input type="number" step="any" name="line_cost[]" value="0" /></div>';
		echo '<div class="sparko-field"><label>شرح ردیف</label><input type="text" name="line_note[]" /></div>';
		echo '</div></div>';

		echo '<div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin-top:10px;">';
		echo '<button type="button" id="sparko-add-line" class="sparko-btn">+ افزودن ردیف کالا</button>';
		echo '<label><input type="checkbox" name="finalize_now" value="1" checked /> ثبت قطعی بلافاصله انجام شود</label>';
		echo '<button type="submit" class="sparko-btn sparko-btn-primary">ثبت سند</button>';
		echo '</div></form></div>';

		echo '<div class="sparko-card"><h3>فهرست اسناد انبار</h3>';
		echo '<table class="sparko-wh-table"><thead><tr><th>شماره سند</th><th>نوع</th><th>انبار</th><th>تاریخ شمسی</th><th>وضعیت</th><th>عملیات</th></tr></thead><tbody>';
		foreach ( $docs as $doc ) {
			$status_lbl = Sparko_WH_Inventory::DOC_STATUSES[ $doc->status ] ?? $doc->status;
			$badge      = 'finalized' === $doc->status ? 'sparko-badge-ok' : ( 'reversed' === $doc->status ? 'sparko-badge-danger' : 'sparko-badge-muted' );
			echo '<tr>';
			echo '<td><code>' . esc_html( $doc->doc_number ) . '</code></td>';
			echo '<td>' . esc_html( Sparko_WH_Inventory::DOC_TYPES[ $doc->doc_type ] ?? $doc->doc_type ) . '</td>';
			echo '<td>' . esc_html( $doc->warehouse_name . ( $doc->target_warehouse_name ? ' ← ' . $doc->target_warehouse_name : '' ) ) . '</td>';
			echo '<td>' . esc_html( Sparko_WH_Jalali::format_date( $doc->doc_date ) ) . '</td>';
			echo '<td><span class="sparko-badge ' . esc_attr( $badge ) . '">' . esc_html( $status_lbl ) . '</span></td>';
			echo '<td>';
			echo '<a class="sparko-btn" href="' . esc_url( admin_url( 'admin.php?page=sparko-warehouse&tab=documents&print_doc=' . $doc->id ) ) . '">چاپ</a> ';
			if ( 'draft' === $doc->status ) {
				echo '<form method="post" style="display:inline;">';
				wp_nonce_field( 'sparko_finalize_doc', 'sparko_nonce' );
				echo '<input type="hidden" name="sparko_action" value="finalize_document" />';
				echo '<input type="hidden" name="doc_id" value="' . esc_attr( (string) $doc->id ) . '" />';
				echo '<button type="submit" class="sparko-btn sparko-btn-primary">ثبت قطعی</button></form>';
			} elseif ( 'finalized' === $doc->status ) {
				echo '<form method="post" style="display:inline;">';
				wp_nonce_field( 'sparko_reverse_doc', 'sparko_nonce' );
				echo '<input type="hidden" name="sparko_action" value="reverse_document" />';
				echo '<input type="hidden" name="doc_id" value="' . esc_attr( (string) $doc->id ) . '" />';
				echo '<input type="hidden" name="reverse_reason" value="اصلاح سیستمی" />';
				echo '<button type="submit" class="sparko-btn">سند معکوس</button></form>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table></div>';
	}

	private function render_printable_document( int $doc_id ): void {
		$bundle = $this->inventory->get_document_with_lines( $doc_id );
		if ( ! $bundle ) {
			echo '<div class="sparko-notice sparko-notice-err">سند یافت نشد.</div>';
			return;
		}
		$doc      = $bundle['document'];
		$lines    = $bundle['lines'];
		$settings = $this->inventory->get_settings();

		echo '<div class="sparko-card">';
		echo '<div style="display:flex;justify-content:space-between;align-items:center;border-bottom:2px solid #0f172a;padding-bottom:12px;margin-bottom:16px;">';
		echo '<div><h2 style="margin:0;">' . esc_html( $settings['company_name'] ) . '</h2><p style="margin:4px 0;color:#475569;">' . esc_html( $settings['company_address'] ) . '</p></div>';
		echo '<div style="text-align:left;"><strong>شماره سند: ' . esc_html( $doc->doc_number ) . '</strong><br>تاریخ: ' . esc_html( Sparko_WH_Jalali::format_date( $doc->doc_date ) ) . '<br>نوع: ' . esc_html( Sparko_WH_Inventory::DOC_TYPES[ $doc->doc_type ] ?? $doc->doc_type ) . '</div>';
		echo '</div>';
		echo '<table class="sparko-wh-table"><thead><tr><th>کد کالا</th><th>نام کالا</th><th>انبار</th><th>تغییر موجودی</th><th>شرح</th></tr></thead><tbody>';
		foreach ( $lines as $ln ) {
			echo '<tr><td><code>' . esc_html( $ln->sku ) . '</code></td><td>' . esc_html( $ln->item_name ) . '</td><td>' . esc_html( $ln->warehouse_name ) . '</td><td>' . esc_html( Sparko_WH_Jalali::format_qty( (float) $ln->qty_delta, (bool) $ln->allow_decimal ) . ' ' . $ln->unit ) . '</td><td>' . esc_html( $ln->line_note ) . '</td></tr>';
		}
		echo '</tbody></table>';
		echo '<div class="sparko-no-print" style="margin-top:16px;">';
		echo '<button type="button" class="sparko-btn sparko-btn-primary" onclick="window.print()">چاپ سند</button> ';
		echo '<a class="sparko-btn" href="' . esc_url( admin_url( 'admin.php?page=sparko-warehouse&tab=documents' ) ) . '">بازگشت</a>';
		echo '</div></div>';
	}

	private function render_warehouses_tab(): void {
		$warehouses = $this->inventory->get_warehouses();
		echo '<div class="sparko-two-col">';
		echo '<div class="sparko-card"><h3>افزودن انبار جدید</h3><form method="post" class="sparko-guard-submit">';
		wp_nonce_field( 'sparko_create_warehouse', 'sparko_nonce' );
		echo '<input type="hidden" name="sparko_action" value="create_warehouse" />';
		echo '<div class="sparko-form-grid">';
		echo '<div class="sparko-field"><label>کد انبار *</label><input type="text" name="code" required placeholder="WH-02" /></div>';
		echo '<div class="sparko-field"><label>نام انبار *</label><input type="text" name="name" required /></div>';
		echo '<div class="sparko-field"><label>مسئول انبار</label><input type="text" name="manager_name" /></div>';
		echo '<div class="sparko-field"><label>نشانی</label><input type="text" name="address" /></div>';
		echo '</div><button type="submit" class="sparko-btn sparko-btn-primary">ثبت انبار</button></form></div>';

		echo '<div class="sparko-card"><h3>فهرست انبارها</h3><table class="sparko-wh-table"><thead><tr><th>کد</th><th>نام</th><th>مسئول</th><th>نشانی</th></tr></thead><tbody>';
		foreach ( $warehouses as $wh ) {
			echo '<tr><td><code>' . esc_html( $wh->code ) . '</code></td><td>' . esc_html( $wh->name ) . '</td><td>' . esc_html( $wh->manager_name ) . '</td><td>' . esc_html( $wh->address ) . '</td></tr>';
		}
		echo '</tbody></table></div></div>';
	}

	private function render_stocktake_tab(): void {
		$warehouses = $this->inventory->get_warehouses( true );
		$wh_id      = max( 1, (int) ( $_GET['st_wh'] ?? $warehouses[0]->id ?? 1 ) );
		$items      = $this->inventory->get_items( array( 'warehouse_id' => $wh_id, 'archived' => 0 ) );

		echo '<div class="sparko-card"><h3>برگه انبارگردانی و تعدیل موجودی</h3>';
		echo '<form method="get" style="margin-bottom:14px;"><input type="hidden" name="page" value="sparko-warehouse" /><input type="hidden" name="tab" value="stocktake" />';
		echo '<label>انتخاب انبار: </label><select name="st_wh" onchange="this.form.submit()">';
		foreach ( $warehouses as $wh ) {
			echo '<option value="' . esc_attr( (string) $wh->id ) . '" ' . selected( $wh_id, (int) $wh->id, false ) . '>' . esc_html( $wh->name ) . '</option>';
		}
		echo '</select></form>';

		echo '<form method="post" class="sparko-guard-submit">';
		wp_nonce_field( 'sparko_stocktake', 'sparko_nonce' );
		echo '<input type="hidden" name="sparko_action" value="submit_stocktake" />';
		echo '<input type="hidden" name="warehouse_id" value="' . esc_attr( (string) $wh_id ) . '" />';
		echo '<input type="hidden" name="sparko_idem" value="' . esc_attr( wp_generate_uuid4() ) . '" />';
		echo '<table class="sparko-wh-table"><thead><tr><th>SKU</th><th>کالا</th><th>موجودی سیستم</th><th>مقدار شمارش‌شده</th></tr></thead><tbody>';
		foreach ( $items as $it ) {
			echo '<tr><td><code>' . esc_html( $it->sku ) . '</code></td><td>' . esc_html( $it->name ) . '</td><td>' . esc_html( Sparko_WH_Jalali::format_qty( (float) $it->stock_qty, (bool) $it->allow_decimal ) . ' ' . $it->unit ) . '</td>';
			echo '<td><input type="text" name="counted_qty[' . esc_attr( (string) $it->id ) . ']" placeholder="در صورت تغییر وارد کنید" /></td></tr>';
		}
		echo '</tbody></table>';
		echo '<div style="margin-top:12px;display:flex;gap:10px;align-items:center;"><input type="text" name="stocktake_note" value="تعدیل دوره انبارگردانی" style="min-width:260px;" /><button type="submit" class="sparko-btn sparko-btn-primary">تأیید و ثبت سند تعدیل</button></div>';
		echo '</form></div>';
	}

	private function render_reports_tab(): void {
		$items      = $this->inventory->get_items( array( 'archived' => 0 ) );
		$warehouses = $this->inventory->get_warehouses( true );
		$item_id    = (int) ( $_GET['k_item'] ?? ( $items[0]->id ?? 0 ) );
		$wh_id      = (int) ( $_GET['k_wh'] ?? 0 );
		$kardex     = $item_id > 0 ? $this->inventory->get_kardex( $item_id, $wh_id ) : array( 'opening_balance' => 0, 'closing_balance' => 0, 'rows' => array() );

		echo '<div class="sparko-card"><h3>کاردکس گردش کالا</h3>';
		echo '<form method="get" style="display:flex;gap:10px;flex-wrap:wrap;margin-bottom:14px;">';
		echo '<input type="hidden" name="page" value="sparko-warehouse" /><input type="hidden" name="tab" value="reports" />';
		echo '<select name="k_item">';
		foreach ( $items as $it ) {
			echo '<option value="' . esc_attr( (string) $it->id ) . '" ' . selected( $item_id, (int) $it->id, false ) . '>' . esc_html( $it->name . ' (' . $it->sku . ')' ) . '</option>';
		}
		echo '</select>';
		echo '<select name="k_wh"><option value="0">همه انبارها</option>';
		foreach ( $warehouses as $wh ) {
			echo '<option value="' . esc_attr( (string) $wh->id ) . '" ' . selected( $wh_id, (int) $wh->id, false ) . '>' . esc_html( $wh->name ) . '</option>';
		}
		echo '</select>';
		echo '<button type="submit" class="sparko-btn sparko-btn-navy">نمایش کاردکس</button> ';
		echo '<button type="button" class="sparko-btn" onclick="window.print()">چاپ گزارش</button>';
		echo '</form>';

		echo '<table class="sparko-wh-table"><thead><tr><th>تاریخ شمسی</th><th>شماره سند</th><th>نوع</th><th>انبار</th><th>ورود / خروج</th><th>مانده لحظه‌ای</th></tr></thead><tbody>';
		if ( empty( $kardex['rows'] ) ) {
			echo '<tr><td colspan="6">گردشی برای این کالا ثبت نشده است.</td></tr>';
		} else {
			foreach ( $kardex['rows'] as $row ) {
				$delta = (float) $row->qty_delta;
				echo '<tr>';
				echo '<td>' . esc_html( Sparko_WH_Jalali::format_date( $row->doc_date ) ) . '</td>';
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
		echo '<div class="sparko-card"><h3>افزودن طرف حساب</h3><form method="post" class="sparko-guard-submit">';
		wp_nonce_field( 'sparko_create_contact', 'sparko_nonce' );
		echo '<input type="hidden" name="sparko_action" value="create_contact" />';
		echo '<div class="sparko-form-grid">';
		echo '<div class="sparko-field"><label>نام *</label><input type="text" name="name" required /></div>';
		echo '<div class="sparko-field"><label>نوع</label><select name="type"><option value="supplier">تأمین‌کننده</option><option value="recipient">تحویل‌گیرنده</option><option value="both">هر دو</option></select></div>';
		echo '<div class="sparko-field"><label>تلفن</label><input type="text" name="phone" /></div>';
		echo '<div class="sparko-field"><label>توضیحات</label><input type="text" name="notes" /></div>';
		echo '</div><button type="submit" class="sparko-btn sparko-btn-primary">ذخیره طرف حساب</button></form></div>';

		echo '<div class="sparko-card"><h3>دفتر طرف‌های تجاری</h3><table class="sparko-wh-table"><thead><tr><th>نام</th><th>نوع</th><th>تماس</th><th>توضیحات</th></tr></thead><tbody>';
		foreach ( $contacts as $ct ) {
			$lbl = 'supplier' === $ct->type ? 'تأمین‌کننده' : ( 'recipient' === $ct->type ? 'تحویل‌گیرنده' : 'مشترک' );
			echo '<tr><td>' . esc_html( $ct->name ) . '</td><td>' . esc_html( $lbl ) . '</td><td>' . esc_html( $ct->phone ) . '</td><td>' . esc_html( $ct->notes ) . '</td></tr>';
		}
		echo '</tbody></table></div></div>';
	}

	private function render_settings_tab(): void {
		$settings   = $this->inventory->get_settings();
		$warehouses = $this->inventory->get_warehouses( true );
		$logs       = $this->inventory->get_audit_logs( 30 );

		echo '<div class="sparko-two-col">';
		echo '<div class="sparko-card"><h3>تنظیمات مجموعه و چاپ</h3><form method="post">';
		wp_nonce_field( 'sparko_save_settings', 'sparko_nonce' );
		echo '<input type="hidden" name="sparko_action" value="save_settings" />';
		echo '<div class="sparko-form-grid">';
		echo '<div class="sparko-field"><label>نام مجموعه</label><input type="text" name="company_name" value="' . esc_attr( $settings['company_name'] ) . '" /></div>';
		echo '<div class="sparko-field"><label>پیشوند شماره اسناد</label><input type="text" name="doc_prefix" value="' . esc_attr( $settings['doc_prefix'] ) . '" /></div>';
		echo '<div class="sparko-field"><label>واحد پول نمایشی</label><select name="currency_label"><option value="تومان" ' . selected( $settings['currency_label'], 'تومان', false ) . '>تومان</option><option value="ریال" ' . selected( $settings['currency_label'], 'ریال', false ) . '>ریال</option></select></div>';
		echo '<div class="sparko-field"><label>انبار پیش‌فرض ووکامرس</label><select name="wc_warehouse_id">';
		foreach ( $warehouses as $wh ) {
			echo '<option value="' . esc_attr( (string) $wh->id ) . '" ' . selected( (int) $settings['wc_warehouse_id'], (int) $wh->id, false ) . '>' . esc_html( $wh->name ) . '</option>';
		}
		echo '</select></div>';
		echo '<div class="sparko-field"><label>نشانی سربرگ چاپ</label><input type="text" name="company_address" value="' . esc_attr( $settings['company_address'] ) . '" /></div>';
		echo '</div>';
		echo '<p><label><input type="checkbox" name="allow_negative_stock" value="1" ' . checked( $settings['allow_negative_stock'], 1, false ) . ' /> اجازه موجودی منفی (توصیه نمی‌شود)</label></p>';
		echo '<p><label><input type="checkbox" name="wc_sync_enabled" value="1" ' . checked( $settings['wc_sync_enabled'], 1, false ) . ' /> فعال‌سازی همگام‌سازی خودکار سفارش‌های ووکامرس (بر اساس SKU)</label></p>';
		echo '<p><label><input type="checkbox" name="delete_data_on_uninstall" value="1" ' . checked( $settings['delete_data_on_uninstall'], 1, false ) . ' /> حذف کامل جدول‌ها و داده‌ها هنگام حذف افزونه (Uninstall)</label></p>';
		echo '<button type="submit" class="sparko-btn sparko-btn-primary">ذخیره تنظیمات</button></form></div>';

		echo '<div class="sparko-card"><h3>تاریخچه وقایع و تغییرات (Audit Log)</h3>';
		echo '<table class="sparko-wh-table"><thead><tr><th>عملیات</th><th>جزئیات</th><th>تاریخ شمسی</th></tr></thead><tbody>';
		foreach ( $logs as $log ) {
			echo '<tr><td><code>' . esc_html( $log->action ) . '</code></td><td>' . esc_html( $log->details ) . '</td><td>' . esc_html( Sparko_WH_Jalali::format_date( $log->created_at ) ) . '</td></tr>';
		}
		echo '</tbody></table></div></div>';
	}
}

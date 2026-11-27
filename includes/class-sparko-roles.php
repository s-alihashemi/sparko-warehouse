<?php
/**
 * Role-based capabilities, nonce verification, and duplicate-submit protection.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Sparko_WH_Roles {

	public const CAP_VIEW     = 'sparko_wh_view';
	public const CAP_OPERATE  = 'sparko_wh_operate';
	public const CAP_FINALIZE = 'sparko_wh_finalize';
	public const CAP_SETTINGS = 'sparko_wh_settings';

	public static function all_caps(): array {
		return array(
			self::CAP_VIEW,
			self::CAP_OPERATE,
			self::CAP_FINALIZE,
			self::CAP_SETTINGS,
		);
	}

	public static function register_roles_and_caps(): void {
		$admin = get_role( 'administrator' );
		if ( $admin ) {
			foreach ( self::all_caps() as $cap ) {
				$admin->add_cap( $cap );
			}
		}

		add_role(
			'sparko_warehouse_manager',
			__( 'Sparko Warehouse Manager', 'sparko-warehouse' ),
			array(
				'read'             => true,
				self::CAP_VIEW     => true,
				self::CAP_OPERATE  => true,
				self::CAP_FINALIZE => true,
				self::CAP_SETTINGS => true,
			)
		);

		add_role(
			'sparko_storekeeper',
			__( 'Sparko Storekeeper', 'sparko-warehouse' ),
			array(
				'read'            => true,
				self::CAP_VIEW    => true,
				self::CAP_OPERATE => true,
			)
		);

		add_role(
			'sparko_viewer',
			__( 'Sparko Inventory Viewer', 'sparko-warehouse' ),
			array(
				'read'         => true,
				self::CAP_VIEW => true,
			)
		);
	}

	public static function verify_request( string $capability, string $nonce_action ): void {
		if ( ! current_user_can( $capability ) && ! current_user_can( 'manage_options' ) ) {
			wp_die(
				esc_html__( 'You do not have permission to perform this action.', 'sparko-warehouse' ),
				esc_html__( 'Forbidden', 'sparko-warehouse' ),
				array( 'response' => 403 )
			);
		}
		check_admin_referer( $nonce_action, 'sparko_nonce' );
	}

	/**
	 * Guard against accidental double-clicks submitting the same form twice.
	 */
	public static function claim_idempotency_token( string $token ): bool {
		$clean = preg_replace( '/[^a-zA-Z0-9_-]/', '', $token );
		if ( '' === $clean ) {
			return true;
		}
		$transient_key = 'sparko_idem_' . get_current_user_id() . '_' . substr( md5( $clean ), 0, 20 );
		if ( false !== get_transient( $transient_key ) ) {
			return false;
		}
		set_transient( $transient_key, 1, 60 );
		return true;
	}
}

<?php
/**
 * KennelFlow Vet public helpers.
 *
 * @package KennelFlow_Vet
 */

defined( 'ABSPATH' ) || exit;

/**
 * Whether KennelFlow Core (Hub) is loaded and ready for add-ons.
 *
 * Vet uses prefixes `kfvet_*` in hooks and identifiers. KennelFlow Core still exposes bootstrap
 * constants under its historical `LTKF_*` names; newer Core releases may also define `KENNELFLOW_CORE_VERSION`.
 *
 * @return bool
 */
function kfvet_hub_core_is_active() {
	if ( defined( 'KENNELFLOW_CORE_VERSION' ) ) {
		return true;
	}
	return defined( 'LTKF_CORE_VERSION' );
}

/**
 * Top-level KennelFlow Vet Clinical admin menu slug (`add_menu_page` parent for EMR / clinical tools).
 *
 * @return string
 */
function kfvet_get_clinic_menu_slug() {
	return apply_filters( 'kfvet_clinic_menu_slug', 'kfvet-clinic' );
}

/**
 * Admin `$hook_suffix` / screen id fragment for a Clinical submenu page.
 *
 * @param string $page_slug Submenu slug passed to `add_submenu_page`.
 * @return string
 */
function kfvet_get_clinic_page_hook_suffix( $page_slug ) {
	return kfvet_get_clinic_menu_slug() . '_page_' . $page_slug;
}

/**
 * Hub-compatible admin parent for KennelFlow pet CPT menus (extensions may filter).
 *
 * @return string Parent file/slug for `add_submenu_page` / CPT `show_in_menu`.
 */
function kfvet_get_hub_menu_slug() {
	if ( ! class_exists( 'KennelFlow_Vet_Pet_Types' ) ) {
		return 'edit.php?post_type=kf_pet';
	}
	$default = 'edit.php?post_type=' . KennelFlow_Vet_Pet_Types::primary_pet_post_type();

	return apply_filters( 'kfvet_hub_menu_parent', $default );
}

/**
 * KennelFlow Hub legacy owner meta key on `kf_pet` rows (`kf_owner_user_id`).
 *
 * @return string
 */
function kfvet_hub_owner_user_meta_key() {
	return 'kf_owner_user_id';
}

/**
 * Resolved owner user ID for a pet (Vet meta first, then Hub meta).
 *
 * @param int $pet_id Pet post ID.
 * @return int
 */
function kfvet_get_pet_owner_user_id( $pet_id ) {
	$pet_id = absint( $pet_id );
	if ( $pet_id < 1 ) {
		return 0;
	}
	if ( class_exists( 'KennelFlow_Vet_Post_Meta' ) ) {
		$vet_uid = (int) get_post_meta( $pet_id, KennelFlow_Vet_Post_Meta::PET_OWNER_USER_ID, true );
		if ( $vet_uid > 0 ) {
			return $vet_uid;
		}
	}

	return (int) get_post_meta( $pet_id, kfvet_hub_owner_user_meta_key(), true );
}

/**
 * Map `kfvet_location` term to Hub roster location ID (extensions filter).
 *
 * @param int $location_term_id Term ID.
 * @return int Hub location ID or 0.
 */
function kfvet_get_hub_location_id_for_vet_term( $location_term_id ) {
	return (int) apply_filters( 'kfvet_hub_location_id_for_vet_term', 0, absint( $location_term_id ) );
}

/**
 * Whether a clinician has overlapping global Hub bookings (extensions filter).
 *
 * @param int    $clinician_id WP user ID.
 * @param string $start_gmt    Interval start UTC mysql.
 * @param string $end_gmt      Interval end UTC mysql.
 * @return bool
 */
function kfvet_clinician_has_global_booking_overlap( $clinician_id, $start_gmt, $end_gmt ) {
	return (bool) apply_filters(
		'kfvet_clinician_has_global_booking_overlap',
		false,
		absint( $clinician_id ),
		(string) $start_gmt,
		(string) $end_gmt
	);
}

/**
 * User meta key for a dismissed admin notice.
 *
 * @param string $notice_key Sanitized notice identifier.
 * @return string
 */
function kennelflow_vet_admin_notice_dismiss_meta_key( $notice_key ) {
	return 'kennelflow_vet_dismiss_notice_' . sanitize_key( $notice_key );
}

/**
 * Whether the current user dismissed an admin notice.
 *
 * @param string $notice_key Notice identifier.
 * @return bool
 */
function kennelflow_vet_admin_notice_is_dismissed( $notice_key ) {
	$notice_key = sanitize_key( $notice_key );
	if ( '' === $notice_key ) {
		return false;
	}

	$user_id = get_current_user_id();
	if ( $user_id < 1 ) {
		return false;
	}

	return (bool) get_user_meta( $user_id, kennelflow_vet_admin_notice_dismiss_meta_key( $notice_key ), true );
}

/**
 * Register AJAX + script for persistent dismissible admin notices (Guideline 11).
 *
 * @return void
 */
function kennelflow_vet_register_dismissible_admin_notices() {
	if ( ! is_admin() ) {
		return;
	}

	add_action( 'wp_ajax_kennelflow_vet_dismiss_admin_notice', 'kennelflow_vet_ajax_dismiss_admin_notice' );
	add_action( 'admin_enqueue_scripts', 'kennelflow_vet_enqueue_dismissible_notice_script' );
}

/**
 * Enqueue inline script that persists admin notice dismissals per user.
 *
 * @return void
 */
function kennelflow_vet_enqueue_dismissible_notice_script() {
	wp_enqueue_script( 'jquery' );
	wp_register_script( 'kennelflow-vet-dismiss-notices', false, array( 'jquery' ), KENNELFLOW_VET_VERSION, true );
	wp_enqueue_script( 'kennelflow-vet-dismiss-notices' );
	wp_add_inline_script(
		'kennelflow-vet-dismiss-notices',
		sprintf(
			'jQuery(function($){$(document).on("click",".kennelflow-vet-dismissible-notice .notice-dismiss",function(){var $n=$(this).closest(".kennelflow-vet-dismissible-notice"),key=$n.data("kfvet-notice");if(!key){return;}$.post(ajaxurl,{action:"kennelflow_vet_dismiss_admin_notice",notice:key,nonce:%s});});});',
			wp_json_encode( wp_create_nonce( 'kennelflow_vet_dismiss_admin_notice' ) )
		)
	);
}

/**
 * AJAX: save dismissed admin notice for the current user.
 *
 * @return void
 */
function kennelflow_vet_ajax_dismiss_admin_notice() {
	if ( ! isset( $_POST['nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ) ), 'kennelflow_vet_dismiss_admin_notice' ) ) {
		wp_send_json_error( null, 403 );
	}

	if ( ! current_user_can( 'read' ) ) {
		wp_send_json_error( null, 403 );
	}

	$notice_key = isset( $_POST['notice'] ) ? sanitize_key( wp_unslash( $_POST['notice'] ) ) : '';
	if ( '' === $notice_key ) {
		wp_send_json_error( null, 400 );
	}

	$user_id = get_current_user_id();
	if ( $user_id < 1 ) {
		wp_send_json_error( null, 403 );
	}

	update_user_meta( $user_id, kennelflow_vet_admin_notice_dismiss_meta_key( $notice_key ), '1' );
	wp_send_json_success();
}

/**
 * Output a dismissible admin notice with per-user persistence.
 *
 * @param string $notice_class WordPress notice class fragment (e.g. `notice-error`).
 * @param string $notice_key   Stable notice identifier.
 * @param string $message      Escaped message (plain text).
 * @return void
 */
function kennelflow_vet_render_dismissible_admin_notice( $notice_class, $notice_key, $message ) {
	if ( kennelflow_vet_admin_notice_is_dismissed( $notice_key ) ) {
		return;
	}

	printf(
		'<div class="notice %1$s is-dismissible kennelflow-vet-dismissible-notice" data-kfvet-notice="%2$s"><p>%3$s</p></div>',
		esc_attr( $notice_class ),
		esc_attr( sanitize_key( $notice_key ) ),
		esc_html( $message )
	);
}

/**
 * Open a dismissible admin notice wrapper (for multi-paragraph or list markup).
 *
 * @param string $notice_class WordPress notice class fragment (e.g. `notice-info`).
 * @param string $notice_key   Stable notice identifier.
 * @return bool True when the notice should be rendered; false when dismissed.
 */
function kennelflow_vet_begin_dismissible_admin_notice( $notice_class, $notice_key ) {
	if ( kennelflow_vet_admin_notice_is_dismissed( $notice_key ) ) {
		return false;
	}

	printf(
		'<div class="notice %1$s is-dismissible kennelflow-vet-dismissible-notice" data-kfvet-notice="%2$s">',
		esc_attr( $notice_class ),
		esc_attr( sanitize_key( $notice_key ) )
	);

	return true;
}

/**
 * Close a dismissible admin notice opened with kennelflow_vet_begin_dismissible_admin_notice().
 *
 * @return void
 */
function kennelflow_vet_end_dismissible_admin_notice() {
	echo '</div>';
}

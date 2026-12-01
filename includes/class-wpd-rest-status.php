<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Gives every REST error from a wpd/v1 route an HTTP status (#185).
 *
 * WordPress turns a WP_Error with no status into HTTP 500, which tells
 * monitoring and browsers that the site is broken. For a dansal outage the
 * truthful status is 502 (upstream), and for a site that is not connected it
 * is 409 (conflict with the current state). Errors that already carry a status
 * keep it. Each route is covered by this one filter, rather than by a wrapper
 * at every return.
 */
class WPD_Rest_Status {

	/** Known codes that are not HTTP 500. Everything else falls back to 500. */
	const STATUS_BY_CODE = array(
		'http_request_failed'  => 502, // dansal unreachable (transport error).
		'wpd_no_api_key'       => 409, // not connected yet.
		'wpd_renew_locked'     => 409, // another renewal is in progress.
		'wpd_apikey_no_expiry' => 409, // the key has no expiry, so renewal does not apply.
	);

	public static function ensure_status( $response, $handler, $request ) {
		if ( ! is_wp_error( $response ) || 0 !== strpos( (string) $request->get_route(), '/wpd/v1/' ) ) {
			return $response;
		}
		$data = $response->get_error_data();
		if ( is_array( $data ) && isset( $data['status'] ) ) {
			return $response;
		}

		$code   = (string) $response->get_error_code();
		$status = isset( self::STATUS_BY_CODE[ $code ] ) ? self::STATUS_BY_CODE[ $code ] : 500;

		$merged           = is_array( $data ) ? $data : array();
		$merged['status'] = $status;
		$response->add_data( $merged, $code );
		return $response;
	}
}

add_filter( 'rest_request_after_callbacks', array( 'WPD_Rest_Status', 'ensure_status' ), 10, 3 );

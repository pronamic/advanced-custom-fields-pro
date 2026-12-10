<?php
/**
 * @package ACF
 * @author  WP Engine
 *
 * © 2026 Advanced Custom Fields (ACF®). All rights reserved.
 * "ACF" is a trademark of WP Engine.
 * Licensed under the GNU General Public License v2 or later.
 * https://www.gnu.org/licenses/gpl-2.0.html
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly
}

if ( ! class_exists( 'acf_validation' ) ) :
	class acf_validation {

		/**
		 * An array of validation errors.
		 * @var array
		 */
		public $errors = array();

		/**
		 * This function will setup the class functionality
		 *
		 * @type    function
		 * @date    5/03/2014
		 * @since   5.0.0
		 *
		 * @param   n/a
		 * @return  n/a
		 */
		function __construct() {

			// ajax
			add_action( 'wp_ajax_acf/validate_save_post', array( $this, 'ajax_validate_save_post' ) );
			add_action( 'wp_ajax_nopriv_acf/validate_save_post', array( $this, 'ajax_validate_save_post' ) );
			add_action( 'acf/validate_save_post', array( $this, 'acf_validate_save_post' ), 5 );
		}


		/**
		 * This function will add an error message for a field
		 *
		 * @type    function
		 * @date    25/11/2013
		 * @since   5.0.0
		 *
		 * @param   $input (string) name attribute of DOM elmenet
		 * @param   $message (string) error message
		 * @return  $post_id (int)
		 */
		function add_error( $input, $message ) {

			// add to array
			$this->errors[] = array(
				'input'   => $input,
				'message' => $message,
			);
		}


		/**
		 * This function will return an error for a given input
		 *
		 * @type    function
		 * @date    5/03/2016
		 * @since   5.3.2
		 *
		 * @param   $input (string) name attribute of DOM elmenet
		 * @return  (mixed)
		 */
		function get_error( $input ) {

			// bail early if no errors
			if ( empty( $this->errors ) ) {
				return false;
			}

			// loop
			foreach ( $this->errors as $error ) {
				if ( $error['input'] === $input ) {
					return $error;
				}
			}

			// return
			return false;
		}


		/**
		 * This function will return validation errors
		 *
		 * @type    function
		 * @date    25/11/2013
		 * @since   5.0.0
		 *
		 * @param   n/a
		 * @return  (array|boolean)
		 */
		function get_errors() {

			// bail early if no errors
			if ( empty( $this->errors ) ) {
				return false;
			}

			// return
			return $this->errors;
		}


		/**
		 * This function will remove all errors
		 *
		 * @type    function
		 * @date    4/03/2016
		 * @since   5.3.2
		 *
		 * @param   n/a
		 * @return  n/a
		 */
		function reset_errors() {

			$this->errors = array();
		}

		/**
		 * Validates $_POST data via AJAX prior to save.
		 *
		 * @since   5.0.9
		 *
		 * @return void
		 */
		public function ajax_validate_save_post() {
			if ( ! acf_verify_ajax() ) {
				if ( empty( $_REQUEST['nonce'] ) ) {
					$nonce_error = __( 'ACF was unable to perform validation because no nonce was received by the server.', 'acf' );
				} else {
					$nonce_error = __( 'ACF was unable to perform validation because the provided nonce failed verification.', 'acf' );
				}

				wp_send_json_success(
					array(
						'valid'  => 0,
						'errors' => array(
							array(
								'input'   => false,
								'message' => $nonce_error,
								'action'  => array(
									'label' => __( 'Learn more', 'acf' ),
									'url'   => acf_add_url_utm_tags( 'https://www.advancedcustomfields.com/resources/validation-nonce-errors/', 'docs', 'validation-nonce' ),
								),
							),
						),
					)
				);
			}

			$max_keys = $this->get_max_ajax_field_keys();

			if ( $this->exceeds_max_ajax_field_keys( $max_keys ) ) {
				wp_send_json_success(
					array(
						'valid'  => 0,
						'errors' => array(
							array(
								'input'   => false,
								'message' => sprintf(
									/* translators: %d: the maximum number of fields that can be validated in one request */
									__( 'ACF was unable to perform validation because too many fields were submitted. The limit is %d.', 'acf' ),
									$max_keys
								),
							),
						),
					)
				);
			}

			$json = array(
				'valid'  => 1,
				'errors' => 0,
			);

			if ( acf_validate_save_post() ) {
				wp_send_json_success( $json );
			}

			$json['valid']  = 0;
			$json['errors'] = acf_get_validation_errors();

			wp_send_json_success( $json );
		}

		/**
		 * Returns the maximum number of unlisted top-level field keys an AJAX validation request may submit.
		 *
		 * Requests over the limit are rejected before any field is looked up. Only top-level keys
		 * count: repeater, group and flexible content values are validated through their parent field.
		 * Keys in a verified `_acf_fields[]` list don't count (see exceeds_max_ajax_field_keys()).
		 *
		 * @since 6.8.13
		 *
		 * @return integer The limit, or 0 for no limit.
		 */
		protected function get_max_ajax_field_keys(): int {
			/**
			 * Filters the maximum number of top-level field keys an AJAX `acf/validate_save_post` request may submit.
			 *
			 * Requests with more keys in `$_POST['acf']` are rejected with a validation error, and no
			 * field validators run. Keys the page rendered, as listed in the request's signed field
			 * lists, don't count, so screens with many fields still validate. Every core screen and
			 * acf_form() signs the keys it renders, so the limit only counts keys from inputs added by
			 * custom code or JavaScript. Raise it if those submit more top-level keys. Saves that don't
			 * validate over AJAX aren't limited. Return 0 to remove the limit.
			 *
			 * @since 6.8.13
			 *
			 * @param integer $max_keys The maximum number of unlisted top-level field keys. Default 100.
			 */
			return max( 0, (int) apply_filters( 'acf/validate_save_post/max_keys', 100 ) );
		}

		/**
		 * Whether an AJAX validation request submits more top-level field keys than the limit allows.
		 *
		 * The browser validates the whole form over AJAX before every submit, so a screen that renders
		 * more top-level fields than the limit must still pass. These keys don't count, because the
		 * server signed them for this user when it rendered them, so they're real fields rather than
		 * arbitrary keys:
		 *
		 * - Keys in a `_acf_fields[]` list that verifies for its render ID.
		 * - Keys in the request's verified `_acf_form_meta[]` grant. acf_form() signs its keys there
		 *   instead of outputting a list.
		 * - The basic uploader nonce (`{key}_file_nonce`) of a key that doesn't count.
		 *
		 * The keys are only checked when the request is over the limit, and checking them doesn't query
		 * the database.
		 *
		 * @since 6.8.13
		 *
		 * @param integer $max_keys The limit, or 0 for no limit.
		 * @return boolean
		 */
		protected function exceeds_max_ajax_field_keys( int $max_keys ): bool {
			// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Verified in ajax_validate_save_post(); only keys are read, and each list is verified as a nonce.
			if ( $max_keys <= 0 || ! isset( $_POST['acf'] ) || ! is_array( $_POST['acf'] ) || count( $_POST['acf'] ) <= $max_keys ) {
				return false;
			}

			$lists = isset( $_POST['_acf_fields'] ) && is_array( $_POST['_acf_fields'] ) ? wp_unslash( $_POST['_acf_fields'] ) : array();
			$keys  = array_keys( $_POST['acf'] );
			// phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash

			// Each list is keyed by the render ID it was signed for.
			$signed = acf_get_verified_field_keys( $lists, array_map( 'strval', array_keys( $lists ) ) );

			$form_front = acf()->form_front ?? null;
			if ( $form_front instanceof acf_form_front ) {
				$signed = array_merge( $signed, $form_front->get_ajax_validation_granted_field_keys() );
			}

			$exempt = array();
			foreach ( acf_normalize_field_keys( $signed ) as $key ) {
				$exempt[ $key ]                 = true;
				$exempt[ $key . '_file_nonce' ] = true;
			}

			$counted = 0;
			foreach ( $keys as $key ) {
				if ( ! isset( $exempt[ (string) $key ] ) ) {
					++$counted;
				}
			}

			return $counted > $max_keys;
		}

		/**
		 * Loops over $_POST data and validates ACF values.
		 *
		 * @since   5.4.0
		 */
		public function acf_validate_save_post() {
			// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified elsewhere.
			$post_type = acf_request_arg( 'post_type', false );
			$screen    = acf_request_arg( '_acf_screen', false );

			if (
				in_array( $screen, array( 'post_type', 'taxonomy', 'ui_options_page' ), true )
				&& in_array( $post_type, array( 'acf-post-type', 'acf-taxonomy', 'acf-ui-options-page' ), true )
				&& current_user_can( acf_get_setting( 'capability' ) )
			) {
				acf_validate_internal_post_type_values( $post_type );
			} elseif (
				is_admin()
				&& current_user_can( acf_get_setting( 'capability' ) )
				&& wp_doing_ajax()
				&& ! empty( $_POST['acf_ui_options_page'] )
			) {
				acf_validate_internal_post_type_values( 'acf-ui-options-page' );
			}

			if ( ! empty( $_POST['acf'] ) ) {
				acf_validate_values( $_POST['acf'], 'acf' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
			}
			// phpcs:enable WordPress.Security.NonceVerification.Missing
		}
	}

	// initialize
	acf()->validation = new acf_validation();
endif; // class_exists check


/**
 * Public functions
 *
 * alias of acf()->validation->function()
 *
 * @type    function
 * @date    6/10/13
 * @since   5.0.0
 *
 * @param   n/a
 * @return  n/a
 */
function acf_add_validation_error( $input, $message = '' ) {

	return acf()->validation->add_error( $input, $message );
}

function acf_get_validation_errors() {

	return acf()->validation->get_errors();
}

function acf_get_validation_error() {

	return acf()->validation->get_error( $input );
}

function acf_reset_validation_errors() {

	return acf()->validation->reset_errors();
}


/**
 * This function will validate $_POST data and add errors
 *
 * @type    function
 * @date    25/11/2013
 * @since   5.0.0
 *
 * @param   $show_errors (boolean) if true, errors will be shown via a wp_die screen
 * @return  (boolean)
 */
function acf_validate_save_post( $show_errors = false ) {

	// action
	do_action( 'acf/validate_save_post' );

	// vars
	$errors = acf_get_validation_errors();

	// bail early if no errors
	if ( ! $errors ) {
		return true;
	}

	// show errors
	if ( $show_errors ) {
		$message  = '<h2>' . __( 'Validation failed', 'acf' ) . '</h2>';
		$message .= '<ul>';
		foreach ( $errors as $error ) {
			$message .= '<li>' . $error['message'] . '</li>';
		}
		$message .= '</ul>';

		// die
		wp_die( acf_esc_html( $message ), esc_html__( 'Validation failed', 'acf' ) );
	}

	// return
	return false;
}


/**
 * This function will validate an array of field values
 *
 * @type    function
 * @date    6/10/13
 * @since   5.0.0
 *
 * @param   values (array)
 * @param   $input_prefix (string)
 * @return  n/a
 */
function acf_validate_values( $values, $input_prefix = '' ) {

	// bail early if empty
	if ( empty( $values ) ) {
		return;
	}

	// loop
	foreach ( $values as $key => $value ) {

		// vars
		$field = acf_get_field( $key );
		$input = $input_prefix . '[' . $key . ']';

		// bail early if not found
		if ( ! $field ) {
			continue;
		}

		// validate
		acf_validate_value( $value, $field, $input );
	}
}


/**
 * This function will validate a field's value
 *
 * @type    function
 * @date    6/10/13
 * @since   5.0.0
 *
 * @param   n/a
 * @return  n/a
 */
function acf_validate_value( $value, $field, $input ) {

	// vars
	$valid   = true;
	$message = sprintf( __( '%s value is required', 'acf' ), $field['label'] );

	// valid
	if ( $field['required'] ) {

		// valid is set to false if the value is empty, but allow 0 as a valid value
		if ( empty( $value ) && ! is_numeric( $value ) ) {
			$valid = false;
		}
	}

	/**
	* Filters whether the value is valid.
	*
	* @date    28/09/13
	* @since   5.0.0
	*
	* @param   bool $valid The valid status. Return a string to display a custom error message.
	* @param   mixed $value The value.
	* @param   array $field The field array.
	* @param   string $input The input element's name attribute.
	*/
	$valid = apply_filters( "acf/validate_value/type={$field['type']}", $valid, $value, $field, $input );
	$valid = apply_filters( "acf/validate_value/name={$field['_name']}", $valid, $value, $field, $input );
	$valid = apply_filters( "acf/validate_value/key={$field['key']}", $valid, $value, $field, $input );
	$valid = apply_filters( 'acf/validate_value', $valid, $value, $field, $input );

	// allow $valid to be a custom error message
	if ( ! empty( $valid ) && is_string( $valid ) ) {
		$message = $valid;
		$valid   = false;
	}

	if ( ! $valid ) {
		acf_add_validation_error( $input, $message );
		return false;
	}

	// return
	return true;
}

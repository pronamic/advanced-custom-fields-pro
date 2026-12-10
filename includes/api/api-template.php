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

/**
 * This function will return a custom field value for a specific field name/key + post_id.
 * There is a 3rd parameter to turn on/off formating. This means that an image field will not use
 * its 'return option' to format the value but return only what was saved in the database
 *
 * @since   3.6
 *
 * @param string  $selector     The field name or key.
 * @param mixed   $post_id      The post_id of which the value is saved against.
 * @param boolean $format_value Whether or not to format the value as described above.
 * @param boolean $escape_html  If we're formatting the value, make sure it's also HTML safe.
 *
 * @return mixed
 */
function get_field( $selector, $post_id = false, $format_value = true, $escape_html = false ) {

	// filter post_id
	$post_id = acf_get_valid_post_id( $post_id );

	// get field
	$field = acf_maybe_get_field( $selector, $post_id );

	// create dummy field
	$dummy_field = false;
	if ( ! $field ) {
		$field = acf_get_valid_field(
			array(
				'name' => $selector,
				'key'  => '',
				'type' => '',
			)
		);

		// prevent formatting, flag as dummy in case $escape_html is true.
		$format_value = false;
		$dummy_field  = true;
	}

	// get value for field
	$value = acf_get_value( $post_id, $field );

	// escape html is only compatible when formatting the value too
	if ( ! $dummy_field && ! $format_value && $escape_html ) {
		_doing_it_wrong( __FUNCTION__, __( 'Returning an escaped HTML value is only possible when format_value is also true. The field value has not been returned for security.', 'acf' ), '6.2.6' ); //phpcs:ignore -- escape not required.
		return false;
	}

	// format value
	if ( $format_value ) {
		if ( $escape_html ) {
			// return the escaped HTML version if requested.
			if ( acf_field_type_supports( $field['type'], 'escaping_html' ) ) {
				$value = acf_format_value( $value, $post_id, $field, true );
			} else {
				$new_value = acf_format_value( $value, $post_id, $field );
				if ( is_array( $new_value ) ) {
					$value = map_deep( $new_value, 'acf_esc_html' );
				} else {
					$value = acf_esc_html( $new_value );
				}
			}
		} else {
			// get value for field
			$value = acf_format_value( $value, $post_id, $field );
		}
	}

	// If we've built a dummy text field, we won't format the value, but they may still request it escaped. Use `acf_esc_html`
	if ( $dummy_field && $escape_html ) {
		if ( is_array( $value ) ) {
			$value = map_deep( $value, 'acf_esc_html' );
		} else {
			$value = acf_esc_html( $value );
		}
	}

	// return
	return $value;
}

/**
 * This function is the same as echo get_field(), but will escape the value for safe HTML output regardless of parameters.
 *
 * @since   1.0.3
 *
 * @param string  $selector     The field name or key.
 * @param mixed   $post_id      The post_id of which the value is saved against.
 * @param boolean $format_value Enable formatting of value. Default true.
 *
 * @return void
 */
function the_field( $selector, $post_id = false, $format_value = true ) {
	$field = get_field_object( $selector, $post_id, $format_value, true, $format_value );
	$value = $field ? $field['value'] : get_field( $selector, $post_id, $format_value, $format_value );

	if ( is_array( $value ) ) {
		$value = implode( ', ', $value );
	}

	// If we're not a scalar we'd throw an error, so return early for safety.
	if ( ! is_scalar( $value ) ) {
		return;
	}

	// If $format_value is false, we've not been able to apply field level escaping as we're giving the raw DB value. Escape the output with `acf_esc_html`.
	if ( ! $format_value ) {
		$value = acf_esc_html( $value );
	}

	// Get the unescaped value while we're still logging removed_unsafe_html.
	$unescaped_value = get_field( $selector, $post_id, $format_value, false );
	if ( is_array( $unescaped_value ) ) {
		$unescaped_value = implode( ', ', $unescaped_value );
	}

	if ( ! is_scalar( $unescaped_value ) ) {
		$unescaped_value = false;
	}

	$field_type = is_array( $field ) && isset( $field['type'] ) ? $field['type'] : 'text';
	if ( apply_filters( 'acf/the_field/allow_unsafe_html', false, $selector, $post_id, $field_type, $field ) ) {
		$value = $unescaped_value;
	} elseif ( $unescaped_value !== false && (string) $value !== (string) $unescaped_value ) {
		do_action( 'acf/removed_unsafe_html', __FUNCTION__, $selector, $field, $post_id );
	}

	echo $value; //phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by logic above.
}

/**
 * Logs instances of ACF successfully escaping unsafe HTML.
 *
 * @since 6.2.5
 *
 * @param string $function The function that resulted in HTML being escaped.
 * @param string $selector The selector (field key, name, etc.) passed to that function.
 * @param array  $field    The field being queried when HTML was escaped.
 * @param mixed  $post_id  The post ID the function was called on.
 * @return void
 */
function _acf_log_escaped_html( $function, $selector, $field, $post_id ) {
	// If the notice isn't shown, no use in logging the errors.
	if ( apply_filters( 'acf/admin/prevent_escaped_html_notice', true ) ) {
		return;
	}

	// If the notice has been dismissed, don't log further errors.
	if ( get_option( 'acf_escaped_html_notice_dismissed' ) ) {
		return;
	}

	// If the field isn't set, we've output a non-ACF field, so don't log anything.
	if ( ! is_array( $field ) ) {
		return;
	}

	$escaped = _acf_get_escaped_html_log();

	// Only store up to 100 results at a time.
	if ( count( $escaped ) >= 100 ) {
		return;
	}

	// Bail if we already logged an error for this field.
	if ( isset( $escaped[ $field['key'] ] ) ) {
		return;
	}

	$escaped[ $field['key'] ] = array(
		'selector' => $selector,
		'function' => $function,
		'field'    => $field['label'],
		'post_id'  => $post_id,
	);

	_acf_update_escaped_html_log( $escaped );
}
add_action( 'acf/removed_unsafe_html', '_acf_log_escaped_html', 10, 4 );

/**
 * Returns an array of instances where HTML was altered due to escaping in the_field or a shortcode.
 *
 * @since 6.2.5
 *
 * @return array
 */
function _acf_get_escaped_html_log() {
	$escaped = get_option( 'acf_escaped_html_log', array() );
	return is_array( $escaped ) ? $escaped : array();
}

/**
 * Updates the array of instances where HTML was altered due to escaping in the_field or a shortcode.
 *
 * @since 6.2.5
 *
 * @param array $escaped The array of instances.
 * @return boolean True on success, or false on failure.
 */
function _acf_update_escaped_html_log( $escaped = array() ) {
	return update_option( 'acf_escaped_html_log', (array) $escaped, false );
}

/**
 * Deletes the array of instances where HTML was altered due to escaping in the_field or a shortcode.
 * Since 6.2.7, also clears the legacy `acf_will_escape_html_log` option to clean up.
 *
 * @since 6.2.5
 *
 * @return boolean True on success, or false on failure.
 */
function _acf_delete_escaped_html_log() {
	delete_option( 'acf_will_escape_html_log' );
	return delete_option( 'acf_escaped_html_log' );
}

/**
 * This function will return an array containing all the field data for a given field_name.
 *
 * @since 3.6
 *
 * @param string  $selector     The field name or key.
 * @param mixed   $post_id      The post_id of which the value is saved against.
 * @param boolean $format_value Whether to format the field value.
 * @param boolean $load_value   Whether to load the field value.
 * @param boolean $escape_html  Should the field return a HTML safe formatted value if $format_value is true.
 *
 * @return array|false $field
 */
function get_field_object( $selector, $post_id = false, $format_value = true, $load_value = true, $escape_html = false ) {
	// Compatibility with ACF ~4.
	if ( is_array( $format_value ) && isset( $format_value['format_value'] ) ) {
		$format_value = $format_value['format_value'];
	}

	$post_id = acf_get_valid_post_id( $post_id );
	$field   = acf_maybe_get_field( $selector, $post_id );

	if ( ! $field ) {
		return false;
	}

	if ( $load_value ) {
		$field['value'] = acf_get_value( $post_id, $field );
	}

	// escape html is only compatible when formatting the value too
	if ( ! $format_value && $escape_html ) {
		_doing_it_wrong( __FUNCTION__, __( 'Returning an escaped HTML value is only possible when format_value is also true. The field value has not been returned for security.', 'acf' ), '6.2.6' ); //phpcs:ignore -- escape not required.
		$field['value'] = false;
		return $field;
	}

	// format value
	if ( $load_value && $format_value ) {
		if ( $escape_html ) {
			// return the escaped HTML version if requested.
			if ( acf_field_type_supports( $field['type'], 'escaping_html' ) ) {
				$field['value'] = acf_format_value( $field['value'], $post_id, $field, true );
			} else {
				$new_value = acf_format_value( $field['value'], $post_id, $field );
				if ( is_array( $new_value ) ) {
					$field['value'] = map_deep( $new_value, 'acf_esc_html' );
				} else {
					$field['value'] = acf_esc_html( $new_value );
				}
			}
		} else {
			// get value for field
			$field['value'] = acf_format_value( $field['value'], $post_id, $field );
		}
	}

	return $field;
}

/**
 * This function will return a field for the given selector.
 * It will also review the field_reference to ensure the correct field is returned which makes it useful for the template API
 *
 * @since   5.2.3
 *
 * @param   $selector (mixed) identifier of field. Can be an ID, key, name or post object
 * @param   $post_id (mixed) the post_id of which the value is saved against
 * @param   $strict (boolean) if true, return a field only when a field key is found.
 *
 * @return  $field (array)
 */
function acf_maybe_get_field( $selector, $post_id = false, $strict = true ) {

	// init
	acf_init();

	// Check if field key was given.
	if ( acf_is_field_key( $selector ) ) {
		return acf_get_field( $selector );
	}

	// Lookup field via reference.
	$post_id = acf_get_valid_post_id( $post_id );
	$field   = acf_get_meta_field( $selector, $post_id );
	if ( $field ) {
		return $field;
	}

	// Lookup field loosely via name.
	if ( ! $strict ) {
		return acf_get_field( $selector );
	}

	// Return no result.
	return false;
}

/**
 * This function will attempt to find a sub field
 *
 * @since   5.4.0
 *
 * @param   $post_id (int)
 * @return  $post_id (int)
 */
function acf_maybe_get_sub_field( $selectors, $post_id = false, $strict = true ) {

	// bail early if not enough selectors
	if ( ! is_array( $selectors ) || count( $selectors ) < 3 ) {
		return false;
	}

	// vars
	$offset    = (int) acf_get_setting( 'row_index_offset' );
	$selector  = acf_extract_var( $selectors, 0 );
	$selectors = array_values( $selectors ); // reset keys

	// attempt get field
	$field = acf_maybe_get_field( $selector, $post_id, $strict );

	// bail early if no field
	if ( ! $field ) {
		return false;
	}

	// loop
	for ( $j = 0; $j < count( $selectors ); $j += 2 ) {

		// vars
		$sub_i      = (int) $selectors[ $j ];
		$sub_s      = $selectors[ $j + 1 ];
		$field_name = $field['name'];

		// find sub field
		$field = acf_get_sub_field( $sub_s, $field );

		// bail early if no sub field
		if ( ! $field ) {
			return false;
		}

		// add to name
		$field['name'] = $field_name . '_' . ( $sub_i - $offset ) . '_' . $field['name'];
	}

	// return
	return $field;
}

/**
 * This function will return an array containing all the custom field values for a specific post_id.
 * The function is not very elegant and wastes a lot of PHP memory / SQL queries if you are not using all the values.
 *
 * @since   3.6
 *
 * @param mixed   $post_id      The post_id of which the value is saved against.
 * @param boolean $format_value Whether or not to format the field value.
 * @param boolean $escape_html  Should the field return a HTML safe formatted value if $format_value is true.
 *
 * @return array|false Associative array where field name => field value, or false on failure.
 */
function get_fields( $post_id = false, $format_value = true, $escape_html = false ) {

	// escape html is only compatible when formatting the value too
	if ( ! $format_value && $escape_html ) {
		_doing_it_wrong( __FUNCTION__, __( 'Returning escaped HTML values is only possible when format_value is also true. The field values have not been returned for security.', 'acf' ), '6.2.6' ); //phpcs:ignore -- escape not required.
		return false;
	}

	// vars
	$fields = get_field_objects( $post_id, $format_value, true, $escape_html );
	$meta   = array();

	// bail early
	if ( ! $fields ) {
		return false;
	}

	// populate
	foreach ( $fields as $k => $field ) {
		$meta[ $k ] = $field['value'];
	}

	// return
	return $meta;
}


/**
 * This function will return an array containing all the custom field objects for a specific post_id.
 * The function is not very elegant and wastes a lot of PHP memory / SQL queries if you are not using all the fields / values.
 *
 * @since 3.6
 *
 * @param mixed   $post_id      The post_id of which the value is saved against.
 * @param boolean $format_value Whether or not to format the field value.
 * @param boolean $load_value   Whether or not to load the field value.
 * @param boolean $escape_html  Should the field return a HTML safe formatted value if $format_value is true.
 *
 * @return array|false Associative array where field name => field, or false on failure.
 */
function get_field_objects( $post_id = false, $format_value = true, $load_value = true, $escape_html = false ) {

	// init
	acf_init();

	// validate post_id
	$post_id = acf_get_valid_post_id( $post_id );

	// get meta
	$meta = acf_get_meta( $post_id );

	// bail early if no meta
	if ( empty( $meta ) ) {
		return false;
	}

	// escape html is only compatible when formatting the value too
	if ( ! $format_value && $escape_html ) {
		_doing_it_wrong( __FUNCTION__, __( 'Returning escaped HTML values is only possible when format_value is also true. The field values have not been returned for security.', 'acf' ), '6.2.6' ); //phpcs:ignore -- escape not required.
	}

	// populate vars
	$fields = array();
	foreach ( $meta as $key => $value ) {

		// bail if reference key does not exist
		if ( ! isset( $meta[ "_$key" ] ) || ( ! is_string( $meta[ "_$key" ] ) && ! is_numeric( $meta[ "_$key" ] ) ) ) {
			continue;
		}

		// get field
		$field = acf_get_field( $meta[ "_$key" ] );

		// bail early if no field, or if the field's name is different to $key
		// - solves problem where sub fields (and clone fields) are incorrectly allowed
		if ( ! $field || $field['name'] !== $key ) {
			continue;
		}

		// load value
		if ( $load_value ) {
			$field['value'] = acf_get_value( $post_id, $field );
		}

		// avoid returning field values when the function is called incorrectly.
		if ( ! $format_value && $escape_html ) {
			$field['value'] = false;
		}

		// format value
		if ( $load_value && $format_value ) {
			if ( $escape_html ) {
				// return the escaped HTML version if requested.
				if ( acf_field_type_supports( $field['type'], 'escaping_html' ) ) {
					$field['value'] = acf_format_value( $field['value'], $post_id, $field, true );
				} else {
					$new_value = acf_format_value( $field['value'], $post_id, $field );
					if ( is_array( $new_value ) ) {
						$field['value'] = map_deep( $new_value, 'acf_esc_html' );
					} else {
						$field['value'] = acf_esc_html( $new_value );
					}
				}
			} else {
				// get value for field
				$field['value'] = acf_format_value( $field['value'], $post_id, $field );
			}
		}

		// append to $value
		$fields[ $key ] = $field;
	}

	// no value
	if ( empty( $fields ) ) {
		return false;
	}

	// return
	return $fields;
}


/**
 * Checks if a field (such as Repeater or Flexible Content) has any rows of data to loop over.
 * This function is intended to be used in conjunction with the_row() to step through available values.
 *
 * @since   4.3.0
 *
 * @param   string $selector The field name or field key.
 * @param   mixed  $post_id  The post ID where the value is saved. Defaults to the current post.
 * @return  boolean
 */
function have_rows( $selector, $post_id = false ) {

	// Validate and backup $post_id.
	$_post_id = $post_id;
	$post_id  = acf_get_valid_post_id( $post_id );

	// Vars.
	$key         = "selector={$selector}/post_id={$post_id}";
	$active_loop = acf_get_loop( 'active' );
	$prev_loop   = acf_get_loop( 'previous' );
	$new_loop    = false;
	$sub_field   = false;

	// Check if no active loop.
	if ( ! $active_loop ) {
		$new_loop = 'parent';

		// Detect "change" compared to the active loop.
	} elseif ( $key !== $active_loop['key'] ) {

		// Find sub field and check if a sub value exists.
		$sub_field_exists = false;
		$sub_field        = acf_get_sub_field( $selector, $active_loop['field'] );
		if ( $sub_field ) {
			$sub_field_exists = isset( $active_loop['value'][ $active_loop['i'] ][ $sub_field['key'] ] );
		}

		// Detect change in post_id.
		if ( $post_id != $active_loop['post_id'] ) {

			// Case: Change in $post_id was due to this being a nested loop and not specifying the $post_id.
			// Action: Move down one level into a new loop.
			if ( empty( $_post_id ) && $sub_field_exists ) {
				$new_loop = 'child';

				// Case: Change in $post_id was due to a nested loop ending.
				// Action: move up one level through the loops.
			} elseif ( $prev_loop && $prev_loop['post_id'] == $post_id ) {
				acf_remove_loop( 'active' );
				$active_loop = $prev_loop;

				// Case: Chang in $post_id is the most obvious, used in an WP_Query loop with multiple $post objects.
				// Action: leave this current loop alone and create a new parent loop.
			} else {
				$new_loop = 'parent';
			}

			// Detect change in selector.
		} elseif ( $selector != $active_loop['selector'] ) {

			// Case: Change in $field_name was due to this being a nested loop.
			// Action: move down one level into a new loop.
			if ( $sub_field_exists ) {
				$new_loop = 'child';

				// Case: Change in $field_name was due to a nested loop ending.
				// Action: move up one level through the loops.
			} elseif ( $prev_loop && $prev_loop['selector'] == $selector && $prev_loop['post_id'] == $post_id ) {
				acf_remove_loop( 'active' );
				$active_loop = $prev_loop;

				// Case: Change in $field_name is the most obvious, this is a new loop for a different field within the $post.
				// Action: leave this current loop alone and create a new parent loop.
			} else {
				$new_loop = 'parent';
			}
		}
	}

	// Add loop if required.
	if ( $new_loop ) {
		$args = array(
			'key'      => $key,
			'selector' => $selector,
			'post_id'  => $post_id,
			'name'     => null,
			'value'    => null,
			'field'    => null,
			'i'        => -1,
		);

		// Case: Parent loop.
		if ( $new_loop === 'parent' ) {
			$field = get_field_object( $selector, $post_id, false );
			if ( $field ) {
				$args['field'] = $field;
				$args['value'] = $field['value'];
				$args['name']  = $field['name'];
				unset( $args['field']['value'] );
			}

			// Case: Child loop ($sub_field must exist).
		} else {
			$args['field']   = $sub_field;
			$args['value']   = $active_loop['value'][ $active_loop['i'] ][ $sub_field['key'] ];
			$args['name']    = "{$active_loop['name']}_{$active_loop['i']}_{$sub_field['name']}";
			$args['post_id'] = $active_loop['post_id'];
		}

		// Bail early if value is either empty or a non array.
		if ( ! $args['value'] || ! is_array( $args['value'] ) ) {
			return false;
		}

		// Allow for non repeatable data for Group and Clone fields.
		if ( acf_get_field_type_prop( $args['field']['type'], 'have_rows' ) === 'single' ) {
			$args['value'] = array( $args['value'] );
		}

		// Add loop.
		$active_loop = acf_add_loop( $args );
	}

	// Return true if next row exists.
	if ( $active_loop && isset( $active_loop['value'][ (int) $active_loop['i'] + 1 ] ) ) {
		return true;
	}

	// Return false if no next row.
	acf_remove_loop( 'active' );
	return false;
}


/**
 * This function will progress the global repeater or flexible content value 1 row
 *
 * @since   4.3.0
 *
 * @param   N/A
 * @return  (array) the current row data
 */
function the_row( $format = false ) {

	// vars
	$i = acf_get_loop( 'active', 'i' );

	// increase
	++$i;

	// update
	acf_update_loop( 'active', 'i', $i );

	// return
	return get_row( $format );
}

function get_row( $format = false ) {

	// vars
	$loop = acf_get_loop( 'active' );

	// bail early if no loop
	if ( ! $loop ) {
		return false;
	}

	// get value
	$value = acf_maybe_get( $loop['value'], $loop['i'] );

	// bail early if no current value
	// possible if get_row_layout() is called before the_row()
	if ( ! $value ) {
		return false;
	}

	// format
	if ( $format ) {

		// vars
		$field = $loop['field'];

		// single row
		if ( acf_get_field_type_prop( $field['type'], 'have_rows' ) === 'single' ) {

			// format value
			$value = acf_format_value( $value, $loop['post_id'], $field );

			// multiple rows
		} else {

			// format entire value
			// - solves problem where cached value is incomplete
			// - no performance issues here thanks to cache
			$value = acf_format_value( $loop['value'], $loop['post_id'], $field );
			$value = acf_maybe_get( $value, $loop['i'] );
		}
	}

	// return
	return $value;
}

function get_row_index() {

	// vars
	$i      = (int) acf_get_loop( 'active', 'i' );
	$offset = (int) acf_get_setting( 'row_index_offset' );

	// return
	return $offset + $i;
}

function the_row_index() {
	echo intval( get_row_index() );
}


/**
 * This function is used inside a 'has_sub_field' while loop to return a sub field object
 *
 * @since   5.3.8
 *
 * @param   $selector (string)
 * @return  (array)
 */
function get_row_sub_field( $selector ) {

	// vars
	$row = acf_get_loop( 'active' );

	// bail early if no row
	if ( ! $row ) {
		return false;
	}

	// attempt to find sub field
	$sub_field = acf_get_sub_field( $selector, $row['field'] );

	// bail early if no field
	if ( ! $sub_field ) {
		return false;
	}

	// update field's name based on row data
	$sub_field['name'] = "{$row['name']}_{$row['i']}_{$sub_field['name']}";

	// return
	return $sub_field;
}


/**
 * This function is used inside a 'has_sub_field' while loop to return a sub field value
 *
 * @since   5.3.8
 *
 * @param   $selector (string)
 * @return  (mixed)
 */
function get_row_sub_value( $selector ) {

	// vars
	$row = acf_get_loop( 'active' );

	// bail early if no row
	if ( ! $row ) {
		return null;
	}

	// return value
	if ( isset( $row['value'][ $row['i'] ][ $selector ] ) ) {
		return $row['value'][ $row['i'] ][ $selector ];
	}

	// return
	return null;
}


/**
 * This function will find the current loop and unset it from the global array.
 * To be used when loop finishes or a break is used
 *
 * @since   5.0.0
 *
 * @param   $hard_reset (boolean) completely wipe the global variable, or just unset the active row
 * @return  (boolean)
 */
function reset_rows() {

	// remove last loop
	acf_remove_loop( 'active' );

	// return
	return true;
}


/**
 * This function is used inside a while loop to return either true or false (loop again or stop).
 * When using a repeater or flexible content field, it will loop through the rows until
 * there are none left or a break is detected
 *
 * @since   1.0.3
 *
 * @param   $field_name (string) the field name
 * @param   $post_id (mixed) the post_id of which the value is saved against
 * @return  (boolean)
 */
function has_sub_field( $field_name, $post_id = false ) {

	// vars
	$r = have_rows( $field_name, $post_id );

	// if has rows, progress through 1 row for the while loop to work
	if ( $r ) {
		the_row();
	}

	// return
	return $r;
}

/**
 * Alias of has_sub_field
 */
function has_sub_fields( $field_name, $post_id = false ) {
	return has_sub_field( $field_name, $post_id );
}


/**
 * This function is used inside a 'has_sub_field' while loop to return a sub field value
 *
 * @since 1.0.3
 *
 * @param string  $selector     The field name or key.
 * @param boolean $format_value Whether or not to format the value as described above.
 * @param boolean $escape_html  If we're formatting the value, make sure it's also HTML safe.
 *
 * @return mixed
 */
function get_sub_field( $selector = '', $format_value = true, $escape_html = false ) {

	// get sub field
	$sub_field = get_sub_field_object( $selector, $format_value, true, $escape_html );

	// bail early if no sub field
	if ( ! $sub_field ) {
		return false;
	}

	// return
	return $sub_field['value'];
}


/**
 * This function is the same as echo get_sub_field(), but will escape the value for safe HTML output.
 *
 * @since   1.0.3
 *
 * @param string  $field_name   The field name.
 * @param boolean $format_value Enable formatting of value. When false, the field value will be escaped at this level with `acf_esc_html`. Default true.
 *
 * @return void
 */
function the_sub_field( $field_name, $format_value = true ) {
	$field = get_sub_field_object( $field_name, $format_value, true, $format_value );
	$value = ( is_array( $field ) && isset( $field['value'] ) ) ? $field['value'] : false;

	if ( is_array( $value ) ) {
		$value = implode( ', ', $value );
	}

	// If we're not a scalar we'd throw an error, so return early for safety.
	if ( ! is_scalar( $value ) ) {
		return;
	}

	// If $format_value is false, we've not been able to apply field level escaping as we're giving the raw DB value. Escape the output with `acf_esc_html`.
	if ( ! $format_value ) {
		$value = acf_esc_html( $value );
	}

	$unescaped_field = get_sub_field_object( $field_name, $format_value, true, false );
	$unescaped_value = ( is_array( $unescaped_field ) && isset( $unescaped_field['value'] ) ) ? $unescaped_field['value'] : false;
	if ( is_array( $unescaped_value ) ) {
		$unescaped_value = implode( ', ', $unescaped_value );
	}

	if ( ! is_scalar( $unescaped_value ) ) {
		$unescaped_value = false;
	}

	$field_type = is_array( $field ) && isset( $field['type'] ) ? $field['type'] : 'text';
	if ( apply_filters( 'acf/the_field/allow_unsafe_html', false, $field_name, 'sub_field', $field_type, $field ) ) {
		$value = $unescaped_value;
	} elseif ( $unescaped_value !== false && (string) $value !== (string) $unescaped_value ) {
		do_action( 'acf/removed_unsafe_html', __FUNCTION__, $field_name, $field, false );
	}

	echo $value; //phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside get_sub_field_object where necessary.
}


/**
 * This function is used inside a 'has_sub_field' while loop to return a sub field object
 *
 * @since 3.5.8.1
 *
 * @param string  $selector     The field name or key.
 * @param boolean $format_value Whether to format the field value.
 * @param boolean $load_value   Whether to load the field value.
 * @param boolean $escape_html  Should the field return a HTML safe formatted value.
 *
 * @return mixed
 */
function get_sub_field_object( $selector, $format_value = true, $load_value = true, $escape_html = false ) {

	$row = acf_get_loop( 'active' );

	// bail early if no row
	if ( ! $row ) {
		return false;
	}

	// attempt to find sub field
	$sub_field = get_row_sub_field( $selector );

	// bail early if no sub field
	if ( ! $sub_field ) {
		return false;
	}

	// load value
	if ( $load_value ) {
		$sub_field['value'] = get_row_sub_value( $sub_field['key'] );
	}

	// escape html is only compatible when formatting the value too
	if ( ! $format_value && $escape_html ) {
		_doing_it_wrong( __FUNCTION__, __( 'Returning an escaped HTML value is only possible when format_value is also true. The field value has not been returned for security.', 'acf' ), '6.2.6' ); //phpcs:ignore -- escape not required.
		$sub_field['value'] = false;
	}

	// format value
	if ( $load_value && $format_value ) {
		if ( $escape_html ) {
			// return the escaped HTML version if requested.
			if ( acf_field_type_supports( $sub_field['type'], 'escaping_html' ) ) {
				$sub_field['value'] = acf_format_value( $sub_field['value'], $row['post_id'], $sub_field, true );
			} else {
				$new_value = acf_format_value( $sub_field['value'], $row['post_id'], $sub_field );
				if ( is_array( $new_value ) ) {
					$sub_field['value'] = map_deep( $new_value, 'acf_esc_html' );
				} else {
					$sub_field['value'] = acf_esc_html( $new_value );
				}
			}
		} else {
			// get value for field
			$sub_field['value'] = acf_format_value( $sub_field['value'], $row['post_id'], $sub_field );
		}
	}

	// return
	return $sub_field;
}


/**
 * This function will return a string representation of the current row layout within a 'have_rows' loop
 *
 * @since   3.0.6
 *
 * @return mixed
 */
function get_row_layout() {

	// vars
	$row = get_row();

	// return
	if ( isset( $row['acf_fc_layout'] ) ) {
		return $row['acf_fc_layout'];
	}

	// return
	return false;
}

/**
 * This function is used to add basic shortcode support for the ACF plugin
 * eg. [acf field="heading" post_id="123" format_value="1"]
 *
 * @since 1.1.1
 *
 * @param array $atts The shortcode attributes.
 *
 * @return string|void
 */
function acf_shortcode( $atts ) {
	// Return if the ACF shortcode is disabled.
	if ( ! acf_get_setting( 'enable_shortcode' ) ) {
		if ( is_preview() ) {
			return apply_filters( 'acf/shortcode/disabled_message', esc_html__( '[The ACF shortcode is disabled on this site]', 'acf' ) );
		} else {
			return;
		}
	}

	if ( function_exists( 'wp_is_block_theme' ) && wp_is_block_theme() ) {
		// Prevent the ACF shortcode in FSE block template parts by default.
		if ( ! doing_filter( 'the_content' ) && ! apply_filters( 'acf/shortcode/allow_in_block_themes_outside_content', false ) ) {
			return;
		}
	}

	// Limit previews of ACF shortcode data for users without publish_posts permissions.
	$preview_capability = apply_filters( 'acf/shortcode/preview_capability', 'publish_posts' );
	if ( is_preview() && ! current_user_can( $preview_capability ) ) {
		return apply_filters( 'acf/shortcode/preview_capability_message', esc_html__( '[ACF shortcode value disabled for preview]', 'acf' ) );
	}

	// Mitigate issue where some AJAX requests can return ACF field data.
	$ajax_capability = apply_filters( 'acf/ajax/shortcode_capability', 'edit_posts' );
	if ( wp_doing_ajax() && ( $ajax_capability !== false ) && ! current_user_can( $ajax_capability ) ) {
		return;
	}

	$atts = shortcode_atts(
		array(
			'field'        => '',
			'post_id'      => false,
			'format_value' => true,
		),
		$atts,
		'acf'
	);

	// Decode the post ID for filtering.
	$post_id         = acf_get_valid_post_id( $atts['post_id'] );
	$decoded_post_id = acf_decode_post_id( $post_id );

	// Don't output fields of a password-protected post until the password has been entered.
	if ( acf_post_password_required( $post_id ) ) {
		return;
	}

	// WooCommerce orders are never public. With HPOS, PRO decodes an order's numeric ID to `woo_order`.
	$is_woo_order = $decoded_post_id['type'] === 'woo_order';

	// If we've decoded to a post or an order, ensure it's publicly visible.
	if ( $atts['post_id'] !== false && ( $decoded_post_id['type'] === 'post' || $is_woo_order ) ) {
		$is_current_post = false;

		if ( ! $is_woo_order ) {
			$current_post_id = acf_decode_post_id( acf_get_valid_post_id() );

			// In previews the current post resolves to its latest revision, so the revision's parent also counts as the current post.
			if ( $current_post_id['type'] === 'post' && $current_post_id['id'] ) {
				$is_current_post = in_array( $decoded_post_id['id'], array( $current_post_id['id'], wp_is_post_revision( $current_post_id['id'] ) ), true );
			}
		}

		$is_public = ! $is_woo_order && is_post_publicly_viewable( $decoded_post_id['id'] );

		/**
		 * Filters whether the shortcode blocks fields from a post that isn't publicly viewable, or from a WooCommerce order.
		 *
		 * @since 6.8.13 Added the `$decoded_post_id` parameter.
		 *
		 * @param boolean $prevent_access  Whether to block the fields. Default true.
		 * @param array   $decoded_post_id The decoded post ID, with `type` (`post` or `woo_order`) and `id`.
		 */
		if ( ! $is_current_post && ! $is_public && apply_filters( 'acf/shortcode/prevent_access_to_fields_on_non_public_posts', true, $decoded_post_id ) ) {
			if ( is_preview() ) {
				return apply_filters( 'acf/shortcode/post_not_public_message', esc_html__( '[The ACF shortcode cannot display fields from non-public posts]', 'acf' ) );
			} else {
				return;
			}
		}
	}

	// Break self-referential shortcode recursion (the value store only caches after formatting).
	// Key on blog ID, decoded type/ID (`123` matches `post_123`), and resolved field name (key matches name).
	$rendering_field = acf_maybe_get_field( $atts['field'], $post_id );
	$rendering_key   = implode(
		':',
		array(
			get_current_blog_id(),
			$decoded_post_id['type'],
			$decoded_post_id['id'],
			$rendering_field ? $rendering_field['name'] : $atts['field'],
		)
	);
	$rendering       = acf_get_store( 'shortcode-rendering' );

	if ( ! $rendering ) {
		$rendering = acf_register_store( 'shortcode-rendering' );
	}

	// Reject unsupported or disallowed fields before reading/formatting values (which runs nested shortcodes in WYSIWYG fields).
	$field_type = is_array( $rendering_field ) && isset( $rendering_field['type'] ) ? $rendering_field['type'] : 'text';

	$is_cross_object = _acf_shortcode_reads_cross_object( $atts['post_id'], $decoded_post_id );

	if ( ! acf_field_type_supports( $field_type, 'bindings', true ) ) {
		if ( is_preview() ) {
			return apply_filters( 'acf/shortcode/field_not_supported_message', '[' . esc_html__( 'The requested ACF field type does not support output in bindings or the ACF Shortcode.', 'acf' ) . ']' );
		} else {
			return;
		}
	}

	$field_not_allowed = isset( $rendering_field['allow_in_bindings'] ) && ! $rendering_field['allow_in_bindings'];

	// Check object-level visibility for non-post targets (terms, comments, sites).
	if ( ! $field_not_allowed && ! acf_shortcode_can_read_object( $decoded_post_id, $rendering_field ) ) {
		/**
		 * Filters whether the shortcode blocks fields on non-public objects (private taxonomies, comments, sites).
		 *
		 * @since 6.8.13
		 *
		 * @param boolean     $prevent_access  Whether to block the field. Default true.
		 * @param array       $decoded_post_id The decoded post ID (`type` and `id`).
		 * @param array|false $field           The field array, or false if not found.
		 */
		$field_not_allowed = apply_filters( 'acf/shortcode/prevent_access_to_non_public_fields', true, $decoded_post_id, $rendering_field );
	}

	// Verify key-based lookups match the field key stored alongside the value.
	if ( ! $field_not_allowed && $rendering_field && acf_is_field_key( $atts['field'] ) ) {
		$field_not_allowed = ! acf_shortcode_value_belongs_to_field( $post_id, $rendering_field, $is_cross_object );
	}

	if ( $field_not_allowed ) {
		if ( is_preview() ) {
			return apply_filters( 'acf/shortcode/field_not_allowed_message', '[' . esc_html__( 'The requested ACF field is not allowed to be output in bindings or the ACF Shortcode.', 'acf' ) . ']' );
		} else {
			return;
		}
	}

	if ( $is_cross_object ) {
		$content_author = acf_get_shortcode_content_author();

		if ( $content_author !== null && ! acf_shortcode_author_can_read( $content_author, $decoded_post_id, $rendering_field ) ) {
			if ( is_preview() ) {
				/**
				 * Filters the preview message shown when the content author lacks permission for the target field.
				 *
				 * @since 6.8.13
				 *
				 * @param string $message The preview message.
				 */
				return apply_filters( 'acf/shortcode/content_author_not_allowed_message', '[' . esc_html__( 'The author of this content is not allowed to display this field with the ACF shortcode.', 'acf' ) . ']' );
			} else {
				return;
			}
		}

		/**
		 * Filters whether non-post/non-term shortcodes are blocked inside formatted field values (e.g. WYSIWYG).
		 *
		 * @since 6.8.13
		 *
		 * @param boolean     $prevent_access  Whether to block the field. Default true.
		 * @param array       $decoded_post_id The decoded post ID (`type` and `id`).
		 * @param array|false $field           The field array, or false if not found.
		 */
		if ( doing_filter( 'acf_the_content' ) && apply_filters( 'acf/shortcode/prevent_access_in_field_values', true, $decoded_post_id, $rendering_field ) ) {
			if ( is_preview() ) {
				/**
				 * Filters the preview message shown when a shortcode is blocked inside another field's value.
				 *
				 * @since 6.8.13
				 *
				 * @param string $message The preview message.
				 */
				return apply_filters( 'acf/shortcode/field_value_not_allowed_message', '[' . esc_html__( 'The ACF shortcode cannot display this field inside another field\'s value.', 'acf' ) . ']' );
			} else {
				return;
			}
		}
	}

	if ( $rendering->has( $rendering_key ) ) {
		if ( is_preview() ) {
			/**
			 * Filters the preview message shown when a shortcode recursively references itself.
			 *
			 * @since 6.8.13
			 *
			 * @param string $message The preview message.
			 */
			return apply_filters( 'acf/shortcode/recursion_message', '[' . esc_html__( 'The ACF shortcode cannot display a field inside its own value.', 'acf' ) . ']' );
		} else {
			return;
		}
	}

	$rendering->set( $rendering_key, true );

	$filter_applied = false;

	try {
		if ( ! apply_filters( 'acf/prevent_access_to_unknown_fields', false ) ) {
			$filter_applied = true;
			add_filter( 'acf/prevent_access_to_unknown_fields', '__return_true' );
		}

		// Try to get the field value, ensuring any non-safe HTML is stripped from wysiwyg fields via `acf_the_content`
		$field = get_field_object( $atts['field'], $post_id, $atts['format_value'], true, true );
		$value = $field ? $field['value'] : get_field( $atts['field'], $post_id, $atts['format_value'], true );

		if ( apply_filters( 'acf/shortcode/prevent_access', false, $atts, $decoded_post_id['id'], $decoded_post_id['type'], $field_type, $field ) ) {
			return;
		}

		// Temporarily always get the unescaped version for action comparison.
		$unescaped_value = get_field( $atts['field'], $post_id, $atts['format_value'], false );
	} finally {
		// Remove the filter preventing access to unknown fields now we've got all the values, or returned early.
		if ( $filter_applied ) {
			remove_filter( 'acf/prevent_access_to_unknown_fields', '__return_true' );
		}

		$rendering->remove( $rendering_key );
	}

	// Reduce User data to IDs. The escaped value is rebuilt from the reduced value, as escaping turns user objects into false.
	if ( acf_bindings_should_reduce_user_data( $field, $post_id, 'shortcode' ) ) {
		$unescaped_value = acf_bindings_reduce_user_value( $unescaped_value, $field );

		if ( $atts['format_value'] ) {
			$value = map_deep( $unescaped_value, 'acf_esc_html' );
		}
	}

	$value           = acf_bindings_flatten_value( $value );
	$unescaped_value = acf_bindings_flatten_value( $unescaped_value );

	if ( null === $unescaped_value ) {
		$unescaped_value = false;
	}

	// Handle getting the unescaped version if we're allowed unsafe html.
	if ( apply_filters( 'acf/shortcode/allow_unsafe_html', false, $atts, $field_type, $field ) ) {
		$value = $unescaped_value;
	} elseif ( $unescaped_value !== false && (string) $value !== (string) $unescaped_value ) {
		do_action( 'acf/removed_unsafe_html', __FUNCTION__, $atts['field'], $field, $post_id );
	}

	return $value;
}
add_shortcode( 'acf', 'acf_shortcode' );

/**
 * Checks whether the shortcode may read fields from a non-post object.
 *
 * @since 6.8.13
 *
 * @param array       $decoded_post_id The decoded post ID (`type` and `id`).
 * @param array|false $field           The field array, or false if not found.
 * @return boolean
 */
function acf_shortcode_can_read_object( $decoded_post_id, $field ) {
	switch ( $decoded_post_id['type'] ) {
		case 'term':
			// Require a publicly viewable taxonomy (blocks menus and private taxonomies).
			$term = get_term( (int) $decoded_post_id['id'] );
			return $term instanceof WP_Term && is_taxonomy_viewable( $term->taxonomy );

		case 'comment':
		case 'blog':
			// Comment and site fields require explicit opt-in via allow_in_bindings.
			return is_array( $field ) && ! empty( $field['allow_in_bindings'] );

		default:
			return true;
	}
}

/**
 * Checks whether the stored value for a field-key shortcode lookup belongs to that field.
 *
 * Prevents an opted-in field from reading another field's meta under the same name.
 * When `$strict` is false (posts/terms), mismatched keys are allowed unless their owner field is disallowed.
 *
 * @since 6.8.13
 *
 * @param integer|string $post_id The ACF post ID.
 * @param array          $field   The field array.
 * @param boolean        $strict  Whether the stored field key must match exactly.
 * @return boolean
 */
function acf_shortcode_value_belongs_to_field( $post_id, $field, $strict ) {
	$reference = acf_get_reference( $field['name'], $post_id );

	if ( $reference ) {
		// Seamless Clone sub fields may be stored under `__key`.
		if ( $reference === $field['key'] || ( isset( $field['__key'] ) && $reference === $field['__key'] ) ) {
			return true;
		}

		if ( $strict ) {
			return false;
		}

		$owner = acf_get_field( $reference );

		// Resolve seamless Clone compound keys (e.g. `field_clone_field_original`) to the original field.
		for ( $offset = strpos( $reference, '_field_' ); ! $owner && false !== $offset; $offset = strpos( $reference, '_field_', $offset + 1 ) ) {
			$owner = acf_get_field( substr( $reference, $offset + 1 ) );
		}

		return ! $owner || ( acf_field_type_supports( $owner['type'], 'bindings', true ) && ! ( isset( $owner['allow_in_bindings'] ) && ! $owner['allow_in_bindings'] ) );
	}

	if ( ! $strict ) {
		return true;
	}

	// Allow default values when no meta is stored.
	$value = acf_get_metadata_by_field( $post_id, $field );

	return null === $value || false === $value;
}

/**
 * Returns the author ID of the content currently executing an ACF shortcode, or null if trusted.
 *
 * Attributes content inside `the_content`, generated excerpts (`get_the_excerpt`), and `core/latest-posts`
 * to the relevant post's author, and AJAX requests outside `the_content` to the current user.
 * Other contexts (e.g. theme templates, widgets, or no current post) return null.
 *
 * @since 6.8.13
 *
 * @return integer|null Author ID, 0 for an unauthored post, or null if trusted.
 */
function acf_get_shortcode_content_author() {
	if ( ! doing_filter( 'the_content' ) && ! acf_get_data( 'shortcode_rendering_latest_posts' ) ) {
		return wp_doing_ajax() ? get_current_user_id() : null;
	}

	$post    = get_post();
	$post_id = $post ? $post->ID : 0;

	// During wp_trim_excerpt(), attribute only its own `the_content` pass (matching depth and unchanged global `$post`)
	// to the excerpted post so nested `the_content` calls use their own post's author.
	if ( doing_filter( 'get_the_excerpt' ) ) {
		$excerpt_stack = acf_get_data( 'shortcode_excerpt_author_stack' );
		$current       = is_array( $excerpt_stack ) ? end( $excerpt_stack ) : false;
		$content_depth = count( array_keys( (array) ( $GLOBALS['wp_current_filter'] ?? array() ), 'the_content', true ) );

		if ( is_array( $current ) && $post_id === $current['global_post_id'] && $content_depth === $current['content_depth'] ) {
			// Verify `get_the_excerpt` is still live on the call stack (a caught exception leaves wp_current_filter dirty).
			$excerpt_hook = $GLOBALS['wp_filter']['get_the_excerpt'] ?? null;
			$is_live      = false;

			if ( $excerpt_hook instanceof WP_Hook ) {
				foreach ( debug_backtrace( DEBUG_BACKTRACE_PROVIDE_OBJECT | DEBUG_BACKTRACE_IGNORE_ARGS ) as $frame ) { // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Verifies active hook invocation after caught exceptions.
					if ( isset( $frame['object'] ) && $frame['object'] === $excerpt_hook && 'apply_filters' === ( $frame['function'] ?? '' ) ) {
						$is_live = true;
						break;
					}
				}
			}

			if ( $is_live ) {
				return acf_get_shortcode_post_author( $current['excerpt_post_id'] );
			}

			acf_set_data( 'shortcode_excerpt_author_stack', array() );
		}
	}

	return $post ? acf_get_shortcode_post_author( $post_id ) : null;
}

/**
 * Wraps `core/latest-posts` so WP 7.1+ full content checks each listed post's author (including outside `the_content`),
 * then encodes any leftover `[acf` tags in the block output.
 *
 * @since 6.8.13
 * @internal
 *
 * @param array  $args       Block type arguments.
 * @param string $block_type Block type name.
 * @return array
 */
function _acf_track_latest_posts( $args, $block_type ) {
	if ( 'core/latest-posts' !== $block_type || empty( $args['render_callback'] ) || ! is_callable( $args['render_callback'] ) ) {
		return $args;
	}

	$render_callback         = $args['render_callback'];
	$args['render_callback'] = function ( ...$render_args ) use ( $render_callback ) {
		$rendering = (int) acf_get_data( 'shortcode_rendering_latest_posts' );
		acf_set_data( 'shortcode_rendering_latest_posts', $rendering + 1 );

		try {
			return acf_encode_acf_shortcodes_if_enabled( call_user_func_array( $render_callback, $render_args ) );
		} finally {
			acf_set_data( 'shortcode_rendering_latest_posts', $rendering );
		}
	};

	return $args;
}
add_filter( 'register_block_type_args', '_acf_track_latest_posts', 10, 2 );

/**
 * Records the excerpted post, current global post, and `the_content` depth while `get_the_excerpt` runs.
 *
 * @since 6.8.13
 * @internal
 *
 * @param string               $excerpt The post excerpt.
 * @param WP_Post|integer|null $post    The excerpted post or its ID.
 * @return string
 */
function _acf_start_excerpt_shortcode_author( $excerpt, $post = null ) {
	$stack           = acf_get_data( 'shortcode_excerpt_author_stack' );
	$stack           = is_array( $stack ) ? $stack : array();
	$excerpt_post_id = $post instanceof WP_Post ? $post->ID : (int) $post;
	$global_post     = get_post();
	$content_depth   = count( array_keys( (array) ( $GLOBALS['wp_current_filter'] ?? array() ), 'the_content', true ) );

	$stack[] = $excerpt_post_id ? array(
		'excerpt_post_id' => $excerpt_post_id,
		'global_post_id'  => $global_post ? $global_post->ID : 0,
		'content_depth'   => $content_depth + 1,
	) : null;

	acf_set_data( 'shortcode_excerpt_author_stack', $stack );

	return $excerpt;
}
add_filter( 'get_the_excerpt', '_acf_start_excerpt_shortcode_author', 9, 2 );

/**
 * Pops the excerpted post entry after `get_the_excerpt` finishes.
 *
 * @since 6.8.13
 * @internal
 *
 * @param string $excerpt The post excerpt.
 * @return string
 */
function _acf_end_excerpt_shortcode_author( $excerpt ) {
	$stack = acf_get_data( 'shortcode_excerpt_author_stack' );

	if ( is_array( $stack ) && ! empty( $stack ) ) {
		array_pop( $stack );
		acf_set_data( 'shortcode_excerpt_author_stack', $stack );
	}

	return $excerpt;
}
add_filter( 'get_the_excerpt', '_acf_end_excerpt_shortcode_author', PHP_INT_MAX );

/**
 * Encodes cross-object, escaped, unterminated, and trailing `[acf` fragments in synced patterns by untrusted authors.
 *
 * Leaves clean post/term reads and trusted patterns untouched so normal reads and pattern overrides keep working.
 *
 * @since 6.8.13
 * @internal
 *
 * @param string $block_content Rendered block HTML.
 * @param array  $parsed_block  Parsed block array.
 * @return string
 */
function _acf_track_synced_pattern_shortcodes( $block_content, $parsed_block ) {
	$pattern_id = (int) ( $parsed_block['attrs']['ref'] ?? 0 );

	if ( ! $pattern_id || ! is_string( $block_content ) || strpos( $block_content, '[' ) === false || ! acf_get_setting( 'enable_shortcode' ) ) {
		return $block_content;
	}

	if ( acf_shortcode_author_can_read( acf_get_shortcode_post_author( $pattern_id ), acf_decode_post_id( $pattern_id ), false ) ) {
		return $block_content;
	}

	// Encode trailing `[`, `[a`, or `[ac` so adjacent untrusted patterns can't concatenate into `[acf`.
	$encode_trailing = function ( $text ) {
		return preg_replace( '/\[(?=a?c?$)/', '&#091;', $text ) ?? $text;
	};

	if ( strpos( $block_content, '[acf' ) === false ) {
		return $encode_trailing( $block_content );
	}

	if ( ! preg_match_all( '/' . get_shortcode_regex( array( 'acf' ) ) . '/', $block_content, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
		return $encode_trailing( acf_encode_acf_shortcodes( $block_content ) );
	}

	$reads_cross_object = function ( $raw_atts ) {
		$atts    = shortcode_parse_atts( $raw_atts );
		$post_id = is_array( $atts ) && isset( $atts['post_id'] ) ? $atts['post_id'] : false;

		return _acf_shortcode_reads_cross_object( $post_id, acf_decode_post_id( acf_get_valid_post_id( $post_id ) ) );
	};

	$result = '';
	$cursor = 0;

	foreach ( $matches as $shortcode ) {
		$full   = $shortcode[0][0];
		$offset = $shortcode[0][1];

		// Encode any unmatched `[acf` before this match (e.g. an unterminated `[acf ...` left open for a later `]`).
		$result .= acf_encode_acf_shortcodes( substr( $block_content, $cursor, $offset - $cursor ) );
		$cursor  = $offset + strlen( $full );

		// Encode escaped `[[acf ...]]` so a later shortcode pass outside `the_content` can't execute it.
		if ( '[' === $shortcode[1][0] && ']' === $shortcode[6][0] ) {
			$result .= acf_encode_acf_shortcodes( substr( $full, 1, -1 ) );
			continue;
		}

		$attr_text = $shortcode[3][0];
		$open_tag  = '[acf' . $attr_text . ']';

		// Also encode when `[` or `<` appears inside attributes or wptexturize() alters the tag before priority 11.
		if ( strpos( $attr_text, '[' ) !== false || strpos( $attr_text, '<' ) !== false || $reads_cross_object( $attr_text ) || wptexturize( $open_tag ) !== $open_tag ) {
			$result .= acf_encode_acf_shortcodes( $full );
		} else {
			$keep_len = strlen( $shortcode[1][0] ) + 1;
			$result  .= substr( $full, 0, $keep_len ) . acf_encode_acf_shortcodes( substr( $full, $keep_len ) );
		}
	}

	return $encode_trailing( $result . acf_encode_acf_shortcodes( substr( $block_content, $cursor ) ) );
}
add_filter( 'render_block_core/block', '_acf_track_synced_pattern_shortcodes', 1, 2 );

/**
 * Encodes `[acf` tags inside `alt` and `aria-label` attributes on featured-image markup in Cover / Media & Text blocks.
 *
 * @since 6.8.13
 * @internal
 *
 * @param string $html Rendered block HTML.
 * @return string
 */
function _acf_encode_block_image_alt_shortcodes( $html ) {
	return preg_replace_callback(
		'/<(?:img|div)\b[^>]*\b(?:alt|aria-label)=(?:"[^"]*"|\'[^\']*\')[^>]*>/i',
		function ( $tag_match ) {
			return preg_replace_callback(
				'/\b(alt|aria-label)=("[^"]*"|\'[^\']*\')/i',
				function ( $attr ) {
					return $attr[1] . '=' . acf_encode_acf_shortcodes( $attr[2] );
				},
				$tag_match[0]
			) ?? $tag_match[0];
		},
		$html
	) ?? $html;
}

/**
 * Encodes leftover `[acf` tags in bound blocks and core dynamic blocks that print external text or attributes.
 *
 * Covers blocks using Block Bindings (other than `core/pattern-overrides`), dynamic core blocks without inner
 * content/blocks (Post Title, Post Excerpt, Post Terms, Tag Cloud, Author Name/Bio, Comments Form, Search, Read
 * More, Avatar, RSS, etc.), listing legacy widgets, and featured-image alt text in Cover / Media & Text blocks.
 * Footnotes on the singular post being viewed inside `the_content` are left alone so they run normally at priority
 * 11 checked against that post's author.
 *
 * @since 6.8.13
 * @internal
 *
 * @param string        $block_content Rendered block HTML.
 * @param array         $parsed_block  Parsed block array.
 * @param WP_Block|null $block         Block instance.
 * @return string
 */
function _acf_check_core_block_shortcodes( $block_content, $parsed_block, $block = null ) {
	if ( ! is_string( $block_content ) || strpos( $block_content, '[acf' ) === false || ! $block instanceof WP_Block || ! acf_get_setting( 'enable_shortcode' ) ) {
		return $block_content;
	}

	// Blocks bound to external sources (e.g. core/post-meta, acf/field) print meta straight into the page before do_shortcode().
	if ( ! empty( $parsed_block['attrs']['metadata']['bindings'] ) && is_array( $parsed_block['attrs']['metadata']['bindings'] ) ) {
		foreach ( $parsed_block['attrs']['metadata']['bindings'] as $binding ) {
			if ( ! is_array( $binding ) || ( $binding['source'] ?? '' ) !== 'core/pattern-overrides' ) {
				return acf_encode_acf_shortcodes( $block_content );
			}
		}
	}

	$block_type = $block->name;

	if ( ! is_string( $block_type ) || strpos( $block_type, 'core/' ) !== 0 || ! $block->block_type || ! $block->block_type->is_dynamic() ) {
		return $block_content;
	}

	if ( in_array( $block_type, array( 'core/cover', 'core/media-text' ), true ) ) {
		return ! empty( $parsed_block['attrs']['useFeaturedImage'] ) ? _acf_encode_block_image_alt_shortcodes( $block_content ) : $block_content;
	}

	if ( 'core/legacy-widget' === $block_type ) {
		$id_base         = $parsed_block['attrs']['idBase'] ?? '';
		$listing_widgets = array( 'recent-posts', 'recent-comments', 'tag_cloud', 'rss', 'categories', 'archives' );

		return in_array( $id_base, $listing_widgets, true ) ? acf_encode_acf_shortcodes( $block_content ) : $block_content;
	}

	if ( in_array( $block_type, array( 'core/block', 'core/pattern', 'core/template-part' ), true ) ) {
		return $block_content;
	}

	if ( ! empty( $block->parsed_block['innerBlocks'] ) || '' !== trim( (string) ( $block->parsed_block['innerHTML'] ?? '' ) ) ) {
		return $block_content;
	}

	// Footnotes on the singular post itself inside `the_content` share the page's author and run normally at priority 11.
	if ( 'core/footnotes' === $block_type && doing_filter( 'the_content' ) && is_singular() && isset( $block->context['postId'] ) && (int) $block->context['postId'] === get_queried_object_id() ) {
		return $block_content;
	}

	return acf_encode_acf_shortcodes( $block_content );
}
add_filter( 'render_block', '_acf_check_core_block_shortcodes', 1, 3 );

// Encode leftover `[acf` tags after `the_content` and in oEmbed HTML (runs at `the_content` priority 8).
add_filter( 'the_content', 'acf_encode_acf_shortcodes_if_enabled', PHP_INT_MAX );
add_filter( 'embed_oembed_html', 'acf_encode_acf_shortcodes_if_enabled', PHP_INT_MAX );
add_filter( 'oembed_result', 'acf_encode_acf_shortcodes_if_enabled', PHP_INT_MAX );

/**
 * Returns whether a shortcode targets a non-post/non-term object (e.g. options, users, comments, sites).
 *
 * @since 6.8.13
 * @internal
 *
 * @param mixed $post_id         Raw `post_id` attribute, or false if omitted.
 * @param array $decoded_post_id Decoded post ID (`type` and `id`).
 * @return boolean
 */
function _acf_shortcode_reads_cross_object( $post_id, $decoded_post_id ) {
	// Block fields read without an explicit `post_id` belong to the current post's block.
	if ( false === $post_id && 'block' === $decoded_post_id['type'] ) {
		return false;
	}

	return ! in_array( $decoded_post_id['type'], array( 'post', 'term', 'woo_order' ), true );
}

/**
 * Checks whether a content author can display fields from a non-post/non-term object.
 *
 * @since 6.8.13
 *
 * @param integer     $author          Author user ID, or 0 for an unauthored post.
 * @param array       $decoded_post_id Decoded post ID (`type` and `id`).
 * @param array|false $field           The field array, or false if not found.
 * @return boolean
 */
function acf_shortcode_author_can_read( $author, $decoded_post_id, $field ) {
	// Require `$author > 0` because older WP versions allow user ID 0 to pass `edit_user` for ID 0.
	$is_own_profile = $decoded_post_id['type'] === 'user' && $author > 0 && (int) $decoded_post_id['id'] === $author;

	/**
	 * Filters the capability required to display cross-object fields via `[acf]` or keep synced patterns unchecked.
	 *
	 * Checked with `user_can( $author, $capability, $decoded_post_id['id'] )`. Return an empty value to disable.
	 *
	 * @since 6.8.13
	 *
	 * @param string      $capability      Required capability. Default 'edit_user' for own profile, 'edit_others_posts' otherwise.
	 * @param array       $decoded_post_id Decoded post ID (`type` and `id`).
	 * @param array|false $field           The field array, or false when checking patterns or front-end form submissions.
	 * @param integer     $author          Author or submitter user ID, or 0.
	 */
	$capability = apply_filters( 'acf/shortcode/cross_object_capability', $is_own_profile ? 'edit_user' : 'edit_others_posts', $decoded_post_id, $field, $author );

	return ! $capability || user_can( $author, $capability, $decoded_post_id['id'] );
}

/**
 * Returns the effective author ID for shortcode checks.
 *
 * Resolves revisions/autosaves to their parent post and honors `_acf_form_content_author` recorded when post content
 * was submitted through a front-end `acf_form()`.
 *
 * @since 6.8.13
 *
 * @param integer $post_id The post ID.
 * @return integer Author user ID, or 0 if unavailable.
 */
function acf_get_shortcode_post_author( $post_id ) {
	$post_id = (int) $post_id;
	$parent  = $post_id ? wp_is_post_revision( $post_id ) : false;

	// Avoid get_post( 0 ), which falls back to the global post.
	$post = $post_id ? get_post( $parent ? $parent : $post_id ) : null;

	if ( ! $post ) {
		return 0;
	}

	$post_author = (int) $post->post_author;
	$form_author = get_post_meta( $post->ID, '_acf_form_content_author', true );

	if ( '' !== $form_author && is_numeric( $form_author ) ) {
		$form_author = (int) $form_author;
		$decoded     = acf_decode_post_id( $post->ID );

		// Any untrusted form submitter other than the current `post_author` is treated as anonymous (0),
		// preventing both escalation to a reassigned admin and own-profile reads across different untrusted users.
		if ( ! acf_shortcode_author_can_read( $form_author, $decoded, false ) ) {
			return $form_author === $post_author ? $form_author : 0;
		}
	}

	return $post_author;
}

/**
 * Encodes `[` before `acf` as `&#091;` so later shortcode passes cannot execute it.
 *
 * Uses `&#091;` instead of `&#91;` because WordPress's `unescape_invalid_shortcodes()` decodes `&#91;` back to `[`.
 *
 * @since 6.8.13
 *
 * @param string $text The text.
 * @return string
 */
function acf_encode_acf_shortcodes( $text ) {
	if ( ! is_string( $text ) || strpos( $text, '[acf' ) === false ) {
		return $text;
	}

	return preg_replace( '/\[(?=acf(?![\w-]))/', '&#091;', $text ) ?? $text;
}

/**
 * Encodes `[acf` tags via acf_encode_acf_shortcodes() only when `enable_shortcode` is enabled.
 *
 * @since 6.8.13
 *
 * @param string $text The text.
 * @return string
 */
function acf_encode_acf_shortcodes_if_enabled( $text ) {
	if ( ! is_string( $text ) || strpos( $text, '[acf' ) === false || ! acf_get_setting( 'enable_shortcode' ) ) {
		return $text;
	}

	return acf_encode_acf_shortcodes( $text );
}

/**
 * Encodes `[acf` tags in comment output outside RSS/Atom feeds.
 *
 * @since 6.8.13
 * @internal
 *
 * @param string $text Comment text, excerpt, or author name.
 * @return string
 */
function _acf_encode_comment_shortcodes( $text ) {
	if ( is_feed() ) {
		return $text;
	}

	return acf_encode_acf_shortcodes_if_enabled( $text );
}
// Skip encoding plain-text comment getters in feeds (CDATA doesn't decode entities), but always encode `comment_text` (HTML).
add_filter( 'get_comment_text', '_acf_encode_comment_shortcodes' );
add_filter( 'get_comment_excerpt', '_acf_encode_comment_shortcodes' );
add_filter( 'get_comment_author', '_acf_encode_comment_shortcodes' );
add_filter( 'comment_text', 'acf_encode_acf_shortcodes_if_enabled', 1 );
add_filter( 'comment_text', 'acf_encode_acf_shortcodes_if_enabled', 26 );

/**
 * Checks whether a User field's value should be reduced to user IDs before it is
 * output by the [acf] shortcode or an ACF block binding.
 *
 * Both render into pages that anyone can view, so unlike the REST API this isn't
 * gated on a capability. Only User fields are handled: field types that can contain
 * a User field, such as Group and Clone, can't be output through bindings, and
 * acf_bindings_flatten_value() outputs nothing for the nested arrays they'd produce.
 *
 * @since 6.8.11
 *
 * @param array|false    $field   The field array.
 * @param integer|string $post_id The ACF post ID the value is loaded from.
 * @param string         $context Where the value is output. Either 'shortcode' or 'bindings'.
 * @return boolean
 */
function acf_bindings_should_reduce_user_data( $field, $post_id, $context ) {
	if ( ! is_array( $field ) || empty( $field['type'] ) || 'user' !== $field['type'] ) {
		return false;
	}

	/**
	 * Filters whether the [acf] shortcode and ACF block bindings may output full User field data.
	 *
	 * By default, User field values are reduced to user IDs, so personal data such as
	 * email addresses isn't displayed to visitors. Returning true skips that reduction.
	 * Only values that can be output as text are displayed, so a single User field
	 * returning an array outputs its data as a comma separated list, but multiple users
	 * returned as arrays or objects still output nothing.
	 *
	 * @since 6.8.11
	 *
	 * @param boolean        $allow   Whether to output full User field data. Default false.
	 * @param array          $field   The field array.
	 * @param integer|string $post_id The ACF post ID the value is loaded from.
	 * @param string         $context Where the value is output. Either 'shortcode' or 'bindings'.
	 */
	return ! apply_filters( 'acf/bindings/allow_user_data', false, $field, $post_id, $context );
}

/**
 * Reduces a formatted User field value to user IDs.
 *
 * User arrays and objects become integer IDs. Scalar values, such as IDs or text that
 * a format_value filter has already produced, are left as they are, so numeric-looking
 * text such as '007' isn't cast to an integer.
 *
 * @since 6.8.11
 *
 * @param mixed $value The formatted User field value.
 * @param array $field The field array.
 * @return mixed
 */
function acf_bindings_reduce_user_value( $value, $field ) {
	$to_id = static function ( $user ) {
		return ( is_array( $user ) || is_object( $user ) ) ? acf_idval( $user ) : $user;
	};

	if ( ! empty( $field['multiple'] ) && is_array( $value ) ) {
		return array_map( $to_id, $value );
	}

	return $value ? $to_id( $value ) : $value;
}

/**
 * Flattens a field value for output by the [acf] shortcode or an ACF block binding.
 *
 * Arrays are joined into a comma separated list when every item is scalar. Anything
 * that can't be converted to a string, such as post or user objects, returns null.
 *
 * @since 6.8.11
 *
 * @param mixed $value The field value.
 * @return string|integer|float|boolean|null
 */
function acf_bindings_flatten_value( $value ) {
	if ( is_array( $value ) ) {
		foreach ( $value as $item ) {
			if ( null !== $item && ! is_scalar( $item ) ) {
				return null;
			}
		}

		$value = implode( ', ', $value );
	}

	return is_scalar( $value ) ? $value : null;
}

/**
 * The internal ACF function to save a value passed to an API function, such as update_field().
 *
 * Values passed by code weren't submitted by a user, even when the code runs during a user-submitted
 * save, such as from an `acf/update_value` callback, so they aren't checked like submitted values.
 *
 * @since 6.8.11
 *
 * @param mixed          $value   The value to save.
 * @param integer|string $post_id The ACF post ID to save the value to.
 * @param array          $field   The field array.
 * @return boolean
 */
function _acf_update_api_value( $value, $post_id, $field ) {
	$was_saving_submitted = acf_get_data( 'acf_saving_submitted_values' );
	acf_set_data( 'acf_saving_submitted_values', false );

	try {
		return acf_update_value( $value, $post_id, $field );
	} finally {
		acf_set_data( 'acf_saving_submitted_values', $was_saving_submitted );
	}
}


/**
 * This function will update a value in the database
 *
 * @since   3.1.9
 *
 * @param string $selector The field name or key.
 * @param mixed  $value    The value to save in the database.
 * @param mixed  $post_id  The post_id of which the value is saved against.
 *
 * @return boolean
 */
function update_field( $selector, $value, $post_id = false ) {

	// filter post_id
	$post_id = acf_get_valid_post_id( $post_id );

	// get field
	$field = acf_maybe_get_field( $selector, $post_id, false );

	// create dummy field
	if ( ! $field ) {
		$field = acf_get_valid_field(
			array(
				'name' => $selector,
				'key'  => '',
				'type' => '',
			)
		);
	}

	// save
	return _acf_update_api_value( $value, $post_id, $field );
}


/**
 * This function will update a value of a sub field in the database
 *
 * @since   5.0.0
 *
 * @param   $selector (mixed) the sub field name or key, or an array of ancestors
 * @param   $value (mixed) the value to save in the database
 * @param   $post_id (mixed) the post_id of which the value is saved against
 *
 * @return  boolean
 */
function update_sub_field( $selector, $value, $post_id = false ) {

	// vars
	$sub_field = false;

	// get sub field
	if ( is_array( $selector ) ) {
		$post_id   = acf_get_valid_post_id( $post_id );
		$sub_field = acf_maybe_get_sub_field( $selector, $post_id, false );
	} else {
		$post_id   = acf_get_loop( 'active', 'post_id' );
		$sub_field = get_row_sub_field( $selector );
	}

	// bail early if no sub field
	if ( ! $sub_field ) {
		return false;
	}

	// update
	return _acf_update_api_value( $value, $post_id, $sub_field );
}


/**
 * This function will remove a value from the database
 *
 * @since   3.1.9
 *
 * @param   $selector (string) the field name or key
 * @param   $post_id (mixed) the post_id of which the value is saved against
 *
 * @return  boolean
 */
function delete_field( $selector, $post_id = false ) {

	// filter post_id
	$post_id = acf_get_valid_post_id( $post_id );

	// get field
	$field = acf_maybe_get_field( $selector, $post_id );

	// delete
	return $field ? acf_delete_value( $post_id, $field ) : false;
}


/**
 * This function will delete a value of a sub field in the database
 *
 * @since   5.0.0
 *
 * @param   $selector (mixed) the sub field name or key, or an array of ancestors
 * @param   $value (mixed) the value to save in the database
 * @param   $post_id (mixed) the post_id of which the value is saved against
 * @return  (boolean)
 */
function delete_sub_field( $selector, $post_id = false ) {
	return update_sub_field( $selector, null, $post_id );
}


/**
 * This function will add a row of data to a field
 *
 * @since   5.2.3
 *
 * @param   $selector (string)
 * @param   $row (array)
 * @param   $post_id (mixed)
 * @return  (boolean)
 */
function add_row( $selector, $row = false, $post_id = false ) {

	// filter post_id
	$post_id = acf_get_valid_post_id( $post_id );

	// get field
	$field = acf_maybe_get_field( $selector, $post_id, false );

	// bail early if no field
	if ( ! $field ) {
		return false;
	}

	// get raw value
	$value = acf_get_value( $post_id, $field );

	// ensure array
	$value = acf_get_array( $value );

	// append
	$value[] = $row;

	// Paginated repeaters should be saved normally.
	$field['pagination'] = false;

	// update value
	_acf_update_api_value( $value, $post_id, $field );

	// return
	return count( $value );
}


/**
 * This function will add a row of data to a field
 *
 * @since   5.2.3
 *
 * @param   $selector (string)
 * @param   $row (array)
 * @param   $post_id (mixed)
 * @return  (boolean)
 */
function add_sub_row( $selector, $row = false, $post_id = false ) {

	// vars
	$sub_field = false;

	// get sub field
	if ( is_array( $selector ) ) {
		$post_id   = acf_get_valid_post_id( $post_id );
		$sub_field = acf_maybe_get_sub_field( $selector, $post_id, false );
	} else {
		$post_id   = acf_get_loop( 'active', 'post_id' );
		$sub_field = get_row_sub_field( $selector );
	}

	// bail early if no sub field
	if ( ! $sub_field ) {
		return false;
	}

	// get raw value
	$value = acf_get_value( $post_id, $sub_field );

	// ensure array
	$value = acf_get_array( $value );

	// append
	$value[] = $row;

	// update
	_acf_update_api_value( $value, $post_id, $sub_field );

	// return
	return count( $value );
}


/**
 * This function will update a row of data to a field
 *
 * @since   5.2.3
 *
 * @param   $selector (string)
 * @param   $i (int)
 * @param   $row (array)
 * @param   $post_id (mixed)
 * @return  (boolean)
 */
function update_row( $selector, $i = 1, $row = false, $post_id = false ) {

	// vars
	$offset = (int) acf_get_setting( 'row_index_offset' );
	$i      = (int) $i - $offset;

	// filter post_id
	$post_id = acf_get_valid_post_id( $post_id );

	// get field
	$field = acf_maybe_get_field( $selector, $post_id, false );

	// bail early if no field
	if ( ! $field ) {
		return false;
	}

	// get raw value
	$value = acf_get_value( $post_id, $field );

	// ensure array
	$value = acf_get_array( $value );

	// update
	$value[ $i ] = $row;

	// update value
	_acf_update_api_value( $value, $post_id, $field );

	// return
	return true;
}


/**
 * This function will add a row of data to a field
 *
 * @since   5.2.3
 *
 * @param   $selector (string)
 * @param   $row (array)
 * @param   $post_id (mixed)
 * @return  (boolean)
 */
function update_sub_row( $selector, $i = 1, $row = false, $post_id = false ) {

	// vars
	$sub_field = false;
	$offset    = (int) acf_get_setting( 'row_index_offset' );
	$i         = (int) $i - $offset;

	// get sub field
	if ( is_array( $selector ) ) {
		$post_id   = acf_get_valid_post_id( $post_id );
		$sub_field = acf_maybe_get_sub_field( $selector, $post_id, false );
	} else {
		$post_id   = acf_get_loop( 'active', 'post_id' );
		$sub_field = get_row_sub_field( $selector );
	}

	// bail early if no sub field
	if ( ! $sub_field ) {
		return false;
	}

	// get raw value
	$value = acf_get_value( $post_id, $sub_field );

	// ensure array
	$value = acf_get_array( $value );

	// append
	$value[ $i ] = $row;

	// update
	_acf_update_api_value( $value, $post_id, $sub_field );

	// return
	return true;
}


/**
 * This function will delete a row of data from a field
 *
 * @since   5.2.3
 *
 * @param   $selector (string)
 * @param   $i (int)
 * @param   $post_id (mixed)
 * @return  (boolean)
 */
function delete_row( $selector, $i = 1, $post_id = false ) {

	// vars
	$offset = (int) acf_get_setting( 'row_index_offset' );
	$i      = (int) $i - $offset;

	// filter post_id
	$post_id = acf_get_valid_post_id( $post_id );

	// get field
	$field = acf_maybe_get_field( $selector, $post_id );

	// bail early if no field
	if ( ! $field ) {
		return false;
	}

	// get value
	$value = acf_get_value( $post_id, $field );

	// ensure array
	$value = acf_get_array( $value );

	// bail early if index doesn't exist
	if ( ! isset( $value[ $i ] ) ) {
		return false;
	}

	// unset
	unset( $value[ $i ] );

	// update
	_acf_update_api_value( $value, $post_id, $field );

	// return
	return true;
}


/**
 * This function will add a row of data to a field
 *
 * @since   5.2.3
 *
 * @param   $selector (string)
 * @param   $row (array)
 * @param   $post_id (mixed)
 * @return  (boolean)
 */
function delete_sub_row( $selector, $i = 1, $post_id = false ) {

	// vars
	$sub_field = false;
	$offset    = (int) acf_get_setting( 'row_index_offset' );
	$i         = (int) $i - $offset;

	// get sub field
	if ( is_array( $selector ) ) {
		$post_id   = acf_get_valid_post_id( $post_id );
		$sub_field = acf_maybe_get_sub_field( $selector, $post_id, false );
	} else {
		$post_id   = acf_get_loop( 'active', 'post_id' );
		$sub_field = get_row_sub_field( $selector );
	}

	// bail early if no sub field
	if ( ! $sub_field ) {
		return false;
	}

	// get raw value
	$value = acf_get_value( $post_id, $sub_field );

	// ensure array
	$value = acf_get_array( $value );

	// bail early if index doesn't exist
	if ( ! isset( $value[ $i ] ) ) {
		return false;
	}

	// append
	unset( $value[ $i ] );

	// update
	_acf_update_api_value( $value, $post_id, $sub_field );

	// return
	return true;
}


/**
 * Depreceated Functions
 *
 * These functions are outdated
 *
 * @since   1.0.0
 *
 * @param   n/a
 * @return  n/a
 */
function create_field( $field ) {

	acf_render_field( $field );
}

function render_field( $field ) {

	acf_render_field( $field );
}

function reset_the_repeater_field() {

	return reset_rows();
}

function the_repeater_field( $field_name, $post_id = false ) {

	return has_sub_field( $field_name, $post_id );
}

function the_flexible_field( $field_name, $post_id = false ) {

	return has_sub_field( $field_name, $post_id );
}

function acf_filter_post_id( $post_id ) {

	return acf_get_valid_post_id( $post_id );
}

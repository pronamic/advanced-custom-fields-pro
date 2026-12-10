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

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

require_once 'blocks-auto-inline-editing.php';
use function ACF\Blocks\AutoInlineEditing\apply_inline_editing_attributes_to_render_template;
use function ACF\Blocks\AutoInlineEditing\apply_inline_editing_attributes_to_render_callback;

// Register store.
acf_register_store( 'block-types' );
acf_register_store( 'block-cache' );
acf_register_store( 'block-meta-values' );

// Register block.json support handlers.
add_filter( 'block_type_metadata', 'acf_add_block_namespace' );
add_filter( 'block_type_metadata_settings', 'acf_handle_json_block_registration', 99, 2 );
add_action( 'acf_block_render_template', 'acf_block_render_template', 10, 6 );

// Track synced patterns and REST requests while blocks render, to choose who their relational fields are checked against.
add_filter( 'register_block_type_args', '_acf_track_synced_pattern', 10, 2 );
add_filter( 'rest_request_before_callbacks', '_acf_start_rest_block_render', 10, 1 );
add_filter( 'rest_request_after_callbacks', '_acf_end_rest_block_render', 10, 1 );
add_filter( 'rest_dispatch_request', '_acf_check_rest_block_renderer_post_type', 10, 3 );

// Warn when legacy (V2 or earlier) blocks are registered on WordPress 7.1+.
add_action( 'admin_notices', 'acf_maybe_show_legacy_block_version_notice' );
add_action( 'admin_init', 'acf_dismiss_legacy_block_version_notice' );

/**
 * Prefix block names for ACF blocks registered through block.json
 *
 * @since 6.0.0
 *
 * @param array $metadata The block metadata array.
 * @return array The original array with a prefixed block name if it's an ACF block.
 */
function acf_add_block_namespace( $metadata ) {
	if ( acf_is_acf_block_json( $metadata ) ) {
		// If the block doesn't already have a namespace, append ACF's.
		if ( strpos( $metadata['name'], '/' ) === false ) {
			$metadata['name'] = 'acf/' . acf_slugify( $metadata['name'] );
		}
	}
	return $metadata;
}

/**
 * Handle an ACF block registered through block.json
 *
 * @since 6.0.0
 *
 * @param array $settings The compiled block settings.
 * @param array $metadata The raw json metadata.
 *
 * @return array Block registration settings with ACF required additions.
 */
function acf_handle_json_block_registration( $settings, $metadata ) {
	if ( ! acf_is_acf_block_json( $metadata ) ) {
		return $settings;
	}

	/**
	 * Filters the default ACF block version for blocks registered via block.json.
	 *
	 * @since 6.6.0
	 *
	 * @param integer $default_acf_block_version The default ACF block version.
	 * @param array   $settings                  An array of block settings.
	 * @param string  $source                    The registration source (`php` or `json`).
	 * @return integer
	 */
	$default_acf_block_version = version_compare( get_bloginfo( 'version' ), '7.1', '>=' ) ? 3 : 2;
	$default_acf_block_version = apply_filters( 'acf/blocks/default_block_version', $default_acf_block_version, $settings, 'json' );

	// Setup ACF defaults.
	$settings = wp_parse_args(
		$settings,
		array(
			'render_template'   => false,
			'render_callback'   => false,
			'enqueue_style'     => false,
			'enqueue_script'    => false,
			'enqueue_assets'    => false,
			'post_types'        => array(),
			'uses_context'      => array(),
			'supports'          => array(),
			'attributes'        => array(),
			'acf_block_version' => $default_acf_block_version,
			'validate'          => true,
			'validate_on_load'  => true,
			'use_post_meta'     => false,
		)
	);

	// Add user provided attributes to ACF's required defaults.
	$settings['attributes'] = wp_parse_args(
		acf_get_block_type_default_attributes( $metadata ),
		$settings['attributes']
	);

	// Add default ACF 'supports' settings.
	$settings['supports'] = wp_parse_args(
		$settings['supports'],
		array(
			'align'    => true,
			'html'     => false,
			'mode'     => true,
			'jsx'      => true,
			'multiple' => true,
		)
	);

	// Add default ACF 'uses_context' settings.
	$settings['uses_context'] = array_values(
		array_unique(
			array_merge(
				$settings['uses_context'],
				array(
					'postId',
					'postType',
				)
			)
		)
	);

	// Map custom ACF properties from the ACF key, with localization.
	$property_mappings = array(
		'renderCallback'               => 'render_callback',
		'renderTemplate'               => 'render_template',
		'mode'                         => 'mode',
		'blockVersion'                 => 'acf_block_version',
		'postTypes'                    => 'post_types',
		'validate'                     => 'validate',
		'validateOnLoad'               => 'validate_on_load',
		'usePostMeta'                  => 'use_post_meta',
		'hideFieldsInSidebar'          => 'hide_fields_in_sidebar',
		'expandedEditorButtons'        => 'expanded_editor_buttons',
		'autoInlineEditing'            => 'auto_inline_editing',
		'expandedEditorButtonText'     => 'expanded_editor_button_text',
		'placeholderButtonText'        => 'placeholder_button_text',
		'renderPreview'                => 'render_preview',
		'defaultBlock'                 => 'default_block',
		'directInsert'                 => 'direct_insert',
		'allowDangerousPreviewScripts' => 'allow_dangerous_preview_scripts',
	);
	$textdomain        = ! empty( $metadata['textdomain'] ) ? $metadata['textdomain'] : 'acf';
	$i18n_schema       = get_block_metadata_i18n_schema();

	foreach ( $property_mappings as $key => $mapped_key ) {
		if ( isset( $metadata['acf'][ $key ] ) ) {
			unset( $settings[ $key ] );
			$settings[ $mapped_key ] = $metadata['acf'][ $key ];
			if ( $textdomain && isset( $i18n_schema->$key ) ) {
				$settings[ $mapped_key ] = translate_settings_using_i18n_schema( $i18n_schema->$key, $settings[ $mapped_key ], $textdomain );
			}
		}
	}

	if ( isset( $metadata['apiVersion'] ) ) {
		// Use the apiVersion defined in block.json if it exists.
		$settings['api_version'] = $metadata['apiVersion'];
	} elseif ( $settings['acf_block_version'] >= 3 && version_compare( get_bloginfo( 'version' ), '6.3', '>=' ) ) {
		// Otherwise, if we're on WP 6.3+ and the block is ACF block version 3 or greater, use apiVersion 3.
		$settings['api_version'] = 3;
	} else {
		// Otherwise, default to apiVersion 2.
		$settings['api_version'] = 2;
	}

	// Add the block name and registration path to settings.
	$settings['name'] = $metadata['name'];
	$settings['path'] = dirname( $metadata['file'] );

	// Prevent blocks that usePostMeta from being nested or saving multiple.
	if ( ! empty( $settings['use_post_meta'] ) ) {
		$settings['parent']               = array( 'core/post-content' );
		$settings['supports']['multiple'] = false;
	}

	// If expanded_editor_buttons was not passed in, make it default to true.
	if ( ! isset( $settings['expanded_editor_buttons'] ) ) {
		$settings['expanded_editor_buttons'] = true;
	}

	// Handle fields defined in block.json
	if ( isset( $metadata['acf']['fields'] ) && is_array( $metadata['acf']['fields'] ) ) {
		$block_title          = isset( $metadata['title'] ) ? $metadata['title'] : $metadata['name'];
		$override_group_title = isset( $metadata['acf']['fieldGroupTitle'] ) ? (string) $metadata['acf']['fieldGroupTitle'] : '';
		acf_register_block_field_group_from_fields( $metadata['name'], $block_title, $metadata['acf']['fields'], $override_group_title );
	}

	acf_get_store( 'block-types' )->set( $metadata['name'], $settings );
	add_action( 'enqueue_block_editor_assets', 'acf_enqueue_block_assets' );

	// Ensure our render callback is used.
	$settings['render_callback'] = 'acf_render_block_callback';

	return $settings;
}

/**
 * Check if a block.json block is an ACF block.
 *
 * @since 6.0.0
 *
 * @param array $metadata The raw block metadata array.
 * @return boolean
 */
function acf_is_acf_block_json( $metadata ) {
	return ( isset( $metadata['acf'] ) && $metadata['acf'] );
}

/**
 * Recursively ensures every field in a set of block-inlined fields has a key,
 * generating `field_{block_slug}_{parent_path}_{name}` for any that don't.
 * The parent path scopes sub-field keys under their ancestor names so that two
 * fields with the same `name` at different depths (e.g. a top-level `title`
 * and a repeater sub-field `title`) don't end up with the same field key and
 * overwrite each other in the local fields store. Invalid field definitions
 * (missing a name) are skipped and reported via _doing_it_wrong().
 *
 * @since 6.8.1
 *
 * @param array  $fields      The fields to process.
 * @param string $block_slug  The sanitized block slug used to build keys.
 * @param string $block_name  The original block name (used for error messages).
 * @param string $parent_path Internal. Underscore-joined ancestor names for the current nesting level.
 * @return array The processed fields, with keys filled in and invalid entries removed.
 */
function acf_block_json_process_fields( $fields, $block_slug, $block_name = '', $parent_path = '' ) {
	$processed = array();

	foreach ( $fields as $field ) {
		if ( ! is_array( $field ) ) {
			continue;
		}

		if ( empty( $field['name'] ) ) {
			$message = sprintf(
				/* translators: %s - The block name. */
				__( 'A field defined in block "%s" is missing a "name" and will be skipped.', 'acf' ),
				$block_name ? $block_name : $block_slug
			);
			_doing_it_wrong( 'acf_block_json_process_fields', esc_html( $message ), '6.8.1' );
			continue;
		}

		if ( empty( $field['key'] ) ) {
			$key_suffix   = '' === $parent_path ? $field['name'] : $parent_path . '_' . $field['name'];
			$field['key'] = 'field_' . $block_slug . '_' . $key_suffix;
		}

		$child_path = '' === $parent_path ? $field['name'] : $parent_path . '_' . $field['name'];

		if ( ! empty( $field['sub_fields'] ) && is_array( $field['sub_fields'] ) ) {
			$field['sub_fields'] = acf_block_json_process_fields( $field['sub_fields'], $block_slug, $block_name, $child_path );
		}

		if ( ! empty( $field['layouts'] ) && is_array( $field['layouts'] ) ) {
			foreach ( $field['layouts'] as $layout_index => $layout ) {
				if ( ! empty( $layout['sub_fields'] ) && is_array( $layout['sub_fields'] ) ) {
					// Include the layout's name (or its index as a fallback) so identical sub-field names
					// across layouts in the same flexible_content field don't collide.
					$layout_name                                     = ! empty( $layout['name'] ) ? $layout['name'] : (string) $layout_index;
					$layout_path                                     = $child_path . '_' . $layout_name;
					$field['layouts'][ $layout_index ]['sub_fields'] = acf_block_json_process_fields( $layout['sub_fields'], $block_slug, $block_name, $layout_path );
				}
			}
		}

		$processed[] = $field;
	}

	return $processed;
}

/**
 * Registers a local field group for a block from an inline fields array,
 * as used by `acf.fields` in block.json and `fields` in acf_register_block_type().
 *
 * @since 6.8.1
 *
 * @param string $block_name        The full block name (e.g. 'acf/my-block').
 * @param string $block_title       The block's display title, used in the default group title.
 * @param array  $fields            The fields defined inline on the block.
 * @param string $field_group_title Optional. Overrides the auto-generated "Block: {title}" group title.
 * @return boolean True if the field group was registered, false otherwise.
 */
function acf_register_block_field_group_from_fields( $block_name, $block_title, $fields, $field_group_title = '' ) {
	if ( empty( $block_name ) || ! is_array( $fields ) || empty( $fields ) ) {
		return false;
	}

	$block_slug = sanitize_key( str_replace( array( '/', '-' ), '_', $block_name ) );

	if ( '' === $field_group_title ) {
		$fallback_title = $block_title ? $block_title : $block_name;
		/* translators: %s - The block title. */
		$field_group_title = sprintf( __( 'Block: %s', 'acf' ), $fallback_title );
	}

	$processed_fields = acf_block_json_process_fields( $fields, $block_slug, $block_name );

	if ( empty( $processed_fields ) ) {
		return false;
	}

	// Key the group off the (globally unique) block slug so two blocks that happen
	// to share a title - or override fieldGroupTitle to the same string - don't collide
	// in the local field-group store.
	$field_group_key = 'group_' . $block_slug;

	return acf_add_local_field_group(
		array(
			'key'      => $field_group_key,
			'title'    => $field_group_title,
			'fields'   => $processed_fields,
			'location' => array(
				array(
					array(
						'param'    => 'block',
						'operator' => '==',
						'value'    => $block_name,
					),
				),
			),
		)
	);
}


/**
 * Registers a block type.
 *
 * @date    18/2/19
 * @since   5.8.0
 *
 * @param   array $block The block settings.
 * @return  (array|false)
 */
function acf_register_block_type( $block ) {
	// Validate block type settings.
	$block = acf_validate_block_type( $block );

	/**
	 * Filters the arguments for registering a block type.
	 *
	 * @since   5.8.9
	 *
	 * @param   array $block The array of arguments for registering a block type.
	 */
	$block = apply_filters( 'acf/register_block_type_args', $block );

	// Require name.
	if ( ! $block['name'] ) {
		$message = __( 'Block type name is required.', 'acf' );
		_doing_it_wrong( __FUNCTION__, $message, '5.8.0' ); //phpcs:ignore -- escape not required.
		return false;
	}

	// Bail early if already exists.
	if ( acf_has_block_type( $block['name'] ) ) {
		/* translators: The name of the block type */
		$message = sprintf( __( 'Block type "%s" is already registered.', 'acf' ), $block['name'] );
		_doing_it_wrong( __FUNCTION__, $message, '5.8.0' ); //phpcs:ignore -- escape not required.
		return false;
	}

	// Set ACF required attributes.
	$block['attributes'] = acf_get_block_type_default_attributes( $block );

	/**
	 * Filters the default ACF block version for blocks registered via acf_register_block_type().
	 *
	 * @since 6.6.0
	 *
	 * @param integer $default_acf_block_version The default ACF block version.
	 * @param array   $block                     An array of block settings.
	 * @param string  $source                    The registration source (`php` or `json`).
	 * @return integer
	 */
	$default_acf_block_version = version_compare( get_bloginfo( 'version' ), '7.1', '>=' ) ? 3 : 1;
	$default_acf_block_version = apply_filters( 'acf/blocks/default_block_version', $default_acf_block_version, $block, 'php' );

	if ( ! isset( $block['acf_block_version'] ) ) {
		$block['acf_block_version'] = $default_acf_block_version;
	}

	if ( ! isset( $block['api_version'] ) ) {
		if ( $block['acf_block_version'] >= 3 && version_compare( get_bloginfo( 'version' ), '6.3', '>=' ) ) {
			$block['api_version'] = 3;
		} else {
			$block['api_version'] = 2;
		}
	}

	// Default expanded_editor_buttons to true for V3+ blocks if not explicitly set.
	if ( $block['acf_block_version'] >= 3 && ! isset( $block['expanded_editor_buttons'] ) ) {
		$block['expanded_editor_buttons'] = true;
	}

	// Add to storage.
	acf_get_store( 'block-types' )->set( $block['name'], $block );

	// Handle fields defined inline on the block.
	if ( isset( $block['fields'] ) && is_array( $block['fields'] ) ) {
		$override_group_title = isset( $block['field_group_title'] ) ? (string) $block['field_group_title'] : '';
		acf_register_block_field_group_from_fields( $block['name'], $block['title'], $block['fields'], $override_group_title );
	}

	// Overwrite callback for WordPress registration.
	$block['render_callback'] = 'acf_render_block_callback';

	// Register block type in WP.
	if ( function_exists( 'register_block_type' ) ) {
		register_block_type(
			$block['name'],
			$block
		);
	}

	// Register action.
	add_action( 'enqueue_block_editor_assets', 'acf_enqueue_block_assets' );

	// Return block.
	return $block;
}

/**
 * See acf_register_block_type().
 *
 * @date    18/2/19
 * @since   5.7.12
 *
 * @param   array $block The block settings.
 * @return  (array|false)
 */
function acf_register_block( $block ) {
	return acf_register_block_type( $block );
}

/**
 * Returns true if a block type exists for the given name.
 *
 * @since   5.7.12
 *
 * @param   string $name The block type name.
 * @return  boolean
 */
function acf_has_block_type( $name ) {
	return acf_get_store( 'block-types' )->has( $name );
}

/**
 * Returns an array of all registered block types.
 *
 * @since   5.7.12
 *
 * @return  array
 */
function acf_get_block_types() {
	return acf_get_store( 'block-types' )->get();
}

/**
 * Returns a block type for the given name.
 *
 * @since   5.7.12
 *
 * @param   string $name The block type name.
 * @return  (array|null)
 */
function acf_get_block_type( $name ) {
	return acf_get_store( 'block-types' )->get( $name );
}

/**
 * Returns true if inline `<script>` tags in block preview HTML may run in the block editor for all ACF blocks.
 *
 * Preview HTML can contain field values entered by other, possibly lower-privileged, users, so inline scripts are
 * disabled by default. Individual block types can opt in with `allow_dangerous_preview_scripts` in
 * acf_register_block_type(), or `allowDangerousPreviewScripts` under the `acf` key in block.json. Enqueueing scripts
 * with the block and using the `render_block_preview` JS action is the recommended alternative.
 *
 * @since 6.8.12
 *
 * @return boolean
 */
function acf_blocks_allow_dangerous_preview_scripts() {
	/**
	 * Filters whether inline `<script>` tags in block preview HTML may run in the block editor, for all ACF blocks.
	 * Block types that set `allow_dangerous_preview_scripts` run their preview scripts regardless.
	 *
	 * Only enable this if no block template prints unescaped field values inside `<script>` tags, as anyone who can
	 * edit a block's fields could otherwise run JavaScript in the browser of other users who view the block in the
	 * editor.
	 *
	 * @since 6.8.12
	 *
	 * @param boolean $allowed Whether inline preview scripts may run. Default false.
	 */
	return (bool) apply_filters( 'acf/blocks/allow_dangerous_preview_scripts', false );
}

/**
 * Removes a block type for the given name.
 *
 * @since   5.7.12
 *
 * @param   string $name The block type name.
 * @return  void
 */
function acf_remove_block_type( $name ) {
	acf_get_store( 'block-types' )->remove( $name );
}

/**
 * Returns registered ACF block types that are still explicitly on a legacy
 * version (ACF block version 2 or earlier), keyed by block name.
 *
 * On WP 7.1+, ACF blocks without an explicit version default to V3, so any
 * registered block still reporting a version of 2 or lower has been
 * deliberately pinned to a legacy version (via block.json `blockVersion`,
 * `acf_register_block_type()`, or the `acf/blocks/default_block_version`
 * filter).
 *
 * @since 6.8.8.1
 *
 * @return array An array of block titles keyed by block name.
 */
function acf_get_legacy_version_block_types() {
	$legacy = array();

	foreach ( acf_get_block_types() as $block_type ) {
		$version = isset( $block_type['acf_block_version'] ) ? (int) $block_type['acf_block_version'] : 0;

		if ( $version > 0 && $version <= 2 ) {
			$name            = isset( $block_type['name'] ) ? $block_type['name'] : '';
			$legacy[ $name ] = ! empty( $block_type['title'] ) ? $block_type['title'] : $name;
		}
	}

	return $legacy;
}

/**
 * Returns the site-wide dismissal option name for a legacy block notice context.
 *
 * @since 6.8.8.1
 *
 * @param string $context The notice context: 'pre_upgrade' or 'post_upgrade'.
 * @return string The option name used to store the dismissal.
 */
function acf_get_legacy_block_version_notice_option( $context ) {
	return 'acf_legacy_block_version_notice_dismissed_' . $context;
}

/**
 * Determines whether the ACF Blocks V2 Iframe Compatibility plugin is active.
 *
 * When active, the site owner has opted into the temporary non-iframe editor
 * fallback, so the legacy block version notice is not shown.
 *
 * @since 6.8.8.1
 *
 * @return boolean True if the compatibility plugin is active.
 */
function acf_is_blocks_v2_iframe_compat_plugin_active() {
	if ( ! function_exists( 'is_plugin_active' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}

	return is_plugin_active( 'acf-blocks-v2-iframe-compatibility/acf-blocks-v2-iframe-compat.php' );
}

/**
 * Displays an admin notice on ACF admin screens when the site still has ACF
 * blocks explicitly registered as a legacy version (V2 or earlier).
 *
 * Two variants are shown depending on the WordPress version:
 *  - On WP 7.1+ ("post_upgrade"): the editor is now always iframed, so the
 *    legacy V2 in-canvas edit form is already gone and fields appear in the
 *    sidebar. This has already happened.
 *  - On WP < 7.1 ("pre_upgrade"): a heads-up that updating to 7.1 will move
 *    those fields to the sidebar, so the blocks should be migrated first.
 *
 * The notice lists the offending blocks, is only shown to administrators, and
 * each variant can be dismissed permanently for the whole site independently.
 *
 * @since 6.8.8.1
 *
 * @return void
 */
function acf_maybe_show_legacy_block_version_notice() {
	// Only show on ACF admin screens.
	if ( ! acf_is_acf_admin_screen() ) {
		return;
	}

	// Only show to administrator level users.
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	// Don't show if the compatibility plugin is active — the site owner has
	// opted into the temporary iframe fallback, so no action is needed yet.
	if ( acf_is_blocks_v2_iframe_compat_plugin_active() ) {
		return;
	}

	/**
	 * Filters whether the legacy block version admin notice should be shown.
	 *
	 * @since 6.8.8.1
	 *
	 * @param boolean $show Whether to show the notice. Default true.
	 * @return boolean
	 */
	if ( ! apply_filters( 'acf/blocks/show_legacy_block_version_notice', true ) ) {
		return;
	}

	$legacy_blocks = acf_get_legacy_version_block_types();

	if ( empty( $legacy_blocks ) ) {
		return;
	}

	// Determine which variant to show based on the WordPress version.
	$is_wp_71_or_greater = version_compare( get_bloginfo( 'version' ), '7.1', '>=' );
	$context             = $is_wp_71_or_greater ? 'post_upgrade' : 'pre_upgrade';

	// Respect a permanent, site-wide dismissal for this variant.
	if ( get_option( acf_get_legacy_block_version_notice_option( $context ) ) ) {
		return;
	}

	$acf_plugin_name = acf_is_pro() ? 'ACF PRO' : 'ACF';
	$acf_plugin_name = '<strong>' . $acf_plugin_name . ' &mdash;</strong>';

	$learn_more = '<a href="' . acf_add_url_utm_tags( 'https://www.advancedcustomfields.com/blog/acf-6-8-9-released/', 'docs', 'legacy-block-version-notice' ) . '" target="_blank">' . __( 'Learn more', 'acf' ) . '</a>';

	if ( $is_wp_71_or_greater ) {
		$message = sprintf(
			/* translators: %1$s - Plugin name, %2$s - Link to documentation. */
			__( '%1$s WordPress 7.1 has changed how the block editor works. ACF Blocks that showed fields inside the block while editing will now only show them in the sidebar. Migrate the following blocks to ACF Blocks V3, or install the compatibility plugin for a temporary fix. %2$s', 'acf' ),
			$acf_plugin_name,
			$learn_more
		);
	} else {
		$message = sprintf(
			/* translators: %1$s - Plugin name, %2$s - Link to documentation. */
			__( '%1$s When you update to WordPress 7.1, ACF Blocks that show fields inside the block while editing will be affected. Migrate the following blocks to ACF Blocks V3 before updating, or install the compatibility plugin if you need more time. %2$s', 'acf' ),
			$acf_plugin_name,
			$learn_more
		);
	}

	$dismiss_url = add_query_arg(
		array(
			'acf-dismiss-legacy-block-notice' => wp_create_nonce( 'acf/dismiss_legacy_block_version_notice' ),
			'acf-legacy-notice-context'       => $context,
		)
	);

	echo '<div class="acf-admin-notice notice notice-warning">';
	echo '<p style="margin-bottom: 0.5em;">' . acf_esc_html( $message ) . '</p>';
	echo '<ul style="list-style: disc; margin: 0.5em 0 0.5em 20px;">';
	foreach ( $legacy_blocks as $acf_block_name => $acf_block_title ) {
		echo '<li>' . esc_html( $acf_block_title ) . ' <code>' . esc_html( $acf_block_name ) . '</code></li>';
	}
	echo '</ul>';
	echo '<p style="margin-top: 0.5em;"><a class="acf-dismiss-permanently-button" href="' . esc_url( $dismiss_url ) . '">' . esc_html__( 'Dismiss permanently', 'acf' ) . '</a></p>';
	echo '</div>';
}

/**
 * Permanently dismisses a legacy block version notice for the entire site.
 *
 * @since 6.8.8.1
 *
 * @return void
 */
function acf_dismiss_legacy_block_version_notice() {
	if ( empty( $_GET['acf-dismiss-legacy-block-notice'] ) ) {
		return;
	}

	$nonce = sanitize_text_field( wp_unslash( $_GET['acf-dismiss-legacy-block-notice'] ) );

	if (
		! wp_verify_nonce( $nonce, 'acf/dismiss_legacy_block_version_notice' ) ||
		! current_user_can( 'manage_options' )
	) {
		return;
	}

	// Only allow dismissing a known notice context.
	$context = isset( $_GET['acf-legacy-notice-context'] ) ? sanitize_key( wp_unslash( $_GET['acf-legacy-notice-context'] ) ) : '';

	if ( ! in_array( $context, array( 'pre_upgrade', 'post_upgrade' ), true ) ) {
		return;
	}

	update_option( acf_get_legacy_block_version_notice_option( $context ), true );

	wp_safe_redirect( remove_query_arg( array( 'acf-dismiss-legacy-block-notice', 'acf-legacy-notice-context' ) ) );
	exit;
}

/**
 * Returns an array of default attribute settings for a block type.
 *
 * @date    19/11/18
 * @since   5.8.0
 *
 * @param array $block_type A block configuration array.
 * @return array
 */
function acf_get_block_type_default_attributes( $block_type ) {
	$attributes = array(
		'name'  => array(
			'type'    => 'string',
			'default' => '',
		),
		'data'  => array(
			'type'    => 'object',
			'default' => array(),
		),
		'align' => array(
			'type'    => 'string',
			'default' => '',
		),
		'mode'  => array(
			'type'    => 'string',
			'default' => '',
		),
	);

	foreach ( acf_get_block_back_compat_attribute_key_array() as $new => $old ) {
		if ( isset( $block_type['supports'][ $old ] ) ) {
			$block_type['supports'][ $new ] = $block_type['supports'][ $old ];
			unset( $block_type['supports'][ $old ] );
		}
	}

	if ( ! empty( $block_type['supports']['alignText'] ) ) {
		$attributes['alignText'] = array(
			'type'    => 'string',
			'default' => '',
		);
	}
	if ( ! empty( $block_type['supports']['alignContent'] ) ) {
		$attributes['alignContent'] = array(
			'type'    => 'string',
			'default' => '',
		);
	}
	if ( ! empty( $block_type['supports']['fullHeight'] ) ) {
		$attributes['fullHeight'] = array(
			'type'    => 'boolean',
			'default' => '',
		);
	}

	// For each of ACF's block attributes, check if the user's block attributes contains a default value we should use.
	if ( isset( $block_type['attributes'] ) && is_array( $block_type['attributes'] ) ) {
		foreach ( array_keys( $attributes ) as $key ) {
			if ( isset( $block_type['attributes'][ $key ] ) && is_array( $block_type['attributes'][ $key ] ) && isset( $block_type['attributes'][ $key ]['default'] ) ) {
				$attributes[ $key ]['default'] = $block_type['attributes'][ $key ]['default'];
			}
		}
	}

	return $attributes;
}

/**
 * Validates a block type ensuring all settings exist.
 *
 * @since   5.8.0
 *
 * @param   array $block The block settings.
 * @return  array
 */
function acf_validate_block_type( $block ) {

	// Add default settings.
	$block = wp_parse_args(
		$block,
		array(
			'name'            => '',
			'title'           => '',
			'description'     => '',
			'category'        => 'common',
			'icon'            => '',
			'mode'            => 'preview',
			'keywords'        => array(),
			'supports'        => array(),
			'post_types'      => array(),
			'uses_context'    => array(),
			'render_template' => false,
			'render_callback' => false,
			'enqueue_style'   => false,
			'enqueue_script'  => false,
			'enqueue_assets'  => false,
			'default_block'   => array(),
			'direct_insert'   => false,
		)
	);

	// Generate name with prefix.
	if ( $block['name'] ) {
		$block['name'] = 'acf/' . acf_slugify( $block['name'] );
	}

	// Add default 'supports' settings.
	$block['supports'] = wp_parse_args(
		$block['supports'],
		array(
			'align' => true,
			'html'  => false,
			'mode'  => true,
		)
	);

	// Add default 'uses_context' settings.
	$block['uses_context'] = wp_parse_args(
		$block['uses_context'],
		array(
			'postId',
			'postType',
		)
	);

	// Correct "Experimental" flags.
	if ( isset( $block['supports']['__experimental_jsx'] ) ) {
		$block['supports']['jsx'] = $block['supports']['__experimental_jsx'];
	}

	// Normalize block 'parent' setting.
	if ( array_key_exists( 'parent', $block ) ) {
		// As of WP 6.8, parent must be an array.
		if ( null === $block['parent'] ) {
			unset( $block['parent'] );
		} elseif ( is_string( $block['parent'] ) ) {
			$block['parent'] = array( $block['parent'] );
		}
	}

	// Allow 'default_block' to be passed as a block name string.
	if ( is_string( $block['default_block'] ) && $block['default_block'] !== '' ) {
		$block['default_block'] = array( 'name' => $block['default_block'] );
	}

	// Return block.
	return $block;
}

/**
 * Prepares a block for use in render_callback by merging in all settings and attributes.
 *
 * @since   5.8.0
 *
 * @param   array $block The block props.
 * @return  array|boolean
 */
function acf_prepare_block( $block ) {
	// Bail early if no name.
	if ( ! isset( $block['name'] ) ) {
		return false;
	}

	// Ensure a block ID is always prefixed with `block_` for meta.
	$block['id'] = acf_ensure_block_id_prefix( $block['id'] );

	// Get block type and return false if doesn't exist.
	$block_type = acf_get_block_type( $block['name'] );
	if ( ! $block_type ) {
		return false;
	}

	// Prevent protected attributes being overridden.
	$protected = array(
		'render_template',
		'render_callback',
		'enqueue_script',
		'enqueue_style',
		'enqueue_assets',
		'post_types',
		'use_post_meta',
		'path',
	);
	$block     = array_diff_key( $block, array_flip( $protected ) );

	// Generate default attributes.
	$attributes = array();
	foreach ( acf_get_block_type_default_attributes( $block_type ) as $k => $v ) {
		$attributes[ $k ] = $v['default'];
	}

	// Merge together arrays in order of least to most specific.
	$block = array_merge( $block_type, $attributes, $block );

	// Add backward compatibility attributes.
	$block = acf_add_back_compat_attributes( $block );

	// Block data from a request can hold any keys; drop those that aren't the block's fields before acf_setup_meta() looks them up.
	if ( isset( $block['data'] ) ) {
		$block['data'] = _acf_restrict_block_field_key_data( $block['data'], $block );
	}

	// Return block.
	return $block;
}

/**
 * Checks whether a block type may be rendered for the block editor of a post, based on its `post_types` setting.
 *
 * `post_types` decides where a block is offered in the block editor. This applies the same rule on the server to
 * requests that render a block for the editor, so they can't render a block on a post type it isn't available on.
 * Blocks already saved in post content still render on the front end, so changing a post's type or a block's
 * `post_types` doesn't remove them from published content.
 *
 * As in the block editor, a block is always available when editing a synced pattern (`wp_block`). Requests that
 * aren't for a post, such as from the site editor or widgets, are allowed here; their capability is checked
 * where they're handled.
 *
 * @since 6.8.13
 *
 * @param array|null     $block_type The block type, from acf_get_block_type().
 * @param integer|string $post_id    The ID of the post being edited, or a non-numeric ID for other editors.
 * @return boolean True if the block type may be rendered for the post.
 */
function acf_is_block_type_allowed_on_post( $block_type, $post_id ) {
	$allowed = true;

	if ( ! empty( $block_type['post_types'] ) && is_numeric( $post_id ) && (int) $post_id > 0 ) {
		$post_types = array_merge( (array) $block_type['post_types'], array( 'wp_block' ) );
		$allowed    = in_array( get_post_type( (int) $post_id ), $post_types, true );
	}

	/**
	 * Filters whether a block type may be rendered for the block editor of a post.
	 *
	 * @since 6.8.13
	 *
	 * @param boolean        $allowed    Whether the block type may be rendered.
	 * @param array|null     $block_type The block type.
	 * @param integer|string $post_id    The ID of the post being edited, or a non-numeric ID for other editors.
	 */
	return (bool) apply_filters( 'acf/blocks/allow_block_type_on_post', $allowed, $block_type, $post_id );
}

/**
 * Restricts block data keyed by field key to fields ACF can find without a database query per key.
 *
 * The block editor posts a block's form values keyed by field key. acf_setup_meta() converts data
 * in that form by looking up every key, and a key with no field costs a database query, so other
 * keys are dropped first (see _acf_filter_block_field_values()). Stored data, keyed by field name,
 * is returned unchanged.
 *
 * @since 6.8.13
 * @access private
 *
 * @param mixed $data  The block's data.
 * @param array $block The block or its attributes. Its `name` selects the fields.
 * @return mixed The restricted data, or the data unchanged when it isn't keyed by field key.
 */
function _acf_restrict_block_field_key_data( $data, $block ) {
	// The same check ACF_Local_Meta uses to decide whether data needs converting.
	if ( empty( $data ) || ! is_array( $data ) || ! acf_is_field_key( (string) key( $data ) ) ) {
		return $data;
	}

	return _acf_filter_block_field_values( $data, $block );
}

/**
 * Returns the block data values whose keys are the block's fields, or local fields.
 *
 * Keeps keys that are the top-level fields of a field group located on the block (as block meta
 * saves do), and keys of local fields, registered in PHP or loaded from local JSON, which ACF finds
 * without a database query. Other keys are dropped, and logged when WP_DEBUG is on. Use the `block`
 * context of `acf/form/{$context}/allowed_field_keys` to allow other fields.
 *
 * @since 6.8.13
 * @access private
 *
 * @param mixed $data  The block's data.
 * @param array $block The block or its attributes. Its `name` selects the fields.
 * @return array
 */
function _acf_filter_block_field_values( $data, $block ) {
	if ( ! is_array( $data ) ) {
		return array();
	}

	$local = array();
	$other = array();
	foreach ( $data as $key => $value ) {
		if ( acf_is_local_field( (string) $key ) ) {
			$local[ $key ] = $value;
		} else {
			$other[ $key ] = $value;
		}
	}

	$located = array();
	if ( $other ) {
		// The block form's field lists aren't posted with the block, so location matching is the only check.
		$screen = empty( $block['name'] ) ? array() : array( 'block' => $block['name'] );

		$located = acf_filter_save_values(
			$other,
			array(
				'context'    => 'block',
				'screen'     => $screen,
				'filter_arg' => $block,
			)
		);
	}

	// Keep the submitted order, so data that started with a field key still does.
	return array_intersect_key( $data, $local + $located );
}

/**
 * Add backwards compatible attribute values.
 *
 * @since 6.0.0
 *
 * @param array $block The original block.
 * @return array Modified block array with backwards compatibility attributes.
 */
function acf_add_back_compat_attributes( $block ) {
	foreach ( acf_get_block_back_compat_attribute_key_array() as $new => $old ) {
		if ( ! empty( $block[ $new ] ) || ( isset( $block[ $new ] ) && ! isset( $block[ $old ] ) ) ) {
			$block[ $old ] = $block[ $new ];
		}
	}

	return $block;
}

/**
 * Get back compat new values and old values.
 *
 * @since 6.0.0
 *
 * @return array back compat key array.
 */
function acf_get_block_back_compat_attribute_key_array() {
	return array(
		'fullHeight'   => 'full_height',
		'alignText'    => 'align_text',
		'alignContent' => 'align_content',
	);
}


/**
 * The render callback for all ACF blocks.
 *
 * @date    28/10/20
 * @since   5.9.2
 *
 * @param   array    $attributes The block attributes.
 * @param   string   $content    The block content.
 * @param   WP_Block $wp_block   The block instance (since WP 5.5).
 * @return  string The block HTML.
 */
function acf_render_block_callback( $attributes, $content = '', $wp_block = null ) {

	$is_preview = false;
	$post_id    = get_the_ID();

	// Set preview flag to true when rendering for the block editor.
	if ( is_admin() && acf_is_block_editor() ) {
		$is_preview = true;
	}

	// The block's own name is authoritative; the "name" attribute is stored in post content and may differ.
	if ( ! empty( $wp_block->name ) ) {
		$attributes['name'] = $wp_block->name;
	}

	// Return rendered block HTML.
	return acf_rendered_block( $attributes, $content, $is_preview, $post_id, $wp_block );
}

/**
 * Returns the rendered block HTML.
 *
 * @date    28/2/19
 * @since   5.7.13
 *
 * @param   array    $attributes     The block attributes.
 * @param   string   $content        The block content.
 * @param   boolean  $is_preview     Whether or not the block is being rendered for editing preview.
 * @param   integer  $post_id        The current post being edited or viewed.
 * @param   WP_Block $wp_block       The block instance (since WP 5.5).
 * @param   array    $context        The block context array.
 * @param   boolean  $is_ajax_render Whether or not this is an ACF AJAX render.
 * @return  string   The block HTML.
 */
function acf_rendered_block( $attributes, $content = '', $is_preview = false, $post_id = 0, $wp_block = null, $context = false, $is_ajax_render = false ) {
	$registry      = WP_Block_Type_Registry::get_instance();
	$wp_block_type = $registry->get_registered( $attributes['name'] );

	if ( isset( $wp_block_type->acf_block_version ) && $wp_block_type->acf_block_version >= 3 ) {
		return acf_rendered_block_v3( $attributes, $content, $is_preview, $post_id, $wp_block, $context );
	}

	$mode = isset( $attributes['mode'] ) ? $attributes['mode'] : 'auto';
	$form = ( 'edit' === $mode && $is_preview );

	// If context is available from the WP_Block class object and we have no context of our own, use that.
	if ( empty( $context ) && ! empty( $wp_block->context ) ) {
		$context = $wp_block->context;
	}

	// Check if we need to generate a block ID.
	$force_new_id = false;
	if ( acf_block_uses_post_meta( $attributes ) && ! empty( $attributes['id'] ) && empty( $attributes['data'] ) ) {
		$force_new_id = true;
	}
	$attributes['id'] = acf_get_block_id( $attributes, $context, $force_new_id );

	// Check if we've already got a cache of this block ID and return it to save rendering if we're in the backend.
	if ( $is_preview ) {
		$cached_block = acf_get_store( 'block-cache' )->get( $attributes['id'] );
		if ( $cached_block ) {
			if ( $form ) {
				if ( $cached_block['form'] ) {
					return $cached_block['html'];
				}
			} elseif ( ! $cached_block['form'] ) {
					return $cached_block['html'];
			}
		}
	}

	ob_start();

	$validation = false;

	if ( $form ) {
		// Load the block form since we're in edit mode.
		// Set flag for post REST cleanup of media enqueue count during preloads.
		acf_set_data( 'acf_did_render_block_form', true );

		$block = acf_prepare_block( $attributes );
		$block = acf_add_block_meta_values( $block, $post_id );
		acf_setup_meta( $block['data'], $block['id'], true );

		if ( ! empty( $block['validate'] ) ) {
			$validation = acf_get_block_validation_state( $block, false, false, true );
		}

		$fields = acf_get_block_fields( $block );
		if ( $fields ) {
			acf_prefix_fields( $fields, "acf-{$block['id']}" );

			echo '<div class="acf-block-fields acf-fields" data-block-id="' . esc_attr( $block['id'] ) . '">';
			acf_render_fields( $fields, acf_ensure_block_id_prefix( $block['id'] ), 'div', 'field' );
			echo '</div>';
		} else {
			echo acf_get_empty_block_form_html( $attributes['name'] ); //phpcs:ignore -- escaped in function.
		}
	} else {
		if ( $is_preview ) {
			acf_set_data( 'acf_doing_block_preview', true );
		}

		// Capture block render output.
		acf_render_block( $attributes, $content, $is_preview, $post_id, $wp_block, $context );

		if ( $is_preview && ! $is_ajax_render ) {
			/**
			 * If we're in preloaded preview, we need to get the validation state for a preview too.
			 * Because the block render resets meta once it's finished to not pollute $post_id, we need to redo that process here.
			 */
			$block = acf_prepare_block( $attributes );
			$block = acf_add_block_meta_values( $block, $post_id );
			acf_setup_meta( $block['data'], $block['id'], true );
			if ( ! empty( $block['validate'] ) ) {
				$validation = acf_get_block_validation_state( $block, false, false, true );
			}
		}
	}

	$html = ob_get_clean();
	$html = is_string( $html ) ? $html : '';

	// Replace <InnerBlocks /> placeholder on front-end, or if we're rendering an ACF block inside another ACF block template.
	if ( ! $is_preview || doing_action( 'acf_block_render_template' ) ) {

		// Wrap content in our acf-inner-container wrapper if necessary.
		if ( $wp_block && $wp_block->block_type->acf_block_version > 1 && apply_filters( 'acf/blocks/wrap_frontend_innerblocks', true, $attributes['name'] ) ) {
			// Check for a class (or className) provided in the template to become the InnerBlocks wrapper class.
			$matches = array();
			if ( preg_match( '/<InnerBlocks(?:[^<]+?)(?:class|className)=(?:["\']\W+\s*(?:\w+)\()?["\']([^\'"]+)[\'"]/', $html, $matches ) ) {
				$class = isset( $matches[1] ) ? $matches[1] : 'acf-innerblocks-container';
			} else {
				$class = 'acf-innerblocks-container';
			}
			$content = '<div class="' . $class . '">' . $content . '</div>';
		}

		$html = acf_replace_inner_blocks_in_block_content( $content, $html );
	}

	$block_cache = array(
		'form' => $form,
		'html' => $html,
	);

	if ( $is_preview && $validation ) {
		// If we're in the preview, also store the validation status in the block cache.
		$block_cache['validation'] = $validation;
	}

	// Store in cache for preloading if we're in the backend.
	acf_get_store( 'block-cache' )->set(
		$attributes['id'],
		$block_cache
	);

	acf_set_data( 'acf_doing_block_preview', false );

	// Prevent edit forms being output to rest endpoints.
	if ( $form && acf_get_data( 'acf_inside_rest_call' ) && apply_filters( 'acf/blocks/prevent_edit_forms_on_rest_endpoints', true ) ) {
		return '';
	}

	return $html;
}

/**
 * Returns the rendered block HTML for v3 blocks.
 *
 * @date    21/1/26
 * @since   6.8
 *
 * @param   array    $attributes The block attributes.
 * @param   string   $content    The block content.
 * @param   boolean  $is_preview Whether or not the block is being rendered for editing preview.
 * @param   integer  $post_id    The current post being edited or viewed.
 * @param   WP_Block $wp_block   The block instance (since WP 5.5).
 * @param   array    $context    The block context array.
 * @return  string   The block HTML.
 */
function acf_rendered_block_v3( $attributes, $content = '', $is_preview = false, $post_id = 0, $wp_block = null, $context = false ) {
	// If context is available from the WP_Block class object and we have no context of our own, use that.
	if ( empty( $context ) && ! empty( $wp_block->context ) ) {
		$context = $wp_block->context;
	}

	// Check if we need to generate a block ID.
	$force_new_id = false;
	if ( acf_block_uses_post_meta( $attributes ) && ! empty( $attributes['id'] ) && empty( $attributes['data'] ) ) {
		$force_new_id = true;
	}

	$attributes['id'] = acf_get_block_id( $attributes, $context, $force_new_id );

	// Only use the cache in the block editor for preloading.
	if ( $is_preview ) {
		$cached_block = acf_get_store( 'block-cache' )->get( $attributes['id'] );
		if ( $cached_block ) {
			return $cached_block['html'];
		}
	}

	$validation = false;
	$form       = '';
	$fields     = false;

	$block = acf_prepare_block( $attributes );
	$block = acf_add_block_meta_values( $block, $post_id );
	acf_setup_meta( $block['data'], $block['id'], true );

	// Only render the block form in the admin/preview context to avoid
	// enqueueing editor assets (e.g. wp_editor) on the front end.
	if ( $is_preview ) {
		// Load the block form
		// Set flag for post REST cleanup of media enqueue count during preloads.
		acf_set_data( 'acf_did_render_block_form', true );

		if ( ! empty( $block['validate'] ) ) {
			$validation = acf_get_block_validation_state( $block, false, false, true );
		}

		$fields = acf_get_block_fields( $block );
		if ( $fields ) {
			acf_prefix_fields( $fields, "acf-{$block['id']}" );

			ob_start();
			echo '<div class="acf-block-fields acf-fields" data-block-id="' . esc_attr( $block['id'] ) . '">';
			acf_render_fields( $fields, acf_ensure_block_id_prefix( $block['id'] ), 'div', 'field' );
			echo '</div>';
			$form = ob_get_clean();
		} else {
			ob_start();
			echo acf_get_empty_block_form_html( $attributes['name'] ); //phpcs:ignore -- Output of acf_get_empty_block_form_html() is already escaped via acf_esc_html() for use as text within this HTML container.
			$form = ob_get_clean();
		}

		// Now that the form has been rendered, reset field values
		// as they may need to be different depending on if acf_doing_block_preview is true or false.
		// An example of this is the flexible content field, which shows disabled fields in the form, but not the preview.
		acf_get_store( 'values' )->reset();
	}

	// When preview rendering is disabled for this block, skip template rendering in the editor.
	// The block's template still renders normally on the front-end (when $is_preview is false).
	if ( $is_preview && isset( $block['render_preview'] ) && false === $block['render_preview'] ) {
		$html = '';
		// Mirror the else branch: always leave the flag as false when returning,
		// so a stale true value from an outer/previous render doesn't affect subsequent blocks.
		acf_set_data( 'acf_doing_block_preview', false );
	} else {
		// Capture block render output.
		acf_set_data( 'acf_doing_block_preview', true );

		ob_start();
		acf_render_block( $attributes, $content, $is_preview, $post_id, $wp_block, $context );
		acf_set_data( 'acf_doing_block_preview', false );
		$html = ob_get_clean();
		$html = is_string( $html ) ? $html : '';
	}

	// Replace <InnerBlocks /> placeholder on front-end, or if we're rendering an ACF block inside another ACF block template.
	if ( ! $is_preview || doing_action( 'acf_block_render_template' ) ) {

		// Wrap content in our acf-inner-container wrapper if necessary.
		if ( apply_filters( 'acf/blocks/wrap_frontend_innerblocks', true, $attributes['name'] ) ) {
			// Check for a class (or className) provided in the template to become the InnerBlocks wrapper class.
			$matches = array();
			if ( preg_match( '/<InnerBlocks(?:[^<]+?)(?:class|className)=(?:["\']\W+\s*(?:\w+)\()?["\']([^\'"]+)[\'"]/', $html, $matches ) ) {
				$class = isset( $matches[1] ) ? $matches[1] : 'acf-innerblocks-container';
			} else {
				$class = 'acf-innerblocks-container';
			}
			$content = '<div class="' . $class . '">' . $content . '</div>';
		}

		$html = acf_replace_inner_blocks_in_block_content( $content, $html );
	}

	$block_cache = array(
		'form'   => $form,
		'html'   => $html,
		'fields' => $fields,
	);

	if ( $validation ) {
		// Also store the validation status in the block cache.
		$block_cache['validation'] = $validation;
	}

	$block_toolbar_fields = acf_process_block_toolbar_fields( apply_filters( 'acf/blocks/top_toolbar_fields', array(), $block, $content, $is_preview, $post_id, $wp_block, $context ) );
	if ( ! empty( $block_toolbar_fields ) ) {
		$block_cache['blockToolbarFields'] = $block_toolbar_fields;
	}

	// Store in cache for preloading if we're in the backend.
	acf_get_store( 'block-cache' )->set(
		$attributes['id'],
		$block_cache
	);

	return $html;
}

/**
 * Replaces InnerBlocks strings in a block with the inner block content.
 *
 * @since 6.8
 * @param string $content The block content.
 * @param string $html    The block html.
 * @return string
 */
function acf_replace_inner_blocks_in_block_content( $content, $html ) {

	$html = preg_replace_callback(
		'/<InnerBlocks([\S\s]*?)\/>/',
		function ( $matches ) use ( $content ) {
			return $content;
		},
		$html
	);

	return $html;
}

/**
 * Renders the block HTML.
 *
 * @since   5.7.12
 *
 * @param   array    $attributes The block attributes.
 * @param   string   $content    The block content.
 * @param   boolean  $is_preview Whether or not the block is being rendered for editing preview.
 * @param   integer  $post_id    The current post being edited or viewed.
 * @param   WP_Block $wp_block   The block instance (since WP 5.5).
 * @param   array    $context    The block context array.
 * @return  void|string
 */
function acf_render_block( $attributes, $content = '', $is_preview = false, $post_id = 0, $wp_block = null, $context = false ) {

	// Prepare block ensuring all settings and attributes exist.
	$block = acf_prepare_block( $attributes );
	if ( ! $block ) {
		return '';
	}

	// Track the current block version so acf_inline_text_editing_attrs() and
	// acf_inline_toolbar_editing_attrs() can access it during rendering.
	// Save/restore handles nested blocks (including InnerBlocks) correctly.
	$previous_version = acf_get_data( 'acf_current_block_version' );
	acf_set_data( 'acf_current_block_version', $block['acf_block_version'] ?? null );

	// Track the user relational field values are checked against, for acf_remove_unreadable_formatted_post_ids().
	$previous_reader = acf_get_data( 'acf_block_reader' );
	acf_set_data( 'acf_block_reader', _acf_get_block_reader( $is_preview ) );

	// Find post_id if not defined.
	if ( ! $post_id ) {
		$post_id = get_the_ID();
	}

	// Enqueue block type assets.
	acf_enqueue_block_type_assets( $block );

	$block = acf_add_block_meta_values( $block, $post_id );

	// Setup postdata allowing get_field() to work.
	acf_setup_meta( $block['data'], $block['id'], true );

	// Call render_callback.
	if ( is_callable( $block['render_callback'] ) ) {
		if ( $is_preview && ! empty( $block['auto_inline_editing'] ) && ! empty( $block['acf_block_version'] ) && $block['acf_block_version'] >= 3 ) {
			// In order to allow block render templates to support any html tags,
			// we must assume that escaping has already been properly handled by the block render template here.
			// Typically we'd use something like wp_kses here, but that would limit the HTML tags that can be used.
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo apply_inline_editing_attributes_to_render_callback( $block['render_callback'], $block, $content, $is_preview, $post_id, $wp_block, $context );
		} else {
			call_user_func( $block['render_callback'], $block, $content, $is_preview, $post_id, $wp_block, $context );
		}

		// Or include template.
	} elseif ( $block['render_template'] ) {
		do_action( 'acf_block_render_template', $block, $content, $is_preview, $post_id, $wp_block, $context );
	}

	// Reset postdata.
	acf_reset_meta( $block['id'] );

	// Restore the previous block version and reader for the parent block's context.
	acf_set_data( 'acf_current_block_version', $previous_version );
	acf_set_data( 'acf_block_reader', $previous_reader );
}

/**
 * The internal ACF function to return the user whose read access is checked for an ACF Block's
 * relational field values while it renders.
 *
 * Editing previews and previews of posts can show data the current user has just entered, so they're
 * checked against the current user.
 *
 * Otherwise, blocks saved in a post or synced pattern were saved by someone who can edit it, so they're
 * checked against its author, wherever its content is shown, such as on the front end or in the REST API.
 * Posts the author picked show to every visitor, and posts they couldn't have picked are left out, even if
 * an editor published the post without noticing them. Posts that an editor picked for another user's post,
 * and that the author can't read, are left out too.
 *
 * Blocks rendered by a synced pattern are saved in the pattern, and other blocks rendered by `the_content`
 * are saved in the current post. Posts whose content is shown inside a synced pattern, such as by a Query
 * Loop in the pattern, are treated as part of the pattern.
 *
 * Blocks that aren't saved in a post or synced pattern are checked against the current user if they're
 * rendered in the admin, by AJAX or by a REST API endpoint, such as the block renderer, which can render
 * any data. On the front end, they're in places like template parts and widgets, which only users who can
 * edit the theme can change, so they aren't checked.
 *
 * @since 6.8.11
 *
 * @param boolean $is_preview Whether the block is being rendered for an editing preview.
 * @return WP_User|false The user, or false if the block's values aren't checked.
 */
function _acf_get_block_reader( $is_preview ) {
	if ( $is_preview || is_preview() ) {
		return wp_get_current_user();
	}

	$source = acf_get_data( 'acf_synced_pattern' );

	if ( ! $source && doing_filter( 'the_content' ) ) {
		$source = get_post();
	}

	if ( $source ) {
		return new WP_User( (int) $source->post_author );
	}

	if ( is_admin() || wp_doing_ajax() || acf_get_data( 'acf_rest_block_render_depth' ) ) {
		return wp_get_current_user();
	}

	return false;
}

/**
 * The internal ACF function to record that a REST API endpoint has started handling a request, so blocks
 * it renders that aren't saved in a post are checked against the current user.
 *
 * @since 6.8.11
 *
 * @param mixed $response The response, or an error.
 * @return mixed The unchanged response.
 */
function _acf_start_rest_block_render( $response ) {
	acf_set_data( 'acf_rest_block_render_depth', (int) acf_get_data( 'acf_rest_block_render_depth' ) + 1 );

	return $response;
}

/**
 * The internal ACF function to record that a REST API endpoint has finished handling a request.
 *
 * @since 6.8.11
 *
 * @param mixed $response The response, or an error.
 * @return mixed The unchanged response.
 */
function _acf_end_rest_block_render( $response ) {
	acf_set_data( 'acf_rest_block_render_depth', max( 0, (int) acf_get_data( 'acf_rest_block_render_depth' ) - 1 ) );

	return $response;
}

/**
 * The internal ACF function to stop the REST API's block renderer rendering an ACF block where its `post_types`
 * setting doesn't make it available, as acf_ajax_fetch_block() does.
 *
 * This runs after the endpoint's permission check, so its result reveals nothing about posts the user can't edit.
 *
 * The endpoint is identified by the route pattern the request matched, not the requested path: routes match
 * case-insensitively, so a path such as `/wp/v2/Block-Renderer/...` still reaches the block renderer.
 *
 * @since 6.8.13
 *
 * @param mixed           $result  The dispatch result, or null to let the endpoint handle the request.
 * @param WP_REST_Request $request The request.
 * @param string          $route   The route pattern the request matched.
 * @return mixed The unchanged result, or an error if the block isn't available.
 */
function _acf_check_rest_block_renderer_post_type( $result, $request, $route = '' ) {
	if ( null !== $result || ! $request instanceof WP_REST_Request || 0 !== strpos( (string) $route, '/wp/v2/block-renderer/' ) ) {
		return $result;
	}

	$block_type = acf_get_block_type( (string) $request->get_param( 'name' ) );
	if ( ! $block_type ) {
		return $result;
	}

	$post_id = $request->get_param( 'post_id' );
	$allowed = acf_is_block_type_allowed_on_post( $block_type, $post_id );

	// Without a post, the endpoint only checks that the user can edit posts. Require what fetch-block requires.
	// The endpoint treats any post_id below 1 as no post, so check for that rather than an empty value.
	if ( $allowed && ! empty( $block_type['post_types'] ) && (int) $post_id <= 0 ) {
		$allowed = current_user_can( apply_filters( 'acf/blocks/render_capability', 'edit_theme_options', $post_id ) );
	}

	if ( ! $allowed ) {
		return new WP_Error( 'acf_block_not_allowed', __( 'This block is not available here.', 'acf' ), array( 'status' => 403 ) );
	}

	return $result;
}

/**
 * The internal ACF function to record that blocks rendered by a synced pattern are saved in the pattern,
 * by wrapping the render callback of the `core/block` block type.
 *
 * A synced pattern renders its blocks by rendering its own block instance again, so the `render_block`
 * filter runs twice for it and can't be used to find where the pattern ends.
 *
 * @since 6.8.11
 *
 * @param array  $args       The block type's arguments.
 * @param string $block_type The block type's name.
 * @return array The block type's arguments.
 */
function _acf_track_synced_pattern( $args, $block_type ) {
	if ( 'core/block' !== $block_type || empty( $args['render_callback'] ) || ! is_callable( $args['render_callback'] ) ) {
		return $args;
	}

	$render_callback         = $args['render_callback'];
	$args['render_callback'] = function ( $attributes, $content = '', $block = null ) use ( $render_callback ) {
		$previous_pattern = acf_get_data( 'acf_synced_pattern' );
		acf_set_data( 'acf_synced_pattern', empty( $attributes['ref'] ) ? null : get_post( (int) $attributes['ref'] ) );

		try {
			return call_user_func( $render_callback, $attributes, $content, $block );
		} finally {
			acf_set_data( 'acf_synced_pattern', $previous_pattern );
		}
	};

	return $args;
}

/**
 * Checks if a path uses a PHP stream wrapper, such as `phar://` or `php://`.
 *
 * @since 6.8.7
 *
 * @param string $path The path to check.
 * @return boolean True if the path begins with a stream wrapper.
 */
function acf_path_has_stream_wrapper( $path ) {
	return (bool) preg_match( '#^[a-zA-Z][a-zA-Z0-9.+-]*://#', (string) $path );
}

/**
 * Locate and include an ACF block's template.
 *
 * @since   6.0.4
 *
 * @param   array $block The block props.
 */
function acf_block_render_template( $block, $content, $is_preview, $post_id, $wp_block, $context ) {
	// Always resolve the block path from the registered block type rather than the
	// passed block, so a path in the saved block attributes can never be included.
	$block_type      = acf_get_block_type( $block['name'] ?? '' );
	$registered_path = $block_type['path'] ?? '';
	$render_template = $block['render_template'] ?? '';

	// Locate template. Templates are always included from the local filesystem, so
	// reject stream wrappers such as `phar://` or `php://` before touching the disk.
	if ( acf_path_has_stream_wrapper( $render_template ) ) {
		$path = '';
	} elseif ( $registered_path && file_exists( $registered_path . '/' . $render_template ) ) {
		$path = $registered_path . '/' . $render_template;
	} elseif ( file_exists( $render_template ) ) {
		$path = $render_template;
	} else {
		$path = locate_template( $render_template );
	}

	do_action( 'acf/blocks/pre_block_template_render', $block, $content, $is_preview, $post_id, $wp_block, $context );

	// Include template.
	if ( file_exists( $path ) ) {
		if ( $is_preview && ! empty( $block['auto_inline_editing'] ) && ! empty( $block['acf_block_version'] ) && $block['acf_block_version'] >= 3 ) {
			$result = apply_inline_editing_attributes_to_render_template( $path, $block, $content, $is_preview, $post_id, $wp_block, $context );

			// In order to allow block render templates to support any html tags,
			// we must assume that escaping has already been properly handled by the block render template here.
			// Typically we'd use something like wp_kses here, but that would limit the HTML tags that can be used.
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo $result;
		} else {
			include $path;
		}
	} elseif ( $is_preview ) {
		echo acf_esc_html( apply_filters( 'acf/blocks/template_not_found_message', '<p>' . __( 'The render template for this ACF Block was not found', 'acf' ) . '</p>' ) );
	}

	do_action( 'acf/blocks/post_block_template_render', $block, $content, $is_preview, $post_id, $wp_block, $context );
}

/**
 * Returns an array of all fields for the given block.
 *
 * @date    24/10/18
 * @since   5.8.0
 *
 * @param   array $block The block props.
 * @return  array
 */
function acf_get_block_fields( $block ) {
	$fields = array();

	// We need at least a block name to check.
	if ( empty( $block['name'] ) ) {
		return $fields;
	}

	// Get field groups for this block.
	$field_groups = acf_get_field_groups(
		array(
			'block' => $block['name'],
		)
	);

	// Loop over results and append fields.
	if ( $field_groups ) {
		foreach ( $field_groups as $field_group ) {
			$fields = array_merge( $fields, acf_get_fields( $field_group ) );
		}
	}

	return $fields;
}

/**
 * Enqueues and localizes block scripts and styles.
 *
 * @since   5.7.13
 *
 * @return  void
 */
function acf_enqueue_block_assets() {

	// Localize text.
	acf_localize_text(
		array(
			'Switch to Edit'            => __( 'Switch to Edit', 'acf' ),
			'Switch to Preview'         => __( 'Switch to Preview', 'acf' ),
			'Change content alignment'  => __( 'Change content alignment', 'acf' ),
			'Error previewing block'    => __( 'An error occurred when loading the preview for this block.', 'acf' ),
			'Error loading block form'  => __( 'An error occurred when loading the block in edit mode.', 'acf' ),
			'Edit Block'                => __( 'Edit Block', 'acf' ),
			'Open Expanded Editor'      => __( 'Open Expanded Editor', 'acf' ),
			'Error previewing block v3' => __( 'The preview for this block couldn’t be loaded. Review its content or settings for issues.', 'acf' ),
			'ACF Block'                 => __( 'ACF Block', 'acf' ),
			'Done'                      => __( 'Done', 'acf' ),

			/* translators: %s: Block type title */
			'%s settings'              => __( '%s settings', 'acf' ),
		)
	);

	// Get block types.
	$block_types = array_map(
		function ( $block ) {
			// Render Callback may contain a incompatible class for JSON encoding. Turn it into a boolean for the frontend.
			$block['render_callback'] = ! empty( $block['render_callback'] );

			// Get the expanded editor button text from block.json (if set).
			$block_json_text = ! empty( $block['expanded_editor_button_text'] ) ? $block['expanded_editor_button_text'] : '';

			/**
			 * Filters the default expanded editor button text for blocks.
			 *
			 * This filter provides a global default for the "Open Expanded Editor" button text.
			 * The block.json `expandedEditorButtonText` setting takes precedence over this filter.
			 *
			 * @since 6.8.0
			 *
			 * @param string $button_text The default button text. Empty string uses "Open Expanded Editor" translation.
			 * @param array  $block       The block configuration array.
			 * @return string The filtered default button text.
			 */
			$default_text = apply_filters( 'acf/blocks/default_expanded_editor_button_text', '', $block );

			// Block.json setting takes precedence over the filter default.
			$button_text = $block_json_text ? $block_json_text : $default_text;

			// Button labels are rendered as plain text, so strip tags rather than allowing any HTML.
			$block['expanded_editor_button_text'] = is_string( $button_text ) ? esc_html( wp_strip_all_tags( $button_text ) ) : '';

			// Cast so PHP-falsy values such as '0' don't enable preview scripts in JS.
			$block['allow_dangerous_preview_scripts'] = ! empty( $block['allow_dangerous_preview_scripts'] );

			// Get the placeholder button text from block.json (if set).
			$block_json_placeholder_text = ! empty( $block['placeholder_button_text'] ) ? $block['placeholder_button_text'] : '';

			/**
			 * Filters the default placeholder button text for blocks.
			 *
			 * This filter provides a global default for the "Edit Block" button shown in the
			 * placeholder of blocks that don't render a preview.
			 * The block.json `placeholderButtonText` setting takes precedence over this filter.
			 *
			 * @since 6.8.12
			 *
			 * @param string $button_text The default button text. Empty string uses "Edit Block" translation.
			 * @param array  $block       The block configuration array.
			 * @return string The filtered default button text.
			 */
			$default_placeholder_text = apply_filters( 'acf/blocks/default_placeholder_button_text', '', $block );

			// Block.json setting takes precedence over the filter default.
			$placeholder_text = $block_json_placeholder_text ? $block_json_placeholder_text : $default_placeholder_text;

			// Button labels are rendered as plain text, so strip tags rather than allowing any HTML.
			$block['placeholder_button_text'] = is_string( $placeholder_text ) ? esc_html( wp_strip_all_tags( $placeholder_text ) ) : '';

			return $block;
		},
		acf_get_block_types()
	);

	// Localize data.
	acf_localize_data(
		array(
			'blockTypes'                           => array_values( $block_types ),
			'postType'                             => get_post_type(),
			'allowDangerousPreviewScriptsInBlocks' => acf_blocks_allow_dangerous_preview_scripts(),
		)
	);

	// Enqueue script.
	$min = defined( 'ACF_DEVELOPMENT_MODE' ) && ACF_DEVELOPMENT_MODE ? '' : '.min';

	$blocks_js_path = acf_get_url( "assets/build/js/pro/acf-pro-blocks{$min}.js" );

	wp_enqueue_script( 'acf-blocks', $blocks_js_path, array( 'acf-input', 'wp-blocks', 'wp-element', 'react' ), ACF_VERSION, true );

	// Enqueue block assets.
	array_map( 'acf_enqueue_block_type_assets', $block_types );

	// During the edit screen loading, WordPress renders all blocks in its own attempt to preload data.
	// Retrieve any cached block HTML and include this in the localized data.
	if ( acf_get_setting( 'preload_blocks' ) ) {
		$preloaded_blocks = acf_get_store( 'block-cache' )->get_data();

		acf_localize_data(
			array(
				'preloadedBlocks' => $preloaded_blocks,
			)
		);
	}
}

/**
 * Enqueues scripts and styles to load inside the block editor iframe.
 * This allows us to do things like style contenteditable, and other inline editing elements.
 *
 * @since   6.7
 */
function acf_enqueue_in_iframe_styles() {
	if ( is_admin() ) {
		$min      = defined( 'ACF_DEVELOPMENT_MODE' ) && ACF_DEVELOPMENT_MODE ? '' : '.min';
		$css_path = acf_get_url( "assets/build/css/pro/acf-styles-in-iframe-for-blocks{$min}.css" );
		wp_enqueue_style( 'acf-inline-editing-styles', $css_path, ACF_VERSION, true );
	}
}
add_action( 'enqueue_block_assets', 'acf_enqueue_in_iframe_styles' );

/**
 * Enqueues scripts and styles for a specific block type.
 *
 * @since   5.7.13
 *
 * @param   array $block_type The block type settings.
 * @return  void
 */
function acf_enqueue_block_type_assets( $block_type ) {

	// Generate handle from name.
	$handle = 'block-' . acf_slugify( $block_type['name'] );

	// Enqueue style.
	if ( $block_type['enqueue_style'] ) {
		wp_enqueue_style( $handle, $block_type['enqueue_style'], array(), ACF_VERSION, 'all' );
	}

	// Enqueue script.
	if ( $block_type['enqueue_script'] ) {
		wp_enqueue_script( $handle, $block_type['enqueue_script'], array(), ACF_VERSION, true );
	}

	// Enqueue assets callback.
	if ( $block_type['enqueue_assets'] && is_callable( $block_type['enqueue_assets'] ) ) {
		call_user_func( $block_type['enqueue_assets'], $block_type );
	}
}

/**
 * Handles the ajax request for block data.
 *
 * @since   5.7.13
 *
 * @return  void
 */
function acf_ajax_fetch_block() {
	// Validate ajax request.
	if ( ! acf_verify_ajax() ) {
		wp_send_json_error();
	}

	// Get request args.
	$args = acf_request_args(
		array(
			'post_id'  => 0,
			'clientId' => null,
			'query'    => array(),
		)
	);

	// Verify capability.
	if ( ! empty( $args['post_id'] ) && is_numeric( $args['post_id'] ) ) {
		// Editing a normal post - we can verify if the user has access to that post.
		if ( ! acf_current_user_can_edit_post( (int) $args['post_id'] ) ) {
			wp_send_json_error();
		}
	} else {
		// Could be editing a widget, using the site editor, etc.
		$render_capability = apply_filters( 'acf/blocks/render_capability', 'edit_theme_options', $args['post_id'] );

		if ( ! current_user_can( $render_capability ) ) {
			wp_send_json_error();
		}
	}

	$args['block']   = isset( $_REQUEST['block'] ) ? $_REQUEST['block'] : false; //phpcs:ignore -- requires auth; designed to contain unescaped html.
	$args['context'] = isset( $_REQUEST['context'] ) ? $_REQUEST['context'] : array(); //phpcs:ignore -- requires auth; designed to contain unescaped html.

	$block       = $args['block'];
	$query       = $args['query'];
	$client_id   = $args['clientId'];
	$raw_context = $args['context'];
	$post_id     = $args['post_id'];

	// Bail early if no block.
	if ( ! $block ) {
		wp_send_json_error();
	}

	// Unslash and decode $_POST data for block and context.
	$block = wp_unslash( $block );
	$block = json_decode( $block, true );

	$context = false;
	if ( ! empty( $raw_context ) ) {
		$raw_context = wp_unslash( $raw_context );
		$raw_context = json_decode( $raw_context, true );
		if ( is_array( $raw_context ) ) {
			$context = $raw_context;
			// Check if a postId is set in the context, and verify the user has access to that post.
			if ( isset( $context['postId'] ) ) {
				if ( ! acf_current_user_can_edit_post( intval( $context['postId'] ) ) ) {
					wp_send_json_error();
				}
				$post_id = intval( $context['postId'] );
			} else {
				$post_id = intval( $args['post_id'] );
			}
		}
	}

	// Check if clientId should become $block['id'].
	if ( empty( $block['id'] ) && ! empty( $client_id ) ) {
		$block['id'] = $client_id;
	}

	// Prepare block ensuring all settings and attributes exist.
	$block = acf_prepare_block( $block );

	if ( ! $block ) {
		wp_send_json_error();
	}

	// Check the block is available on the post being edited. In a Query Loop, $post_id is the looped post instead.
	if ( ! acf_is_block_type_allowed_on_post( acf_get_block_type( $block['name'] ), $args['post_id'] ) ) {
		wp_send_json_error( null, 403 );
	}

	$block = acf_add_block_meta_values( $block, $post_id );

	// Load field defaults when first previewing a block.
	$first_preview = false;
	if ( ! empty( $query['preview'] ) && ! $block['data'] ) {
		$fields = acf_get_block_fields( $block );
		foreach ( $fields as $field ) {
			$block['data'][ "_{$field['name']}" ] = $field['key'];
		}
		$first_preview = true;
	}

	// Setup postdata allowing form to load meta.
	acf_setup_meta( $block['data'], $block['id'], true );

	// Setup main postdata for post_id.
	global $post;
	//phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- required for block template rendering.
	$post = get_post( $post_id );
	setup_postdata( $post );

	// Vars.
	$response = array( 'clientId' => $client_id );

	// Check if we've recieved serialised form data
	$use_post_data = false;
	if ( ! empty( $block['data'] ) && is_array( $block['data'] ) ) {
		// Ensure we've got field keys posted.
		$valid_field_keys = array_filter( array_keys( $block['data'] ), 'acf_is_field_key' );
		if ( ! empty( $valid_field_keys ) ) {
			$use_post_data = true;
		}
	}

	$query['validate'] = ( ! empty( $query['validate'] ) && ( $query['validate'] === 'true' || $query['validate'] === true ) );
	if ( ! empty( $query['validate'] ) || ! empty( $block['validate'] ) ) {
		$response['validation'] = acf_get_block_validation_state( $block, $first_preview, $use_post_data );
	}

	// Query form.
	if ( ! empty( $query['form'] ) ) {

		// Load fields for form.
		$fields = acf_get_block_fields( $block );

		// Prefix field inputs to avoid multiple blocks using the same name/id attributes.
		acf_prefix_fields( $fields, "acf-{$block['id']}" );

		if ( $fields ) {
			$response['fields'] = $fields;

			// Start Capture.
			ob_start();

			// Render.
			echo '<div class="acf-block-fields acf-fields" data-block-id="' . esc_attr( $block['id'] ) . '">';
				acf_render_fields( $fields, $block['id'], 'div', 'field' );
			echo '</div>';

			// Store Capture.
			$response['form'] = ob_get_clean();
		} else {
			// There are no fields on this block.
			$response['form'] = acf_get_empty_block_form_html( $block['name'] ); //phpcs:ignore -- escaped in function.
		}
	}

	// Query preview.
	if ( ! empty( $query['preview'] ) ) {
		// Render_callback vars.
		$content    = '';
		$is_preview = true;

		// Render and store HTML.
		$response['preview'] = acf_rendered_block( $block, $content, $is_preview, $post_id, null, $context, true );

		$response['blockToolbarFields'] = acf_process_block_toolbar_fields( apply_filters( 'acf/blocks/top_toolbar_fields', array(), $block, $content, $is_preview, $post_id, null, $context ) );
	}

	// Send response.
	wp_send_json_success( $response );
}

// Register ajax action.
acf_register_ajax( 'fetch-block', 'acf_ajax_fetch_block' );

/**
 * Render the empty block form for when a block has no fields assigned.
 *
 * @since   6.0.0
 *
 * @param   string $block_name The block name current being rendered.
 * @return  string The html that makes up a block form with no fields.
 */
function acf_get_empty_block_form_html( $block_name ) {

	$message = __( 'This block contains no editable fields.', 'acf' );

	if ( acf_current_user_can_admin() ) {
		$message .= ' ';
		$message .= sprintf(
			/* translators: %s: an admin URL to the field group edit screen */
			__( 'Assign a <a href="%s" target="_blank">field group</a> to add fields to this block.', 'acf' ),
			admin_url( 'edit.php?post_type=acf-field-group' )
		);
	}

	$message = apply_filters( 'acf/blocks/no_fields_assigned_message', $message, $block_name );

	if ( ! is_string( $message ) ) {
		$message = '';
	}

	if ( empty( $message ) ) {
		return acf_esc_html( '<div class="acf-empty-block-fields"></div>' );
	} else {
		return acf_esc_html( '<div class="acf-block-fields acf-fields acf-empty-block-fields">' . $message . '</div>' );
	}
}

/**
 * Parse content that may contain HTML block comments and saves ACF block meta.
 *
 * @since   5.7.13
 *
 * @param   string $text Content that may contain HTML block comments.
 * @return  string
 */
function acf_parse_save_blocks( $text = '' ) {

	// Search text for dynamic blocks and modify attrs.
	return addslashes(
		preg_replace_callback(
			'/<!--\s+wp:(?P<name>[\S]+)\s+(?P<attrs>{[\S\s]+?})\s+(?P<void>\/)?-->/',
			'acf_parse_save_blocks_callback',
			stripslashes( $text )
		)
	);
}

// Hook into saving process.
add_filter( 'content_save_pre', 'acf_parse_save_blocks', 5, 1 );

/**
 * Callback used in preg_replace to modify ACF Block comment.
 *
 * @since   5.7.13
 *
 * @param   array $matches The preg matches.
 * @return  string
 */
function acf_parse_save_blocks_callback( $matches ) {
	// Defaults.
	$name  = isset( $matches['name'] ) ? $matches['name'] : '';
	$attrs = isset( $matches['attrs'] ) ? json_decode( $matches['attrs'], true ) : '';
	$void  = isset( $matches['void'] ) ? $matches['void'] : '';

	// Bail early if missing data or not an ACF Block.
	if ( ! $name || ! $attrs || ! acf_has_block_type( $name ) ) {
		return $matches[0];
	}

	// The block comment's name is authoritative; the "name" attribute is user input and may name another block type.
	$attrs['name'] = $name;

	// Check if we need to generate a block ID.
	$block_id = acf_ensure_block_id_prefix( acf_get_block_id( $attrs ) );

	if ( ! empty( $attrs['data'] ) ) {
		if ( acf_block_uses_post_meta( $attrs ) ) {
			// Block ID is used later to retrieve & save values.
			$attrs['id'] = $block_id;

			// Cache the values until we have a post ID and can save.
			$store = acf_get_store( 'block-meta-values' );
			$store->set( $block_id, $attrs['data'] );

			// No need to store values in post content.
			unset( $attrs['data'] );
		} else {
			// Convert "data" to "meta".
			// No need to check if already in meta format. Local Meta will do this for us.
			$attrs['data'] = acf_setup_meta( _acf_restrict_block_field_key_data( $attrs['data'], $attrs ), $block_id );
		}
	}

	/**
	 * Filters the block attributes before saving.
	 *
	 * @since 5.7.14
	 *
	 * @param array $attrs The block attributes.
	 */
	$attrs = apply_filters( 'acf/pre_save_block', $attrs );

	// Gutenberg expects a specific encoding format.
	$attrs = acf_serialize_block_attributes( $attrs );

	return '<!-- wp:' . $name . ' ' . $attrs . ' ' . $void . '-->';
}

/**
 * Encodes bare ampersands in ACF block data before kses filters block attributes.
 *
 * WordPress 7.2's kses corrupts bare ampersands like "&region=" in block attribute values.
 * Hooked to `pre_kses` before core's wp_pre_kses_block_attributes(), so it covers every
 * wp_kses() call on block content, such as post content and block widgets.
 *
 * @since 6.8.13
 *
 * @param string $content Content to be run through kses.
 * @return string
 */
function acf_pre_kses_normalize_block_data( $content ) {
	static $running = false;

	if ( $running || ! is_string( $content ) || strpos( $content, '<!--' ) === false || strpos( $content, 'wp:' ) === false ) {
		return $content;
	}

	$running = true;

	try {
		$normalized = preg_replace_callback(
			'/<!--\s+wp:(?P<name>[\S]+)\s+(?P<attrs>{[\S\s]+?})\s+(?P<void>\/)?-->/',
			'acf_pre_kses_normalize_block_data_callback',
			$content
		);
	} finally {
		$running = false;
	}

	return null === $normalized ? $content : $normalized;
}
add_filter( 'pre_kses', 'acf_pre_kses_normalize_block_data', 9 );

/**
 * Callback used in preg_replace to encode bare ampersands in an ACF Block comment's data.
 *
 * @since 6.8.13
 *
 * @param array $matches The preg matches.
 * @return string
 */
function acf_pre_kses_normalize_block_data_callback( $matches ) {
	$attrs = json_decode( $matches['attrs'], true );

	if ( ! is_array( $attrs ) || empty( $attrs['data'] ) || ! acf_has_block_type( $matches['name'] ) ) {
		return $matches[0];
	}

	$data = map_deep( $attrs['data'], 'acf_normalize_kses_ampersands' );

	// Leave comments without bare ampersands exactly as they were.
	if ( $data === $attrs['data'] ) {
		return $matches[0];
	}

	$attrs['data'] = $data;
	$void          = isset( $matches['void'] ) ? $matches['void'] : '';

	return '<!-- wp:' . $matches['name'] . ' ' . acf_serialize_block_attributes( $attrs ) . ' ' . $void . '-->';
}

/**
 * Return or generate a block ID.
 *
 * @since 6.0.0
 *
 * @param array   $attributes A block attributes array.
 * @param array   $context    The block context array, defaults to an empty array.
 * @param boolean $force      If we should generate a new block ID even if one exists.
 * @return string A block ID.
 */
function acf_get_block_id( $attributes, $context = array(), $force = false ) {
	$context = is_array( $context ) ? $context : array();

	ksort( $context );
	$attributes['_acf_context'] = $context;
	if ( empty( $attributes['id'] ) || $force ) {
		unset( $attributes['id'] );

		// Remove all empty string values as they're not present in JS hash building.
		foreach ( $attributes as $key => $value ) {
			if ( '' === $value ) {
				unset( $attributes[ $key ] );
			}
		}

		// Check if data is empty and remove it if so to match JS hash building.
		if ( isset( $attributes['data'] ) && empty( $attributes['data'] ) ) {
			unset( $attributes['data'] );
		}

		ksort( $attributes );
		return md5( wp_json_encode( $attributes, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
	}
	return $attributes['id'];
}

/**
 * Ensure a block ID always has a block_ prefix for post meta internals.
 *
 * @since 6.0.0
 *
 * @param string $block_id A possibly non-prefixed block ID.
 * @return string A prefixed block ID.
 */
function acf_ensure_block_id_prefix( $block_id ) {
	if ( substr( $block_id, 0, 6 ) === 'block_' ) {
		return $block_id;
	}
	return 'block_' . $block_id;
}

/**
 * This directly copied from the WordPress core `serialize_block_attributes()` function.
 *
 * We need this in order to make sure that block attributes are stored in a way that is
 * consistent with how Gutenberg sends them over from JS, and so that things like wp_kses()
 * work as expected. Copied from core to get around a bug that was fixed in 5.8.1 or on the off chance
 * that folks are still using WP 5.3 or below.
 *
 * TODO: Remove this when we refactor `acf_parse_save_blocks_callback()` to use `serialize_block()`,
 * or when we're confident that folks aren't using WP versions prior to 5.8.
 *
 * @since 5.12
 *
 * @param array $block_attributes Attributes object.
 * @return string Serialized attributes.
 */
function acf_serialize_block_attributes( $block_attributes ) {
	$encoded_attributes = wp_json_encode( $block_attributes, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	$encoded_attributes = preg_replace( '/--/', '\\u002d\\u002d', $encoded_attributes );
	$encoded_attributes = preg_replace( '/</', '\\u003c', $encoded_attributes );
	$encoded_attributes = preg_replace( '/>/', '\\u003e', $encoded_attributes );
	$encoded_attributes = preg_replace( '/&/', '\\u0026', $encoded_attributes );
	// Regex: /\\"/.
	$encoded_attributes = preg_replace( '/\\\\"/', '\\u0022', $encoded_attributes );

	return $encoded_attributes;
}

/**
 * Handle validating a block's fields and return the validity, and any errors.
 *
 * This function can use values loaded into Local Meta, which means they have to be
 * converted back to the data format before they can be validated.
 *
 * @since 6.3
 *
 * @param array   $block          An array of the block's data attribute.
 * @param boolean $using_defaults True if the block is currently being generated with default values. Default false.
 * @param boolean $use_post_data  True if we should validate the POSTed data rather than local meta values. Default false.
 * @param boolean $on_load        True if we're validating as part of a render. This is essentially the same as a first load. Default false.
 * @return array An array containing a valid boolean, and an errors array.
 */
function acf_get_block_validation_state( $block, $using_defaults = false, $use_post_data = false, $on_load = false ) {
	$block_id = $block['id'];

	if ( $on_load && empty( $block['validate_on_load'] ) ) {
		// If we're in a page load render, and validate on load is false, skip validation.
		$errors = false;
	} elseif ( $use_post_data ) {
		$errors = acf_validate_block_from_post_data( $block );
	} elseif ( $using_defaults || empty( $block['data'] ) ) {
		// If data is empty or it's first preview, load the default fields for this block so we can get a required validation state from the current field set.
		// Treat as "on load" if it's the first render of a block.
		if ( empty( $block['validate_on_load'] ) ) {
			$errors = false;
		} else {
			$errors = acf_validate_block_from_local_meta( $block_id, acf_get_block_fields( $block ), true );
		}
	} else {
		$errors = acf_validate_block_from_local_meta( $block_id, _acf_get_block_meta_field_objects( $block ), false );
	}

	return array(
		'valid'  => empty( $errors ),
		'errors' => $errors,
	);
}

/**
 * Returns the field objects of a block's loaded meta, with their values, for validation and JSON-LD output.
 *
 * Like get_field_objects( $block_id, false ), but only follows `_{name}` references that are local
 * fields, or that the block's field-key data would keep: the top-level fields of field groups located
 * on the block (including the original keys seamless clones save their fields under), and keys the
 * `block` context of `acf/form/{$context}/allowed_field_keys` adds. get_field_objects() looks up every
 * reference in the meta, and block data comes from the request or from post content, so a reference
 * to anything else would cost a database query per key.
 *
 * References are field keys or names. Unlike get_field_objects(), a field's post ID isn't followed:
 * ACF never stores one as a reference, and looking up each ID would cost a query per reference.
 *
 * @since 6.8.13
 * @access private
 *
 * @param array $block The prepared block, with its meta set up by acf_setup_meta().
 * @return array|false The field objects keyed by name, or false when the block has no meta.
 */
function _acf_get_block_meta_field_objects( $block ) {
	$meta = acf_get_meta( $block['id'] );
	if ( empty( $meta ) ) {
		return false;
	}

	$references = array();
	foreach ( $meta as $name => $value ) {
		$reference = $meta[ "_{$name}" ] ?? null;
		if ( is_string( $reference ) ) {
			$references[ $name ] = $reference;
		}
	}

	// Local fields need no query, so only the other references are matched against the block's fields.
	$candidates = array_values(
		array_unique(
			array_filter(
				$references,
				function ( $reference ) {
					return ! acf_is_local_field( $reference );
				}
			)
		)
	);

	$trusted = array();
	if ( $candidates ) {
		$screen  = empty( $block['name'] ) ? array() : array( 'block' => $block['name'] );
		$trusted = _acf_get_located_field_keys( $candidates, $screen, true );

		/** This filter is documented in includes/acf-form-functions.php */
		$trusted = apply_filters( 'acf/form/block/allowed_field_keys', $trusted, $block );
		$trusted = array_flip( acf_normalize_field_keys( $trusted ) );
	}

	$fields = array();
	foreach ( $references as $name => $reference ) {
		if ( ! isset( $trusted[ $reference ] ) && ! acf_is_local_field( $reference ) ) {
			continue;
		}

		// As in get_field_objects(), a reference whose field has another name is a sub field or a prefixed clone.
		$field = acf_get_field( $reference );
		if ( ! $field || $field['name'] !== $name ) {
			continue;
		}

		$field['value']  = acf_get_value( $block['id'], $field );
		$fields[ $name ] = $field;
	}

	return $fields;
}

/**
 * Handle the specific validation for a block from POSTed values.
 *
 * Only the block's own top-level fields and local fields are validated. acf_validate_values() looks
 * up every key it is given, and a key with no field costs a database query, so other keys in the
 * posted data are dropped first (see _acf_filter_block_field_values()).
 *
 * @since 6.3.1
 * @since 6.8.13 Validates only the block's own fields and local fields.
 *
 * @param array $block The block object containing the POSTed values and other block data
 * @return array|boolean An array containing the validation errors, or false if there are no errors.
 */
function acf_validate_block_from_post_data( $block ) {
	$data = _acf_filter_block_field_values( $block['data'], $block );

	acf_reset_validation_errors();
	acf_validate_values( $data, "acf-{$block['id']}" );
	$errors = acf_get_validation_errors();
	return $errors;
}

/**
 * Handle the specific validation for a block from local meta.
 *
 * This function uses the values loaded into Local Meta, which means they have to be
 * converted back to the data format because they can be validated.
 *
 * @since 6.3.1
 *
 * @param string  $block_id       The block ID.
 * @param array   $field_objects  The field objects in local meta to be validated.
 * @param boolean $using_defaults True if this is the first load of the block, when special validation may apply.
 * @return array|boolean An array containing the validation errors, or false if there are no errors.
 */
function acf_validate_block_from_local_meta( $block_id, $field_objects, $using_defaults = false ) {
	if ( empty( $field_objects ) ) {
		return false;
	}

	$using_loaded_meta = false;
	if ( acf_get_data( $block_id . '_loaded_meta_values' ) ) {
		$using_loaded_meta = true;
	}

	acf_reset_validation_errors();
	foreach ( $field_objects as $field ) {
		// Skip for nested fields - these don't work correctly on initial load of a saved block.
		if ( ! empty( $field['sub_fields'] ) ) {
			continue;
		}

		// If we're using default values, or loaded meta we may have values which are about to be populated at field render, so shouldn't raise errors here.
		if ( $using_defaults || $using_loaded_meta ) {
			// Fields with conditional logic applied shouldn't be validated during first load as conditionals aren't respected.
			if ( ! empty( $field['conditional_logic'] ) ) {
				continue;
			}

			// If we've got a empty value with a default value set and it's first load, don't produce a validation error as it will be substituted on render.
			if ( $field['required'] && empty( $field['value'] ) && ! empty( $field['default_value'] ) ) {
				continue;
			}

			// If we're loading a few radio or select-like fields, without allow null, HTML will automatically select the first value on render, so skip here.
			if ( $field['required'] && in_array( $field['type'], array( 'radio', 'button_group', 'select' ), true ) && ! $field['allow_null'] ) {
				continue;
			}
		}

		$key   = $field['key'];
		$value = $field['value'];
		acf_validate_value( $value, $field, "acf-{$block_id}[{$key}]" );
	}

	return acf_get_validation_errors();
}

/**
 * Set ACF data before a rest call if media scripts have not been enqueued yet for after REST reset.
 *
 * @date    07/06/22
 * @since   6.0
 *
 * @param   WP_REST_Response|WP_HTTP_Response|WP_Error|mixed $response The WordPress response object.
 * @return  mixed
 */
function acf_set_after_rest_media_enqueue_reset_flag( $response ) {
	global $wp_actions;

	// Skip nested requests so they don't overwrite the outer request's state.
	$depth = (int) acf_get_data( 'acf_rest_media_reset_depth' );
	acf_set_data( 'acf_rest_media_reset_depth', $depth + 1 );
	if ( $depth > 0 ) {
		return $response;
	}

	acf_set_data( 'acf_inside_rest_call', true );
	acf_set_data( 'acf_should_reset_media_enqueue', empty( $wp_actions['wp_enqueue_media'] ) );
	acf_set_data( 'acf_did_render_block_form', false );

	return $response;
}
add_filter( 'rest_request_before_callbacks', 'acf_set_after_rest_media_enqueue_reset_flag' );

/**
 * Reset wp_enqueue_media action count after REST call so it can happen inside the main execution if required.
 *
 * @date    07/06/22
 * @since   6.0
 *
 * @param   WP_REST_Response|WP_HTTP_Response|WP_Error|mixed $response The WordPress response object.
 * @return  mixed
 */
function acf_reset_media_enqueue_after_rest( $response ) {
	// Only the outermost request resets.
	$depth = max( 0, (int) acf_get_data( 'acf_rest_media_reset_depth' ) - 1 );
	acf_set_data( 'acf_rest_media_reset_depth', $depth );
	if ( $depth > 0 ) {
		return $response;
	}

	acf_set_data( 'acf_inside_rest_call', false );
	if ( acf_get_data( 'acf_should_reset_media_enqueue' ) && acf_get_data( 'acf_did_render_block_form' ) ) {
		global $wp_actions;
		//phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- no other option here as this works around a breaking WordPress change with REST preload scopes.
		$wp_actions['wp_enqueue_media'] = 0;
	}

	return $response;
}
add_filter( 'rest_request_after_callbacks', 'acf_reset_media_enqueue_after_rest' );

/**
 * Checks if the provided block is configured to save/load post meta.
 *
 * @since 6.3
 *
 * @param array $block The block to check.
 * @return boolean
 */
function acf_block_uses_post_meta( $block ): bool {
	// Use the registered block type, so block attributes saved in post content can't enable post meta storage.
	$block_type = empty( $block['name'] ) ? null : acf_get_block_type( $block['name'] );

	return ! empty( $block_type['use_post_meta'] );
}

/**
 * Loads ACF field values from the post meta if the block is configured to do so.
 *
 * @since 6.3
 *
 * @param array   $block   The block to get values for.
 * @param integer $post_id The ID of the post to retrieve meta from.
 * @return array
 */
function acf_add_block_meta_values( $block, $post_id ) {
	// Bail if the block already has data (i.e. previewing an update).
	if ( ! is_array( $block ) || ! empty( $block['data'] ) ) {
		return $block;
	}

	// Bail if block doesn't load from meta.
	if ( ! acf_block_uses_post_meta( $block ) ) {
		return $block;
	}

	// Bail if we don't have a post ID or block ID.
	if ( empty( $post_id ) || empty( $block['id'] ) ) {
		return $block;
	}

	$fields = acf_get_block_fields( $block );

	if ( empty( $fields ) ) {
		return $block;
	}

	$values   = array();
	$store    = acf_get_store( 'values' );
	$block_id = acf_ensure_block_id_prefix( $block['id'] );

	foreach ( $fields as $field ) {
		$value = acf_get_value( $post_id, $field );

		// Make sure we got a value (i.e. $allow_load = true).
		if ( ! $store->has( "{$post_id}:{$field['name']}" ) ) {
			continue;
		}

		$store->set( "{$block_id}:{$field['name']}", $value );

		$values[ $field['name'] ]       = $value;
		$values[ '_' . $field['name'] ] = $field['key']; // TODO: Is there a better way to generate this?
	}

	$block['data'] = $values;

	acf_set_data( $block_id . '_loaded_meta_values', true );

	return $block;
}

/**
 * Stores ACF field values in post meta for any blocks configured to do so.
 *
 * @since 6.3
 *
 * @param integer $post_id The ID of the post being saved.
 * @param WP_Post $post    The post object.
 * @return void
 */
function acf_save_block_meta_values( $post_id, $post ) {
	$meta_values = acf_get_block_meta_values_to_save( $post->post_content, $post_id );

	if ( empty( $meta_values ) ) {
		return;
	}

	// Block meta values come from post_content, never from uploads.
	acf_discard_uploaded_field_values();

	// Save values for any post meta blocks.
	acf_save_post( $post_id, $meta_values );
}
add_action( 'save_post', 'acf_save_block_meta_values', 10, 2 );

/**
 * Iterates over blocks in post content and retrieves values
 * that need to be saved to post meta.
 *
 * @since 6.3
 * @since 6.8.11 Restricts each block's values to its own fields, keyed by field key.
 *
 * @param string         $content The content saved for the post.
 * @param integer|string $post_id The post being saved.
 * @return array An array containing the field values that need to be saved.
 */
function acf_get_block_meta_values_to_save( $content = '', $post_id = 0 ) {
	$meta_values = array();

	// Bail early if not in a format we expect or if it has no blocks.
	if ( ! is_string( $content ) || empty( $content ) || ! has_blocks( $content ) ) {
		return $meta_values;
	}

	$blocks = parse_blocks( $content );

	// Bail if no blocks to save.
	if ( ! is_array( $blocks ) || empty( $blocks ) ) {
		return $meta_values;
	}

	foreach ( $blocks as $block ) {
		$block_name = $block['blockName'] ?? '';

		// Verify this is an ACF block that should save to meta.
		if ( ! acf_block_uses_post_meta( array( 'name' => $block_name ) ) ) {
			continue;
		}

		// We need a block ID to retrieve the values from cache.
		$block_id = ! empty( $block['attrs']['id'] ) ? $block['attrs']['id'] : false;
		if ( ! $block_id ) {
			continue;
		}

		// Verify that we have values for this block.
		$store = acf_get_store( 'block-meta-values' );
		if ( ! $store->has( $block_id ) ) {
			continue;
		}

		// Get the values and remove from cache.
		$block_values = $store->get( $block_id );
		$store->remove( $block_id );

		$meta_values = array_merge( $meta_values, acf_filter_block_meta_values( $block_name, $block_values, $post_id ) );
	}

	return $meta_values;
}

/**
 * Restricts a post meta block's values to the fields of the field groups located on the block.
 *
 * Block meta values come from post content, which anyone who can edit the post controls, rather
 * than from a rendered form, so they are matched by location only. Values arrive keyed by field
 * key or, as loaded by acf_add_block_meta_values(), by field name with `_{name}` key references.
 * Names are mapped to the block's own fields so they can't resolve to a field with the same name
 * elsewhere. Values for seamless clone sub fields are nested under the clone's key, as the clone
 * field saves them (as in $_POST['acf']).
 *
 * @since 6.8.11
 *
 * @param string         $block_name The block type name.
 * @param mixed          $values     The block's values.
 * @param integer|string $post_id    The post being saved.
 * @return array The allowed values, keyed by top-level field key.
 */
function acf_filter_block_meta_values( $block_name, $values, $post_id ) {
	if ( ! is_array( $values ) ) {
		return array();
	}

	$fields_by_key  = array();
	$fields_by_name = array();
	foreach ( acf_get_block_fields( array( 'name' => $block_name ) ) as $field ) {
		$fields_by_key[ $field['key'] ] = $field;

		if ( ! empty( $field['name'] ) ) {
			$fields_by_name[ $field['name'] ] = $field;
		}
	}

	$keyed_values = array();
	foreach ( $values as $key => $value ) {
		$key   = (string) $key;
		$field = $fields_by_key[ $key ] ?? $fields_by_name[ $key ] ?? null;

		// A `_{name}` key reference for a named value, which is now keyed by field key.
		$is_reference = '_' === substr( $key, 0, 1 ) && isset( $fields_by_name[ substr( $key, 1 ) ] );

		if ( $field ) {
			_acf_set_block_meta_value( $keyed_values, $field, $value );
		} elseif ( ! $is_reference && ! isset( $keyed_values[ $key ] ) ) {
			// Other keys are passed on, to be dropped and logged.
			$keyed_values[ $key ] = $value;
		}
	}

	return acf_filter_save_values(
		$keyed_values,
		array(
			'context' => 'block_meta',
			'post_id' => $post_id,
			// There is no rendered form to sign (so no render IDs), so location matching is the only check.
			'screen'  => array( 'block' => $block_name ),
		)
	);
}

/**
 * Adds a block field's value to the values to save, under the field's top-level key.
 *
 * Seamless clone sub field values are nested under the clone's key, as the clone field saves them.
 *
 * @since 6.8.11
 * @access private
 *
 * @param array $keyed_values The values to save, keyed by top-level field key.
 * @param array $field        The field array.
 * @param mixed $value        The field's value.
 * @return void
 */
function _acf_set_block_meta_value( array &$keyed_values, $field, $value ) {
	$root_key = acf_get_field_root_key( $field );

	if ( $root_key === $field['key'] ) {
		$keyed_values[ $root_key ] = $value;
		return;
	}

	if ( $root_key === '' ) {
		return;
	}

	// A seamless clone of a seamless clone passes each level its own value, so build every level down to the field.
	$root_field = acf_get_field( $root_key );
	$path       = $root_field ? _acf_get_seamless_clone_path( $root_field, $field['key'] ) : array();
	$path       = $path ? $path : array( $field['key'] );
	$leaf_key   = array_pop( $path );

	if ( ! isset( $keyed_values[ $root_key ] ) || ! is_array( $keyed_values[ $root_key ] ) ) {
		$keyed_values[ $root_key ] = array();
	}

	$level = &$keyed_values[ $root_key ];

	foreach ( $path as $key ) {
		if ( ! isset( $level[ $key ] ) || ! is_array( $level[ $key ] ) ) {
			$level[ $key ] = array();
		}

		$level = &$level[ $key ];
	}

	$level[ $leaf_key ] = $value;
}

/**
 * Returns the sub field keys from a seamless clone down to one of its (possibly nested) sub fields.
 *
 * acf_get_fields() flattens seamless clones of seamless clones to their innermost fields; this finds the
 * intermediate clones between the outer clone and such a field.
 *
 * @since 6.8.11
 * @access private
 *
 * @param array  $clone_field The clone field.
 * @param string $key         The sub field's key.
 * @return array The keys from the clone's direct sub field to the field, or an empty array if not found.
 */
function _acf_get_seamless_clone_path( $clone_field, $key ) {
	foreach ( (array) ( $clone_field['sub_fields'] ?? array() ) as $sub_field ) {
		if ( ( $sub_field['key'] ?? '' ) === $key ) {
			return array( $key );
		}

		if ( 'clone' === ( $sub_field['type'] ?? '' ) && 'seamless' === ( $sub_field['display'] ?? '' ) ) {
			$path = _acf_get_seamless_clone_path( $sub_field, $key );

			if ( $path ) {
				return array_merge( array( $sub_field['key'] ), $path );
			}
		}
	}

	return array();
}

/**
 * Helper function that returns the HTML attributes required for toolbar inline editing as a string or array.
 *
 * @param array $fields Array {
 * Required. A list of the fields, each of which which will be displayed in the popup toolbar.
 *
 * Each field can be passed as:
 *
 * - A string (e.g. `'my_field_name'`)
 * - An associative array with specific keys:
 * @type string  $field_name  The name of the field to display in the toolbar.
 * @type string  $field_icon  An html tag, can be an svg, to be used as the toolbar icon. If not passed, the icon of the first field will be used.
 * @type string  $field_label A string to use as the label for the button in the toolbar.
 * @type boolean $use_expanded_editor Default is false, which opens the field in the popover. Set to true to open in the expanded editor.
 * @type string  $popover_min_width Enter the CSS width value to use for the popover. Default is "300px".
 * }
 *
 * @param array $args   Array {
 * Optional. An array of additional args which can control how the toolbar is displayed and used.
 *
 * @type string  $toolbar_icon  Optional. An html tag, can be an svg, to be used as the toolbar icon. If not passed, the icon of the first field will be used.
 * @type string  $toolbar_title Optional. A string to be used as the toolbar title. If not passed, the name of the first field will be used.
 * @type string  $uid           Optional. A unique identifier that isn't used by any other inline fields in this block. Pass if you have 2 elements that conflict.
 * @type boolean $return_array  Optional. If true, returns an array of attributes suitable for wp_get_attachment_image(). Default false.
 * }
 *
 * @return string|array When $args['return_array'] is false (default): Returns a string of escaped HTML attributes ready for output.
 *                      When $args['return_array'] is true: Returns an associative array of attribute names and escaped values.
 *                      When using the array return value with wp_get_attachment_image(), no element will be rendered if
 *                      the image field is empty. If users need an inline editing target for selecting an image, render a fallback element
 *                      with the attributes returned by this function.
 */
function acf_inline_toolbar_editing_attrs( $fields, $args = array() ) {

	$default_args = array(
		'toolbar_icon'  => null,
		'toolbar_title' => null,
		'uid'           => null,
		'return_array'  => false,
	);

	$args = wp_parse_args( $args, $default_args );

	// Helper for consistent early returns based on return format
	$empty_return = $args['return_array'] ? array() : '';

	if ( empty( $fields ) ) {
		return $empty_return;
	}

	$acf_block_version = acf_get_data( 'acf_current_block_version' );

	if ( ! $acf_block_version || $acf_block_version <= 2 ) {
		return $empty_return;
	}

	$render = acf_get_data( 'acf_doing_block_preview' );

	if ( ! $render ) {
		return $empty_return;
	}

	// Get the block id.
	$meta_instance = acf_get_instance( 'ACF_Local_Meta' );
	$block_id      = $meta_instance->post_id;

	if ( empty( $block_id ) || strpos( $block_id, 'block_' ) !== 0 ) {
		return $empty_return;
	}

	// Prefix the generated uid with the blockid.
	$generated_uid = $block_id;

	$fields_processed = array();

	/**
	 * Filters the field types that should open in the expanded editor by default.
	 *
	 * @since 6.7.0
	 *
	 * @param array $field_types An array of field type names.
	 * @return array
	 */
	$fields_to_open_in_expanded_editor = apply_filters(
		'acf/blocks/fields_to_open_in_expanded_editor',
		array(
			'repeater',
			'flexible_content',
		)
	);

	/**
	 * Filters the field types that require a wider popover for inline editing.
	 *
	 * @since 6.7.0
	 *
	 * @param array $field_types An array of field type names.
	 * @return array
	 */
	$fields_needing_wide_popover = apply_filters(
		'acf/blocks/fields_needing_wide_popover',
		array(
			'gallery',
			'relationship',
			'wysiwyg',
			'google_map',
		)
	);

	$popover_min_width_normal = '300px';
	$popover_min_width_wide   = '600px';

	foreach ( $fields as $field ) {
		if ( is_array( $field ) ) {
			$full_field_data = acf_get_field( $field['field_name'] );
			if ( $full_field_data ) {
				$use_expanded_editor_default = in_array( $full_field_data['type'], $fields_to_open_in_expanded_editor, true ) ? true : false;
				$popover_min_width_default   = in_array( $full_field_data['type'], $fields_needing_wide_popover, true ) ? $popover_min_width_wide : $popover_min_width_normal;

				$generated_uid     .= $field['field_name'];
				$fields_processed[] = array(
					'fieldName'         => $field['field_name'],
					// Base64 allows us to embed html in an attribute without causing issues with quotes, etc.
					'fieldIcon'         => ! empty( $field['field_icon'] ) ? base64_encode( $field['field_icon'] ) : null, // phpcs:ignore
					'fieldLabel'        => ! empty( $field['field_label'] ) ? $field['field_label'] : $full_field_data['label'],
					'useExpandedEditor' => ! empty( $field['use_expanded_editor'] ) ? $field['use_expanded_editor'] : $use_expanded_editor_default,
					'popoverMinWidth'   => ! empty( $field['popover_min_width'] ) ? $field['popover_min_width'] : $popover_min_width_default,
				);
			}
		} else {
			$full_field_data = acf_get_field( $field );

			if ( $full_field_data ) {
				$fields_processed[] = array(
					'fieldName'         => $field,
					'fieldIcon'         => null,
					'fieldLabel'        => $full_field_data['label'],
					'useExpandedEditor' => in_array( $full_field_data['type'], $fields_to_open_in_expanded_editor, true ) ? true : false,
					'popoverMinWidth'   => in_array( $full_field_data['type'], $fields_needing_wide_popover, true ) ? $popover_min_width_wide : $popover_min_width_normal,
				);
			}

			$generated_uid .= $field;
		}
	}

	if ( empty( $args['uid'] ) ) {
		$args['uid'] = $generated_uid;
	}

	// Build the attributes array.
	$attributes = array(
		'data-acf-inline-fields-uid' => $args['uid'],
		'data-acf-inline-fields'     => wp_json_encode( $fields_processed ),
		'role'                       => 'button',
		'tabindex'                   => '0',
	);

	if ( ! empty( $args['toolbar_icon'] ) ) {
		$attributes['data-acf-toolbar-icon'] = $args['toolbar_icon'];
	}

	if ( ! empty( $args['toolbar_title'] ) ) {
		$attributes['data-acf-toolbar-title'] = $args['toolbar_title'];
	}

	// Return as array if requested.
	if ( $args['return_array'] ) {
		return array_map( 'esc_attr', $attributes );
	}

	// Build and return as string (default behavior).
	$output = '';
	foreach ( $attributes as $key => $value ) {
		$output .= $key . '="' . esc_attr( $value ) . '" ';
	}
	return rtrim( $output );
}

/**
 * Helper function that returns the HTML attributes required for inline text editing as a string, escaped and ready for output.
 *
 * @param string $field_name A string which is the name of the field to update when the user types into the HTML element.
 *
 * @param array  $args       Array {
 * Optional. An array of additional args which can control how the popover identifier is displayed.
 *
 * @type string $toolbar_icon  Optional. An html tag, can be an svg, to be used as the toolbar icon. If not passed, the icon of the first field will be used.
 * @type string $toolbar_title Optional. A string to be used as the toolbar title. If not passed, the name of the first field will be used.
 * @type string $placeholder   Optional. Optional. A string which will be used as the placeholder in the typable text area.
 * }
 *
 * @return string A string containing the attributes.
 */
function acf_inline_text_editing_attrs( $field_name, $args = array() ): string {

	if ( empty( $field_name ) ) {
		return '';
	}

	$acf_block_version = acf_get_data( 'acf_current_block_version' );

	if ( ! $acf_block_version || $acf_block_version <= 2 ) {
		return '';
	}

	$default_args = array(
		'toolbar_icon'  => null,
		'toolbar_title' => null,
		'placeholder'   => null,
	);

	$args = wp_parse_args( $args, $default_args );

	$render = acf_get_data( 'acf_doing_block_preview' );

	if ( ! $render ) {
		return '';
	}

	if ( ! empty( $args['toolbar_icon'] ) ) {
		$args['toolbar_icon'] = 'data-acf-toolbar-icon="' . esc_attr( $args['toolbar_icon'] ) . '" ';
	}

	if ( ! empty( $args['toolbar_title'] ) ) {
		$args['toolbar_title'] = 'data-acf-toolbar-title="' . esc_attr( $args['toolbar_title'] ) . '" ';
	}

	if ( ! $args['placeholder'] ) {
		$args['placeholder'] = __( 'Type to edit...', 'acf' );
	}

	return 'data-acf-inline-contenteditable="1" data-acf-inline-contenteditable-field-slug="' . esc_attr( $field_name ) . '" data-acf-placeholder="' . esc_attr( $args['placeholder'] ) . '" ' . $args['toolbar_icon'] . $args['toolbar_title'];
}

/**
 * This function prepares a fields array for being localized and used on the frontend as block toolbar fields.
 *
 * @param array $fields Array {
 * Required. A list of the fields, each of which which will be displayed in the popup toolbar.
 *
 * Each field can be passed as:
 *
 * - A string (e.g. `'my_field_name'`)
 * - An associative array with specific keys:
 * @type string $field_name  The name of the field to display in the toolbar.
 * @type string $field_icon  An html tag, can be an svg, to be used as the toolbar icon. If not passed, the icon of the first field will be used.
 * @type string $field_label A string to use as the label for the button in the toolbar.
 * }
 *
 * @return array The array of fields, prepared for JS localization.
 */
function acf_process_block_toolbar_fields( $fields ) {
	$fields_processed = array();

	foreach ( $fields as $index => $field ) {
		if ( is_array( $field ) ) {
			$fields_processed[] = array(
				'fieldName'  => ! empty( $field['field_name'] ) ? $field['field_name'] : $index,
				// Base64 allows us to embed html in an attribute without causing issues with quotes, etc.
				'fieldIcon'  => ! empty( $field['field_icon'] ) ? base64_encode( $field['field_icon'] ) : null, // phpcs:ignore
				'fieldLabel' => ! empty( $field['field_label'] ) ? $field['field_label'] : null,
			);
		} else {
			$fields_processed[] = $field;
		}
	}

	return $fields_processed;
}

/**
 * Helper function for block render templates to check if an acf field has a value.
 * This is relevant when autoInlineEditing is enabled for a block, because empty fields
 * will have acf_auto_inline_editing_field_name_ + field_name as their value if they are empty.
 *
 * @param  string $field_name True if the field is empty, false if it has a value.
 * @return boolean True if the field is empty, false if it has a value.
 */
function acf_inline_editing_field_is_empty( $field_name ) {
	$field_value = get_field( $field_name );

	if ( empty( $field_value ) || $field_value === 'acf_auto_inline_editing_field_name_' . $field_name ) {
		return true;
	}

	return false;
}

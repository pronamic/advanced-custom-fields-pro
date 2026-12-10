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
	exit; // Exit if accessed directly.
}

if ( ! class_exists( 'ACF_Form_Gutenberg' ) ) :

	class ACF_Form_Gutenberg {

		/**
		 * __construct
		 *
		 * Setup for class functionality.
		 *
		 * @date    13/12/18
		 * @since   5.8.0
		 *
		 * @param   void
		 * @return  void
		 */
		function __construct() {

			// Add actions.
			add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue_block_editor_assets' ) );

			// Ignore validation during the block editor meta-box-loader request.
			add_action( 'acf/validate_save_post', array( $this, 'acf_validate_save_post' ), 999 );
		}

		/**
		 * enqueue_block_editor_assets
		 *
		 * Allows a safe way to customize Guten-only functionality.
		 *
		 * @date    14/12/18
		 * @since   5.8.0
		 *
		 * @param   void
		 * @return  void
		 */
		function enqueue_block_editor_assets() {

			// Remove edit_form_after_title.
			add_action( 'add_meta_boxes', array( $this, 'add_meta_boxes' ), 20, 0 );

			// Call edit_form_after_title manually.
			add_action( 'block_editor_meta_box_hidden_fields', array( $this, 'block_editor_meta_box_hidden_fields' ) );

			// Customize editor metaboxes.
			add_filter( 'filter_block_editor_meta_boxes', array( $this, 'filter_block_editor_meta_boxes' ) );

			// Trigger ACF enqueue scripts as the site editor doesn't trigger this from form-post.php
			acf_enqueue_scripts(
				array(
					'uploader' => true,
				)
			);
		}

		/**
		 * add_meta_boxes
		 *
		 * Modify screen for Gutenberg.
		 *
		 * @date    13/12/18
		 * @since   5.8.0
		 *
		 * @param   void
		 * @return  void
		 */
		function add_meta_boxes() {

			// Remove 'edit_form_after_title' action.
			remove_action( 'edit_form_after_title', array( acf_get_instance( 'ACF_Form_Post' ), 'edit_form_after_title' ) );
		}

		/**
		 * block_editor_meta_box_hidden_fields
		 *
		 * Modify screen for Gutenberg.
		 *
		 * @date    13/12/18
		 * @since   5.8.0
		 *
		 * @param   void
		 * @return  void
		 */
		function block_editor_meta_box_hidden_fields() {

			// Manually call 'edit_form_after_title' function.
			acf_get_instance( 'ACF_Form_Post' )->edit_form_after_title();
		}

		/**
		 * filter_block_editor_meta_boxes
		 *
		 * description
		 *
		 * @date    5/4/19
		 * @since   5.7.14
		 *
		 * @param   type $var Description. Default.
		 * @return  type Description.
		 */
		function filter_block_editor_meta_boxes( $wp_meta_boxes ) {

			// Globals
			global $current_screen;

			// Move 'acf_after_title' metaboxes into 'normal' location.
			if ( isset( $wp_meta_boxes[ $current_screen->id ]['acf_after_title'] ) ) {

				// Extract locations.
				$locations = $wp_meta_boxes[ $current_screen->id ];

				// Ensure normal location exists.
				if ( ! isset( $locations['normal'] ) ) {
					$locations['normal'] = array();
				}
				if ( ! isset( $locations['normal']['high'] ) ) {
					$locations['normal']['high'] = array();
				}

				// Append metaboxes.
				foreach ( $locations['acf_after_title'] as $priority => $meta_boxes ) {
					$locations['normal']['high'] = array_merge( $meta_boxes, $locations['normal']['high'] );
				}

				// Update original data.
				$wp_meta_boxes[ $current_screen->id ] = $locations;
				unset( $wp_meta_boxes[ $current_screen->id ]['acf_after_title'] );

				// Avoid conflicts with saved metabox order.
				add_filter( 'get_user_option_meta-box-order_' . $current_screen->id, array( $this, 'modify_user_option_meta_box_order' ) );
			}

			// Return
			return $wp_meta_boxes;
		}

		/**
		 * modify_user_option_meta_box_order
		 *
		 * Filters the `meta-box-order_{$post_type}` value by prepending "acf_after_title" data to "normal".
		 * Fixes a bug where metaboxes with position "acf_after_title" do not appear in the block editor.
		 *
		 * @date    11/7/19
		 * @since   5.8.2
		 *
		 * @param   array $stored_meta_box_order User's existing meta box order.
		 * @return  array Modified array with meta boxes moved around.
		 */
		function modify_user_option_meta_box_order( $locations ) {
			if ( ! empty( $locations['acf_after_title'] ) ) {
				if ( ! empty( $locations['normal'] ) ) {
					$locations['normal'] = $locations['acf_after_title'] . ',' . $locations['normal'];
				} else {
					$locations['normal'] = $locations['acf_after_title'];
				}
				unset( $locations['acf_after_title'] );
			}
			return $locations;
		}

		/**
		 * acf_validate_save_post
		 *
		 * Ignore errors during the Gutenberg "save metaboxes" request.
		 * Allows data to save and prevent UX issues.
		 *
		 * When the block editor saves a post with classic metaboxes, it submits the
		 * metabox forms in a separate POST to `post.php?post=X&action=edit&meta-box-loader=1&meta-box-loader-nonce=N`.
		 * ACF has already validated the fields via AJAX before the block editor sends
		 * that request, so the errors can be cleared here.
		 *
		 * This callback runs wherever `acf/validate_save_post` fires (front-end forms,
		 * user, term, comment, options page and AJAX validation), so the `meta-box-loader`
		 * query arg alone must not clear errors, or anyone could skip validation by
		 * adding it to a URL. Errors are only cleared for an admin `post.php` request
		 * that carries a valid `meta-box-loader` nonce (created by WordPress core for
		 * the block editor) from a user who can edit the post being saved.
		 *
		 * @date    16/12/18
		 * @since   5.8.0
		 * @since   6.8.13 Requires an admin post.php request, a valid meta-box-loader nonce and permission to edit the post.
		 *
		 * @param   void
		 * @return  void
		 */
		function acf_validate_save_post() {
			// phpcs:disable WordPress.Security.NonceVerification -- The meta-box-loader nonce is verified below.
			if ( ! is_admin() || ! isset( $GLOBALS['pagenow'] ) || 'post.php' !== $GLOBALS['pagenow'] ) {
				return;
			}

			// Check if current request came from Gutenberg.
			if ( ! isset( $_GET['meta-box-loader'] ) ) {
				return;
			}

			$nonce = isset( $_GET['meta-box-loader-nonce'] ) ? sanitize_text_field( wp_unslash( $_GET['meta-box-loader-nonce'] ) ) : '';
			if ( ! wp_verify_nonce( $nonce, 'meta-box-loader' ) ) {
				return;
			}

			// The block editor sends post_ID in the metabox form body and post in the URL.
			$post_id = 0;
			if ( isset( $_POST['post_ID'] ) ) {
				$post_id = absint( $_POST['post_ID'] );
			} elseif ( isset( $_GET['post'] ) ) {
				$post_id = absint( $_GET['post'] );
			}
			// phpcs:enable WordPress.Security.NonceVerification

			if ( ! $post_id || ! acf_current_user_can_edit_post( $post_id ) ) {
				return;
			}

			acf_reset_validation_errors();
		}
	}

	acf_new_instance( 'ACF_Form_Gutenberg' );
endif;

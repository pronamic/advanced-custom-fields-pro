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

if ( ! class_exists( 'ACF_Ajax_Query' ) ) :

	class ACF_Ajax_Query extends ACF_Ajax {

		/** @var boolean Prevents access for non-logged in users. */
		var $public = true;

		/** @var integer The page of results to return. */
		var $page = 1;

		/** @var integer The number of results per page. */
		var $per_page = 20;

		/** @var boolean Signifies whether or not this AJAX query has more pages to load. */
		var $more = false;

		/** @var string The searched term. */
		var $search = '';

		/** @var boolean Signifies whether the current query is a search. */
		var $is_search = false;

		/** @var (int|string) The post_id being edited. */
		var $post_id = 0;

		/** @var array The ACF field related to this query. */
		var $field = false;

		/**
		 * get_response
		 *
		 * Returns the response data to sent back.
		 *
		 * @date    31/7/18
		 * @since   5.7.2
		 *
		 * @param   array $request The request args.
		 * @return  (array|WP_Error) The response data or WP_Error.
		 */
		function get_response( $request ) {

			// Init request.
			$this->init_request( $request );

			// Get query args.
			$args = $this->get_args( $request );

			// Get query results.
			$results = $this->get_results( $args );
			if ( is_wp_error( $results ) ) {
				return $results;
			}

			// Return response.
			return array(
				'results' => $results,
				'more'    => $this->more,
			);
		}

		/**
		 * init_request
		 *
		 * Called at the beginning of a request to setup properties.
		 *
		 * @date    23/5/19
		 * @since   5.8.1
		 *
		 * @param   array $request The request args.
		 * @return  void
		 */
		function init_request( $request ) {

			// Get field for this query.
			if ( isset( $request['field_key'] ) ) {
				$this->field = acf_get_field( $request['field_key'] );
			}

			// Update query properties.
			if ( isset( $request['page'] ) ) {
				$this->page = max( 1, intval( $request['page'] ) );
			}
			if ( isset( $request['per_page'] ) ) {
				// Check the raw value first, as intval() would turn "100junk" into 100 and an array into 1.
				$per_page = is_numeric( $request['per_page'] ) ? intval( $request['per_page'] ) : 0;

				// Ignore invalid values (non-numeric, 0 or negative) and keep the default.
				if ( $per_page >= 1 ) {
					/**
					 * Filters the maximum number of results per page that a request may ask for.
					 *
					 * Only the `per_page` value supplied in the request is limited. Values set
					 * server-side, for example via the `acf/ajax/query_users/args` filter, are not.
					 *
					 * The returned value is raised to at least 1, so 0 or -1 can't be used to remove
					 * the limit. To allow larger result sets, use the `acf/ajax/query_users/args` filter.
					 *
					 * @since 6.8.13
					 *
					 * @param integer        $max   The maximum number of results per page. Default 100. Minimum 1.
					 * @param ACF_Ajax_Query $query The query object.
					 */
					$max = max( 1, (int) apply_filters( 'acf/ajax/query/per_page_max', 100, $this ) );

					$this->per_page = min( $per_page, $max );
				}
			}
			if ( isset( $request['search'] ) && acf_not_empty( $request['search'] ) ) {
				$this->search    = sanitize_text_field( $request['search'] );
				$this->is_search = true;
			}

			if ( isset( $request['s'] ) && acf_not_empty( $request['s'] ) ) {
				$this->search    = sanitize_text_field( $request['s'] );
				$this->is_search = true;
			}

			if ( isset( $request['post_id'] ) ) {
				$this->post_id = $request['post_id'];
			}
		}

		/**
		 * Returns an array of args for this query.
		 *
		 * @since 5.7.2
		 *
		 * @param array $request The request args.
		 * @return array
		 */
		public function get_args( $request ) {
			/**
			 * We return an empty array here as subclasses should implement
			 * their own allow list of parameters for security.
			 */
			return array();
		}

		/**
		 * get_results
		 *
		 * Returns an array of results for the given args.
		 *
		 * @date    31/7/18
		 * @since   5.7.2
		 *
		 * @param   array $args The query args.
		 * @return  array
		 */
		function get_results( $args ) {
			return array();
		}

		/**
		 * get_result
		 *
		 * Returns a single result for the given item object.
		 *
		 * @date    31/7/18
		 * @since   5.7.2
		 *
		 * @param   mixed $item A single item from the queried results.
		 * @return  array An array containing "id" and "text".
		 */
		function get_result( $item ) {
			return false;
		}
	}

endif; // class_exists check

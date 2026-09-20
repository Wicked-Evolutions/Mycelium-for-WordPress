<?php
/**
 * Knowledge Layer — Documents REST Controller.
 *
 * Thin REST layer over Document, Revision, Tag, and Taggable models.
 * Namespace: abilities-kl/v1/documents
 *
 * Copyright (C) 2026 Influencentricity | Wicked Evolutions
 * License: GPL-2.0-or-later
 *
 * @package WickedEvolutions\AbilitiesForAI\Knowledge\REST
 */

namespace WickedEvolutions\AbilitiesForAI\Knowledge\REST;

use WickedEvolutions\AbilitiesForAI\Knowledge\Document;
use WickedEvolutions\AbilitiesForAI\Knowledge\ExpectedVersion;
use WickedEvolutions\AbilitiesForAI\Knowledge\MarkdownToBlocks;
use WickedEvolutions\AbilitiesForAI\Knowledge\Revision;
use WickedEvolutions\AbilitiesForAI\Knowledge\Session;
use WickedEvolutions\AbilitiesForAI\Knowledge\Observation;
use WickedEvolutions\AbilitiesForAI\Knowledge\Tag;
use WickedEvolutions\AbilitiesForAI\Knowledge\Taggable;

defined( 'ABSPATH' ) || exit;

class DocumentsController extends \WP_REST_Controller {

	protected $namespace = 'abilities-kl/v1';
	protected $rest_base = 'documents';

	public function register_routes() {
		// GET /documents
		register_rest_route( $this->namespace, '/' . $this->rest_base, array(
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_items' ),
				'permission_callback' => array( $this, 'admin_check' ),
				'args'                => $this->get_collection_params(),
			),
			// POST /documents
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'create_item' ),
				'permission_callback' => array( $this, 'admin_check' ),
			),
		) );

		// GET|PUT|DELETE /documents/{id}
		register_rest_route( $this->namespace, '/' . $this->rest_base . '/(?P<id>[\d]+)', array(
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_item' ),
				'permission_callback' => array( $this, 'item_permissions_check' ),
				'args'                => $this->get_history_params(),
			),
			array(
				'methods'             => \WP_REST_Server::EDITABLE,
				'callback'            => array( $this, 'update_item' ),
				'permission_callback' => array( $this, 'item_permissions_check' ),
			),
			array(
				'methods'             => \WP_REST_Server::DELETABLE,
				'callback'            => array( $this, 'delete_item' ),
				'permission_callback' => array( $this, 'item_permissions_check' ),
			),
		) );

		// POST /documents/{id}/fork
		register_rest_route( $this->namespace, '/' . $this->rest_base . '/(?P<id>[\d]+)/fork', array(
			'methods'             => \WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'fork_item' ),
			'permission_callback' => array( $this, 'item_permissions_check' ),
		) );

		// GET /documents/{id}/revisions
		register_rest_route( $this->namespace, '/' . $this->rest_base . '/(?P<id>[\d]+)/revisions', array(
			'methods'             => \WP_REST_Server::READABLE,
			'callback'            => array( $this, 'get_revisions' ),
			'permission_callback' => array( $this, 'item_permissions_check' ),
		) );

		// POST /documents/{id}/restore/{version}
		register_rest_route( $this->namespace, '/' . $this->rest_base . '/(?P<id>[\d]+)/restore/(?P<version>[\d]+)', array(
			'methods'             => \WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'restore_version' ),
			'permission_callback' => array( $this, 'item_permissions_check' ),
		) );

		// POST /documents/bulk-action
		register_rest_route( $this->namespace, '/' . $this->rest_base . '/bulk-action', array(
			'methods'             => \WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'bulk_action' ),
			'permission_callback' => array( $this, 'admin_check' ),
		) );

		// POST|PUT /documents/{id}/publish
		$publish_args = array(
			'expected_version' => array(
				'required'    => true,
				'type'        => 'integer',
				'minimum'     => 1,
				'description' => 'Version loaded by the caller. Publication fails if the document has changed.',
			),
		);
		register_rest_route( $this->namespace, '/' . $this->rest_base . '/(?P<id>[\d]+)/publish', array(
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'publish_item' ),
				'permission_callback' => array( $this, 'publish_check' ),
				'args'                => $publish_args,
			),
			array(
				'methods'             => \WP_REST_Server::EDITABLE,
				'callback'            => array( $this, 'publish_item' ),
				'permission_callback' => array( $this, 'publish_check' ),
				'args'                => $publish_args,
			),
		) );
	}

	/**
	 * Permission callback — manage_options required.
	 */
	public function admin_check() {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Permission callback for routes that expose a specific document.
	 *
	 * Check the Knowledge Layer capability before resolving the ID so users who
	 * can edit ordinary WordPress content cannot use this API to enumerate
	 * protected Knowledge documents.
	 *
	 * @param \WP_REST_Request $request REST request.
	 * @return true|\WP_Error
	 */
	public function item_permissions_check( $request ) {
		if ( ! $this->admin_check() ) {
			return new \WP_Error(
				'rest_forbidden',
				__( 'You do not have permission to access Knowledge documents.', 'abilities-for-ai' ),
				array( 'status' => 403 )
			);
		}

		return true;
	}

	/**
	 * Permission callback for publishing a Knowledge document as a post.
	 *
	 * @param \WP_REST_Request|null $request REST request when called by a route.
	 * @return bool|\WP_Error
	 */
	public function publish_check( $request = null ) {
		if ( ! $this->admin_check() || ! current_user_can( 'publish_posts' ) ) {
			return false;
		}

		return null === $request ? true : $this->item_permissions_check( $request );
	}

	/**
	 * GET /documents — paginated list with filters.
	 */
	public function get_items( $request ) {
		$args = array(
			'per_page' => $request->get_param( 'per_page' ) ?? 20,
			'page'     => $request->get_param( 'page' ) ?? 1,
			'order_by' => $request->get_param( 'order_by' ) ?? 'updated_at',
			'order'    => $request->get_param( 'order' ) ?? 'desc',
		);

		if ( $request->get_param( 'doc_type' ) ) {
			$args['doc_type'] = $request->get_param( 'doc_type' );
		}
		if ( $request->get_param( 'status' ) ) {
			$args['status'] = $request->get_param( 'status' );
		}
		if ( $request->get_param( 'search' ) ) {
			$args['search'] = $request->get_param( 'search' );
		}

		// Tag filter pushed into Document::list_documents so LIMIT/OFFSET applies
		// to the filtered set (was previously a post-pagination filter, which
		// dropped tagged docs on later pages and returned a page-local total).
		$tag_filter = $request->get_param( 'tags' );
		if ( ! empty( $tag_filter ) ) {
			$args['tag_ids'] = array_filter( array_map( 'intval', explode( ',', $tag_filter ) ) );
		}

		$result = Document::list_documents( $args );

		// Enrich items with tags.
		foreach ( $result['items'] as &$item ) {
			$item->tags = Taggable::getFor( (int) $item->id, 'document' );
			if ( is_wp_error( $item->tags ) ) {
				return $item->tags;
			}
		}

		$response = rest_ensure_response( $result['items'] );
		$response->header( 'X-WP-Total', $result['total'] );
		$response->header( 'X-WP-TotalPages', ceil( $result['total'] / max( 1, $result['per_page'] ) ) );

		return $response;
	}

	/**
	 * GET /documents/{id} — single document with tags and revision count.
	 */
	public function get_item( $request ) {
		$id  = (int) $request->get_param( 'id' );
		$doc = Document::find( $id );

		if ( ! $doc ) {
			return new \WP_Error( 'not_found', 'Document not found.', array( 'status' => 404 ) );
		}

		$data = (array) $doc;
		$data['tags'] = Taggable::getFor( $id, 'document' );
		if ( is_wp_error( $data['tags'] ) ) {
			return $data['tags'];
		}

		$revisions = Revision::list_for_document( $id, 1, 1 );
		$data['revision_count'] = $revisions['total'];
		$sessions_page          = max( 1, (int) ( $request->get_param( 'sessions_page' ) ?? 1 ) );
		$sessions_per_page      = min( 300, max( 1, (int) ( $request->get_param( 'sessions_per_page' ) ?? 100 ) ) );
		$observations_page      = max( 1, (int) ( $request->get_param( 'observations_page' ) ?? 1 ) );
		$observations_per_page  = min( 300, max( 1, (int) ( $request->get_param( 'observations_per_page' ) ?? 100 ) ) );

		$sessions = Session::list_sessions(
			array(
				'document_id' => $id,
				'status'      => 'all',
				'page'        => $sessions_page,
				'per_page'    => $sessions_per_page,
			)
		);
		$data['sessions'] = $sessions['items'];

		$session_ids = array_values(
			array_filter(
				array_map(
					static function ( $session ) {
						return $session->session_id ?? '';
					},
					$sessions['items']
				)
			)
		);
		$data['observations'] = array();
		$observations         = array(
			'items'    => array(),
			'total'    => 0,
			'page'     => $observations_page,
			'per_page' => $observations_per_page,
		);
		if ( ! empty( $session_ids ) ) {
			$observations        = Observation::list_observations(
				array(
					'session_ids' => $session_ids,
					'status'      => 'all',
					'page'        => $observations_page,
					'per_page'    => $observations_per_page,
				)
			);
			$data['observations'] = $observations['items'];
		}

		$data['history'] = array(
			'sessions'     => $this->page_metadata( $sessions ),
			'observations' => array_merge(
				$this->page_metadata( $observations ),
				array(
					'session_scope_truncated' => $sessions['total'] > count( $sessions['items'] ),
				)
			),
		);

		return rest_ensure_response( $data );
	}

	/**
	 * POST /documents — create.
	 */
	public function create_item( $request ) {
		global $wpdb;

		$body     = $request->get_json_params();
		$has_tags = ! empty( $body['tag_ids'] );
		if ( $has_tags && false === $wpdb->query( 'START TRANSACTION' ) ) {
			return $this->document_transaction_error( 'document_transaction_failed', 'Could not start the document creation transaction.', 'begin', 'not_started' );
		}

		$result = Document::create( $body, ! $has_tags );

		if ( is_wp_error( $result ) ) {
			if ( $has_tags ) {
				return $this->rollback_document_transaction( $result, 'creation' );
			}
			return $result;
		}

		$data = (array) $result;
		$data['tags'] = array();

		// Auto-assign tags if provided.
		if ( $has_tags ) {
			$assigned = Taggable::assign( array_map( 'intval', $body['tag_ids'] ), $result->id, 'document', false );
			if ( is_wp_error( $assigned ) ) {
				return $this->rollback_document_transaction( $assigned, 'creation', (int) $result->id );
			}
			$data['tags'] = Taggable::getFor( $result->id, 'document' );
			if ( is_wp_error( $data['tags'] ) ) {
				return $this->rollback_document_transaction( $data['tags'], 'creation', (int) $result->id );
			}
			$committed = $this->commit_document_transaction( 'creation', (int) $result->id );
			if ( is_wp_error( $committed ) ) {
				return $committed;
			}
		}

		return new \WP_REST_Response( $data, 201 );
	}

	/**
	 * PUT /documents/{id} — update.
	 */
	public function update_item( $request ) {
		global $wpdb;

		$id   = (int) $request->get_param( 'id' );
		$body = $request->get_json_params();
		$expected_version = ExpectedVersion::from_input( $body );
		if ( is_wp_error( $expected_version ) ) {
			return $expected_version;
		}
		unset( $body['expected_version'] );

		$has_tags = array_key_exists( 'tag_ids', $body );
		if ( $has_tags && false === $wpdb->query( 'START TRANSACTION' ) ) {
			return $this->document_transaction_error( 'document_transaction_failed', 'Could not start the document update transaction.', 'begin', 'not_started', $id );
		}

		$result = Document::update( $id, $body, false, $expected_version );
		if ( is_wp_error( $result ) ) {
			if ( $has_tags ) {
				return $this->rollback_document_transaction( $result, 'update', $id );
			}
			return $this->with_document_error_status( $result );
		}

		// Sync tags if provided.
		if ( $has_tags ) {
			$tag_result = Taggable::sync( array_map( 'intval', $body['tag_ids'] ), $id, 'document', false );
			if ( is_wp_error( $tag_result ) ) {
				return $this->rollback_document_transaction( $tag_result, 'update', $id );
			}
		}

		$data = (array) $result;
		$data['tags'] = Taggable::getFor( $id, 'document' );
		if ( is_wp_error( $data['tags'] ) ) {
			if ( $has_tags ) {
				return $this->rollback_document_transaction( $data['tags'], 'update', $id );
			}
			return $data['tags'];
		}
		if ( $has_tags ) {
			$committed = $this->commit_document_transaction( 'update', $id );
			if ( is_wp_error( $committed ) ) {
				return $committed;
			}
		}

		return rest_ensure_response( $data );
	}

	/**
	 * DELETE /documents/{id} — soft delete (archive).
	 */
	public function delete_item( $request ) {
		$id   = (int) $request->get_param( 'id' );
		$body = $request->get_json_params();
		$expected_version = ExpectedVersion::from_input( $body );
		if ( is_wp_error( $expected_version ) ) {
			return $expected_version;
		}
		$result = Document::archive( $id, $expected_version );

		if ( is_wp_error( $result ) ) {
			return $this->with_document_error_status( $result );
		}

		return rest_ensure_response( array( 'id' => $id, 'status' => 'archived' ) );
	}

	/**
	 * POST /documents/{id}/fork — fork a locked document.
	 */
	public function fork_item( $request ) {
		$id   = (int) $request->get_param( 'id' );
		$body = $request->get_json_params();

		$result = Document::fork( $id, $body ?: array() );
		if ( is_wp_error( $result ) ) {
			return $this->with_document_error_status( $result );
		}

		return new \WP_REST_Response( (array) $result, 201 );
	}

	/**
	 * GET /documents/{id}/revisions — revision list.
	 */
	public function get_revisions( $request ) {
		$id       = (int) $request->get_param( 'id' );
		$per_page = min( 300, max( 1, (int) ( $request->get_param( 'per_page' ) ?? 20 ) ) );
		$page     = (int) ( $request->get_param( 'page' ) ?? 1 );

		$doc = Document::find( $id );
		if ( ! $doc ) {
			return new \WP_Error( 'not_found', 'Document not found.', array( 'status' => 404 ) );
		}

		$result = Revision::list_for_document( $id, $per_page, $page );
		foreach ( $result['items'] as $revision ) {
			$revision->is_current = (int) $revision->version === (int) $doc->version;
		}

		$response = rest_ensure_response( $result['items'] );
		$response->header( 'X-WP-Total', $result['total'] );
		$response->header( 'X-WP-TotalPages', ceil( $result['total'] / max( 1, $per_page ) ) );

		return $response;
	}

	/**
	 * POST /documents/{id}/restore/{version} — restore to version.
	 */
	public function restore_version( $request ) {
		$id      = (int) $request->get_param( 'id' );
		$version = (int) $request->get_param( 'version' );
		$body    = $request->get_json_params();
		$expected_version = ExpectedVersion::from_input( $body );
		if ( is_wp_error( $expected_version ) ) {
			return $expected_version;
		}
		if ( ! Document::find( $id ) ) {
			return new \WP_Error( 'not_found', 'Document not found.', array( 'status' => 404 ) );
		}

		$result = Revision::restore( $id, $version, $expected_version );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$data = (array) $result;
		$data['tags'] = Taggable::getFor( $id, 'document' );
		if ( is_wp_error( $data['tags'] ) ) {
			return $data['tags'];
		}

		return rest_ensure_response( $data );
	}

	/**
	 * POST /documents/bulk-action — bulk tag, archive, status change.
	 *
	 * Body: { action: "tag"|"archive"|"status", ids: [1,2,3], versions: {1: 4, 2: 7, 3: 2}, tag_ids?: [1,2], status?: "draft" }
	 */
	public function bulk_action( $request ) {
		$body     = $request->get_json_params();
		$action   = $body['action'] ?? '';
		$ids      = array_map( 'intval', $body['ids'] ?? array() );
		$versions = is_array( $body['versions'] ?? null ) ? $body['versions'] : array();

		if ( empty( $ids ) ) {
			return new \WP_Error( 'missing_ids', 'No document IDs provided.', array( 'status' => 400 ) );
		}

		$results = array( 'processed' => 0, 'errors' => array() );

		switch ( $action ) {
			case 'tag':
				$tag_ids = array_map( 'intval', $body['tag_ids'] ?? array() );
				if ( empty( $tag_ids ) ) {
					return new \WP_Error( 'missing_tag_ids', 'No tag IDs provided for bulk tag action.', array( 'status' => 400 ) );
				}
				$version_error = $this->validate_bulk_versions( $ids, $versions );
				if ( is_wp_error( $version_error ) ) {
					return $version_error;
				}
				foreach ( $ids as $id ) {
					$r = $this->bulk_tag_document( $id, $tag_ids, (int) $versions[ $id ] );
					if ( is_wp_error( $r ) ) {
						$results['errors'][] = $this->bulk_error( $id, $r );
					} else {
						$results['processed']++;
					}
				}
				break;

			case 'archive':
				$version_error = $this->validate_bulk_versions( $ids, $versions );
				if ( is_wp_error( $version_error ) ) {
					return $version_error;
				}
				foreach ( $ids as $id ) {
					$r = Document::archive( $id, (int) $versions[ $id ] );
					if ( is_wp_error( $r ) ) {
						$results['errors'][] = $this->bulk_error( $id, $r );
					} else {
						$results['processed']++;
					}
				}
				break;

			case 'status':
				$status = $body['status'] ?? '';
				if ( empty( $status ) ) {
					return new \WP_Error( 'missing_status', 'No status provided for bulk status action.', array( 'status' => 400 ) );
				}
				$version_error = $this->validate_bulk_versions( $ids, $versions );
				if ( is_wp_error( $version_error ) ) {
					return $version_error;
				}
				foreach ( $ids as $id ) {
					$r = Document::update( $id, array( 'status' => $status ), false, (int) $versions[ $id ] );
					if ( is_wp_error( $r ) ) {
						$results['errors'][] = $this->bulk_error( $id, $r );
					} else {
						$results['processed']++;
					}
				}
				break;

			default:
				return new \WP_Error( 'invalid_action', "Unknown action: {$action}", array( 'status' => 400 ) );
		}

		return rest_ensure_response( $results );
	}

	/**
	 * POST|PUT /documents/{id}/publish — publish as WordPress post.
	 *
	 * POST creates a new post. PUT updates existing (if wp_post_id set).
	 * Converts markdown to Gutenberg blocks, maps categories and tags.
	 */
	public function publish_item( $request ) {
		global $wpdb;

		$id               = (int) $request->get_param( 'id' );
		$body             = $request->get_json_params();
		$expected_version = ExpectedVersion::from_input( $body );
		if ( is_wp_error( $expected_version ) ) {
			return $expected_version;
		}
		$lock_name  = 'mycelium_knowledge_publish_' . $id;
		$lock_query = $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock_name, 0 );
		if ( 1 !== (int) $wpdb->get_var( $lock_query ) ) {
			return new \WP_Error(
				'publication_in_progress',
				__( 'This document is already being published. Retry after the current request finishes.', 'abilities-for-ai' ),
				array( 'status' => 409 )
			);
		}

		try {
			// Re-read after admission so the create/update decision is made from the
			// state committed by any previous publisher.
			$doc = Document::find( $id );

			if ( ! $doc ) {
				return new \WP_Error( 'not_found', 'Document not found.', array( 'status' => 404 ) );
			}
			if ( $expected_version !== (int) $doc->version ) {
				return $this->publication_version_conflict( $expected_version, $doc );
			}

			// Convert markdown content to Gutenberg blocks.
			$block_content = MarkdownToBlocks::convert( $doc->content );

			// Determine post status.
			$post_status = $body['post_status'] ?? 'draft';
			if ( ! in_array( $post_status, array( 'draft', 'publish', 'private' ), true ) ) {
				$post_status = 'draft';
			}

			// Build post data.
			$post_data = array(
				'post_title'   => $body['post_title'] ?? $doc->title,
				'post_content' => $block_content,
				'post_excerpt' => $body['post_excerpt'] ?? $doc->excerpt,
				'post_name'    => $doc->slug,
				'post_status'  => $post_status,
				'post_type'    => 'post',
			);

			// Category: use provided or auto-map from doc_type.
			$category_ids = array();
			if ( ! empty( $body['post_category'] ) ) {
				$category_ids = array_map( 'intval', (array) $body['post_category'] );
			} else {
				$auto_cat = $this->get_category_for_type( $doc->doc_type );
				if ( $auto_cat ) {
					$category_ids = array( $auto_cat );
				}
			}
			if ( ! empty( $category_ids ) ) {
				$post_data['post_category'] = $category_ids;
			}

			// Resolve tags before writing the post. A Knowledge tag read failure must
			// not turn into an unreported partial publication.
			$wp_tags = array();
			if ( array_key_exists( 'post_tags', $body ) ) {
				$wp_tags = (array) $body['post_tags'];
			} else {
				$kl_tags = Taggable::getFor( $id, 'document' );
				if ( is_wp_error( $kl_tags ) ) {
					return $kl_tags;
				}
				foreach ( $kl_tags as $tag ) {
					$wp_tags[] = $tag->title ?? $tag->name ?? $tag->slug;
				}
			}

			// A stale link must not fall back to create; retrying that path would
			// produce duplicate posts while leaving the document link ambiguous.
			$linked_post = ! empty( $doc->wp_post_id ) ? get_post( $doc->wp_post_id ) : null;
			if ( ! empty( $doc->wp_post_id ) && ! $linked_post ) {
				return new \WP_Error(
					'linked_post_not_found',
					__( 'The WordPress post linked to this document no longer exists.', 'abilities-for-ai' ),
					array( 'status' => 409, 'post_id' => (int) $doc->wp_post_id )
				);
			}
			$is_update = (bool) $linked_post;
			$prior_state = null;

			// The route gates Knowledge access and publish_posts; the linked WP post
			// still needs its own object-level edit check on the update path.
			if ( $is_update && ! current_user_can( 'edit_post', $doc->wp_post_id ) ) {
				return new \WP_Error(
					'rest_forbidden',
					__( 'You cannot edit the WordPress post linked to this document.', 'abilities-for-ai' ),
					array( 'status' => 403 )
				);
			}

			// post_author handling: assigning a post to a different author requires
			// edit_others_posts on either path. Same-author assignment (assigning to
			// yourself) is the legitimate publish-my-own-doc path and stays
			// unrestricted. On the update path, the edit_post check above has
			// already gated access to the linked post.
			if ( ! empty( $body['post_author'] ) ) {
				$requested_author = (int) $body['post_author'];
				if ( $requested_author > 0 && $requested_author !== get_current_user_id() ) {
					if ( ! current_user_can( 'edit_others_posts' ) ) {
						return new \WP_Error(
							'rest_forbidden',
							__( 'You cannot assign a post to another author.', 'abilities-for-ai' ),
							array( 'status' => 403 )
						);
					}
				}
				$post_data['post_author'] = $requested_author;
			}

			if ( $is_update ) {
				$prior_state = $this->capture_publication_state( $linked_post, isset( $post_data['post_category'] ) );
				if ( is_wp_error( $prior_state ) ) {
					return $prior_state;
				}
			}

			if ( $is_update ) {
				$post_data['ID'] = $doc->wp_post_id;
				$post_id = wp_update_post( $post_data, true );
			} else {
				$post_id = wp_insert_post( $post_data, true );
			}

			if ( is_wp_error( $post_id ) ) {
				return $post_id;
			}
			$post_id = (int) $post_id;
			if ( $post_id < 1 ) {
				return new \WP_Error(
					$is_update ? 'post_update_failed' : 'post_create_failed',
					$is_update
						? __( 'WordPress did not update the linked post.', 'abilities-for-ai' )
						: __( 'WordPress did not create the post.', 'abilities-for-ai' ),
					array( 'status' => 500 )
				);
			}

			$tag_result = wp_set_post_tags( $post_id, $wp_tags );
			if ( is_wp_error( $tag_result ) || false === $tag_result ) {
				return $is_update
					? $this->compensate_update_tag_failure( $post_id, $prior_state, $tag_result )
					: $this->compensate_create_tag_failure( $id, $post_id, $tag_result );
			}

			// Tags are now durable, so link the new post. If the link write fails,
			// remove the post so a retry cannot orphan or duplicate it.
			if ( ! $is_update && ! Document::set_wp_post_id( $id, $post_id, $expected_version ) ) {
				$current = Document::find( $id );
				if ( ! $current || $expected_version !== (int) $current->version ) {
					return $this->compensate_stale_publication( $id, $post_id, false, null, $expected_version, $current );
				}
				$compensated = (bool) wp_delete_post( $post_id, true );
				return new \WP_Error(
					'document_link_failed',
					$compensated
						? __( 'The post was not linked to the document and has been removed.', 'abilities-for-ai' )
						: __( 'The post was created but could not be linked or removed. Manual cleanup is required.', 'abilities-for-ai' ),
					array(
						'status'      => 500,
						'post_id'     => $post_id,
						'compensated' => $compensated,
					)
				);
			}

			$current = Document::find( $id );
			if ( ! $current || $expected_version !== (int) $current->version ) {
				return $this->compensate_stale_publication( $id, $post_id, $is_update, $prior_state, $expected_version, $current );
			}

			$post      = get_post( $post_id );
			if ( ! $post ) {
				return new \WP_Error(
					'post_read_failed',
					__( 'WordPress persisted the post but could not read it back.', 'abilities-for-ai' ),
					array( 'status' => 500, 'post_id' => $post_id )
				);
			}
			$permalink = get_permalink( $post_id );
			$edit_url  = get_edit_post_link( $post_id, 'raw' );

			return rest_ensure_response( array(
				'post_id'     => $post_id,
				'post_status' => $post->post_status,
				'permalink'   => $permalink,
				'edit_url'    => $edit_url,
				'is_update'   => $is_update,
				'document_id' => $id,
			) );
		} finally {
			$release_query = $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name );
			$wpdb->get_var( $release_query );
		}
	}

	/**
	 * Return the optimistic concurrency contract used by publication.
	 *
	 * @param int         $expected_version Version supplied by the caller.
	 * @param object|null $current          Current document, if it still exists.
	 * @param array       $extra            Additional diagnostic state.
	 * @return \WP_Error
	 */
	private function publication_version_conflict( $expected_version, $current, $extra = array() ) {
		$data = array(
			'status'           => 409,
			'expected_version' => (int) $expected_version,
			'current_version'  => $current ? (int) $current->version : null,
		);

		return new \WP_Error(
			'edit_conflict',
			__( 'The document changed before publication completed. Reload it and retry.', 'abilities-for-ai' ),
			array_merge( $data, $extra )
		);
	}

	/**
	 * Undo WordPress writes when the Knowledge document changes mid-publication.
	 *
	 * @param int         $document_id      Document ID.
	 * @param int         $post_id          WordPress post ID.
	 * @param bool        $is_update        Whether an existing post was updated.
	 * @param array|null  $prior_state      Captured state for an update.
	 * @param int         $expected_version Version supplied by the caller.
	 * @param object|null $current          Document observed after the write.
	 * @return \WP_Error
	 */
	private function compensate_stale_publication( $document_id, $post_id, $is_update, $prior_state, $expected_version, $current ) {
		if ( ! $is_update ) {
			$cleared = Document::clear_wp_post_id( $document_id, $post_id );
			$after   = Document::find( $document_id );
			$unlinked = $cleared || ( $after && (int) ( $after->wp_post_id ?? 0 ) !== (int) $post_id );
			wp_delete_post( $post_id, true );
			$post_deleted = ! get_post( $post_id );
			$compensated  = $unlinked && $post_deleted;
			$state        = array(
				'operation'    => 'create',
				'post_id'      => (int) $post_id,
				'compensated'  => $compensated,
				'unlinked'     => $unlinked,
				'post_deleted' => $post_deleted,
			);
		} else {
			$restored     = $this->restore_publication_state( $post_id, $prior_state );
			$compensated  = $restored['compensated'];
			$state        = array(
				'operation'            => 'update',
				'post_id'              => (int) $post_id,
				'compensated'          => $compensated,
				'post_fields_restored' => $restored['fields_restored'],
				'tags_restored'        => $restored['tags_restored'],
				'post_restore_error'   => $restored['post_restore_error'],
				'tag_restore_error'    => $restored['tag_restore_error'],
			);
		}

		if ( $compensated ) {
			return $this->publication_version_conflict( $expected_version, $current, $state );
		}

		return new \WP_Error(
			'publication_partial_write',
			__( 'The document changed during publication and the WordPress write could not be fully reversed. Manual cleanup is required.', 'abilities-for-ai' ),
			array_merge(
				array(
					'status'           => 500,
					'expected_version' => (int) $expected_version,
					'current_version'  => $current ? (int) $current->version : null,
				),
				$state
			)
		);
	}

	/**
	 * Capture the fields changed by publication so an update can be compensated.
	 *
	 * @param \WP_Post $post               Linked post before publication.
	 * @param bool     $include_categories Whether publication will replace categories.
	 * @return array|\WP_Error
	 */
	private function capture_publication_state( $post, $include_categories ) {
		$tags = wp_get_post_tags( $post->ID, array( 'fields' => 'names' ) );
		if ( is_wp_error( $tags ) || ! is_array( $tags ) ) {
			return new \WP_Error(
				'publication_snapshot_failed',
				__( 'The linked post tags could not be read before publication.', 'abilities-for-ai' ),
				array( 'status' => 500, 'post_id' => (int) $post->ID )
			);
		}

		$state = array(
			'post' => array(
				'ID'           => (int) $post->ID,
				'post_title'   => $post->post_title,
				'post_content' => $post->post_content,
				'post_excerpt' => $post->post_excerpt,
				'post_name'    => $post->post_name,
				'post_status'  => $post->post_status,
				'post_author'  => (int) $post->post_author,
			),
			'tags' => array_values( $tags ),
		);

		if ( $include_categories ) {
			$categories = wp_get_post_categories( $post->ID );
			if ( is_wp_error( $categories ) || ! is_array( $categories ) ) {
				return new \WP_Error(
					'publication_snapshot_failed',
					__( 'The linked post categories could not be read before publication.', 'abilities-for-ai' ),
					array( 'status' => 500, 'post_id' => (int) $post->ID )
				);
			}
			$state['post']['post_category'] = array_map( 'intval', $categories );
		}

		return $state;
	}

	/**
	 * Remove a newly created, still-unlinked post after tag assignment fails.
	 *
	 * @param int             $document_id Document ID.
	 * @param int             $post_id     Created post ID.
	 * @param false|\WP_Error $tag_result  Failed tag result.
	 * @return \WP_Error
	 */
	private function compensate_create_tag_failure( $document_id, $post_id, $tag_result ) {
		wp_delete_post( $post_id, true );
		$document      = Document::find( $document_id );
		$post_exists   = (bool) get_post( $post_id );
		$linked_post_id = $document && ! empty( $document->wp_post_id ) ? (int) $document->wp_post_id : null;
		$compensated   = ! $post_exists && null === $linked_post_id;

		return $this->publication_tag_error(
			$compensated ? 'publication_tags_failed' : 'publication_partial_write',
			$post_id,
			'create',
			$tag_result,
			$compensated,
			array(
				'post_exists'        => $post_exists,
				'document_wp_post_id' => $linked_post_id,
			)
		);
	}

	/**
	 * Restore a linked post after tag assignment fails during an update.
	 *
	 * @param int             $post_id     Linked post ID.
	 * @param array           $prior_state Captured pre-publication state.
	 * @param false|\WP_Error $tag_result  Failed tag result.
	 * @return \WP_Error
	 */
	private function compensate_update_tag_failure( $post_id, $prior_state, $tag_result ) {
		$restored = $this->restore_publication_state( $post_id, $prior_state );

		return $this->publication_tag_error(
			$restored['compensated'] ? 'publication_tags_failed' : 'publication_partial_write',
			$post_id,
			'update',
			$tag_result,
			$restored['compensated'],
			array(
				'post_exists'          => $restored['post_exists'],
				'post_fields_restored' => $restored['fields_restored'],
				'content_restored'     => $restored['content_restored'],
				'status_restored'      => $restored['status_restored'],
				'tags_restored'        => $restored['tags_restored'],
				'post_status'          => $restored['post_status'],
				'post_content_hash'    => $restored['post_content_hash'],
				'tag_names'            => $restored['tag_names'],
				'post_restore_error'   => $restored['post_restore_error'],
				'tag_restore_error'    => $restored['tag_restore_error'],
			)
		);
	}

	/**
	 * Restore and verify the WordPress state captured before publication.
	 *
	 * @param int   $post_id     WordPress post ID.
	 * @param array $prior_state Captured post fields and tags.
	 * @return array<string,mixed>
	 */
	private function restore_publication_state( $post_id, $prior_state ) {
		$post_restore = wp_update_post( $prior_state['post'], true );
		$tag_restore  = wp_set_post_tags( $post_id, $prior_state['tags'] );
		$current_post = get_post( $post_id );
		$current_tags = wp_get_post_tags( $post_id, array( 'fields' => 'names' ) );

		$post_restored    = ! is_wp_error( $post_restore ) && (int) $post_restore === (int) $post_id;
		$tag_restore_ok   = ! is_wp_error( $tag_restore ) && false !== $tag_restore;
		$fields_restored  = $post_restored && $this->publication_fields_match( $current_post, $prior_state['post'] );
		$tags_restored    = $tag_restore_ok && is_array( $current_tags ) && $this->same_tag_names( $current_tags, $prior_state['tags'] );
		$content_restored = $current_post && $current_post->post_content === $prior_state['post']['post_content'];
		$status_restored  = $current_post && $current_post->post_status === $prior_state['post']['post_status'];

		return array(
			'compensated'          => $post_restored && $tag_restore_ok && $fields_restored && $tags_restored,
			'post_exists'          => (bool) $current_post,
			'fields_restored'      => (bool) $fields_restored,
			'content_restored'     => (bool) $content_restored,
			'status_restored'      => (bool) $status_restored,
			'tags_restored'        => (bool) $tags_restored,
			'post_status'          => $current_post ? $current_post->post_status : null,
			'post_content_hash'    => $current_post ? hash( 'sha256', (string) $current_post->post_content ) : null,
			'tag_names'            => is_array( $current_tags ) ? array_values( $current_tags ) : null,
			'post_restore_error'   => is_wp_error( $post_restore ) ? $post_restore->get_error_code() : null,
			'tag_restore_error'    => is_wp_error( $tag_restore ) ? $tag_restore->get_error_code() : ( false === $tag_restore ? 'wp_set_post_tags_failed' : null ),
		);
	}

	/**
	 * Preserve the REST 404 contract for model-level missing-document errors.
	 *
	 * @param \WP_Error $error Model error.
	 * @return \WP_Error
	 */
	private function with_document_error_status( $error ) {
		if ( 'not_found' === $error->get_error_code() ) {
			$error->add_data( array( 'status' => 404 ) );
		}
		return $error;
	}

	/**
	 * Verify every captured post field after update compensation.
	 *
	 * @param \WP_Post|null $post  Current post.
	 * @param array         $prior Captured post fields.
	 * @return bool
	 */
	private function publication_fields_match( $post, $prior ) {
		if ( ! $post ) {
			return false;
		}

		foreach ( $prior as $field => $value ) {
			if ( 'ID' === $field || 'post_category' === $field ) {
				continue;
			}
			if ( (string) $post->{$field} !== (string) $value ) {
				return false;
			}
		}

		if ( isset( $prior['post_category'] ) ) {
			$categories = wp_get_post_categories( $post->ID );
			if ( ! is_array( $categories ) ) {
				return false;
			}
			$categories = array_map( 'intval', $categories );
			$expected   = array_map( 'intval', $prior['post_category'] );
			sort( $categories );
			sort( $expected );
			if ( $categories !== $expected ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Build an auditable publication error without exposing inconsistent claims.
	 *
	 * @param string          $code         REST error code.
	 * @param int             $post_id      WordPress post ID.
	 * @param string          $operation    Publication operation.
	 * @param false|\WP_Error $tag_result   Failed tag result.
	 * @param bool            $compensated  Whether prior state was restored.
	 * @param array           $state        Observed post-publication state.
	 * @return \WP_Error
	 */
	private function publication_tag_error( $code, $post_id, $operation, $tag_result, $compensated, $state ) {
		$cause = is_wp_error( $tag_result )
			? array(
				'code'    => $tag_result->get_error_code(),
				'message' => $tag_result->get_error_message(),
				'data'    => $tag_result->get_error_data(),
			  )
			: array(
				'code'    => 'wp_set_post_tags_failed',
				'message' => __( 'WordPress returned false while assigning post tags.', 'abilities-for-ai' ),
			  );

		return new \WP_Error(
			$code,
			$compensated
				? __( 'WordPress tag assignment failed; the publication write was compensated.', 'abilities-for-ai' )
				: __( 'WordPress tag assignment failed and the publication could not be fully compensated. Manual reconciliation is required.', 'abilities-for-ai' ),
			array(
				'status'      => 500,
				'operation'   => $operation,
				'post_id'     => (int) $post_id,
				'compensated' => (bool) $compensated,
				'cause'       => $cause,
				'state'       => $state,
			)
		);
	}

	/**
	 * Compare tag names independent of WordPress term ordering.
	 *
	 * @param array $left  First tag-name list.
	 * @param array $right Second tag-name list.
	 * @return bool
	 */
	private function same_tag_names( $left, $right ) {
		$left  = array_map( 'strval', array_values( $left ) );
		$right = array_map( 'strval', array_values( $right ) );
		sort( $left );
		sort( $right );
		return $left === $right;
	}

	/**
	 * Roll back a controller-owned document transaction without hiding uncertainty.
	 *
	 * @param \WP_Error $failure     Original transaction failure.
	 * @param string    $action      Document action being attempted.
	 * @param int       $document_id Document ID when known.
	 * @return \WP_Error
	 */
	private function rollback_document_transaction( $failure, $action, $document_id = 0 ) {
		global $wpdb;

		if ( false === $wpdb->query( 'ROLLBACK' ) ) {
			return new \WP_Error(
				'document_transaction_rollback_failed',
				sprintf( 'Document %s failed and rollback could not be confirmed.', $action ),
				array(
					'status'            => 500,
					'operation'         => 'rollback',
					'document_id'       => (int) $document_id,
					'persistence_state' => 'unknown',
					'database_error'    => (string) $wpdb->last_error,
					'cause'             => $this->error_cause( $failure ),
				)
			);
		}

		$data                   = (array) $failure->get_error_data();
		if ( 'not_found' === $failure->get_error_code() ) {
			$data['status'] = 404;
		}
		$data['rollback_state'] = 'succeeded';
		if ( 'unknown' !== ( $data['persistence_state'] ?? '' ) ) {
			$data['persistence_state'] = 'rolled_back';
		}

		return new \WP_Error( $failure->get_error_code(), $failure->get_error_message(), $data );
	}

	/**
	 * Commit a controller-owned transaction or resolve its uncertain failure.
	 *
	 * @param string $action      Document action being attempted.
	 * @param int    $document_id Document ID when known.
	 * @return true|\WP_Error
	 */
	private function commit_document_transaction( $action, $document_id = 0 ) {
		global $wpdb;

		if ( false !== $wpdb->query( 'COMMIT' ) ) {
			return true;
		}

		return $this->rollback_document_transaction(
			$this->document_transaction_error(
				'document_transaction_commit_failed',
				sprintf( 'Failed to commit document %s.', $action ),
				'commit',
				'unknown',
				$document_id
			),
			$action,
			$document_id
		);
	}

	/**
	 * Build a typed controller-owned transaction error.
	 *
	 * @param string $code              Error code.
	 * @param string $message           Error message.
	 * @param string $operation         Failed operation.
	 * @param string $persistence_state Known persistence state.
	 * @param int    $document_id       Document ID when known.
	 * @return \WP_Error
	 */
	private function document_transaction_error( $code, $message, $operation, $persistence_state, $document_id = 0 ) {
		global $wpdb;

		return new \WP_Error(
			$code,
			$message,
			array(
				'status'            => 500,
				'operation'         => $operation,
				'document_id'       => (int) $document_id,
				'persistence_state' => $persistence_state,
				'database_error'    => (string) $wpdb->last_error,
			)
		);
	}

	/**
	 * Serialize a nested persistence failure.
	 *
	 * @param \WP_Error $error Error to serialize.
	 * @return array
	 */
	private function error_cause( $error ) {
		return array(
			'code'    => $error->get_error_code(),
			'message' => $error->get_error_message(),
			'data'    => $error->get_error_data(),
		);
	}

	/**
	 * Auto-map doc_type to a WordPress category ID.
	 * Creates the category if it doesn't exist.
	 *
	 * @param string $doc_type Document type.
	 * @return int|null Category ID or null.
	 */
	private function get_category_for_type( $doc_type ) {
		$map = array(
			'skill'         => 'SKILLs',
			'agent'         => 'Agents',
			'knowledge'     => 'Knowledge',
			'course'        => 'Courses',
			'config'        => 'Protocols',
			'template'      => 'Templates',
			'boot'          => 'System',
			'diagnostic'    => 'Diagnostics',
			'essence'       => 'About',
			'site-identity' => 'About',
			'site-state'    => 'System',
			'capabilities'  => 'System',
		);

		$cat_name = $map[ $doc_type ] ?? null;
		if ( ! $cat_name ) {
			return null;
		}

		$term = get_term_by( 'name', $cat_name, 'category' );
		if ( $term ) {
			return (int) $term->term_id;
		}

		// Create the category.
		$result = wp_insert_term( $cat_name, 'category' );
		if ( is_wp_error( $result ) ) {
			return null;
		}

		return (int) $result['term_id'];
	}

	/**
	 * Require one valid client-held version for every mutating bulk target.
	 *
	 * @param int[] $ids      Document IDs.
	 * @param array $versions Version map keyed by document ID.
	 * @return true|WP_Error
	 */
	private function validate_bulk_versions( $ids, $versions ) {
		$missing = array();
		foreach ( $ids as $id ) {
			if ( ! array_key_exists( $id, $versions ) || ! is_numeric( $versions[ $id ] ) || (int) $versions[ $id ] < 1 ) {
				$missing[] = $id;
			}
		}

		if ( $missing ) {
			return new \WP_Error(
				'missing_expected_versions',
				'Each document requires the version loaded by the client before a bulk mutation.',
				array( 'status' => 428, 'document_ids' => $missing )
			);
		}

		return true;
	}

	/**
	 * Add tags and advance the document version in one transaction.
	 *
	 * @param int   $id               Document ID.
	 * @param int[] $tag_ids          Tags to add.
	 * @param int   $expected_version Version held by the caller.
	 * @return object|WP_Error Updated document or error.
	 */
	private function bulk_tag_document( $id, $tag_ids, $expected_version ) {
		global $wpdb;

		if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
			return $this->document_transaction_error(
				'document_transaction_failed',
				'Could not start the bulk tag transaction.',
				'begin',
				'not_started',
				$id
			);
		}

		$updated = Document::update(
			$id,
			array( 'change_summary' => 'Tags added by bulk action' ),
			false,
			$expected_version
		);
		if ( is_wp_error( $updated ) ) {
			return $this->rollback_document_transaction( $updated, 'bulk tag update', $id );
		}

		$assigned = Taggable::assign( $tag_ids, $id, 'document', false );
		if ( is_wp_error( $assigned ) ) {
			return $this->rollback_document_transaction( $assigned, 'bulk tag update', $id );
		}

		$committed = $this->commit_document_transaction( 'bulk tag update', $id );
		if ( is_wp_error( $committed ) ) {
			return $committed;
		}

		return $updated;
	}

	/**
	 * Preserve typed model failures in a partial bulk response.
	 *
	 * @param int      $id    Document ID.
	 * @param WP_Error $error Model error.
	 * @return array
	 */
	private function bulk_error( $id, $error ) {
		return array(
			'id'    => $id,
			'code'  => $error->get_error_code(),
			'error' => $error->get_error_message(),
			'data'  => $error->get_error_data(),
		);
	}

	/**
	 * Collection params for GET /documents.
	 */
	public function get_collection_params() {
		return array(
			'per_page' => array( 'type' => 'integer', 'default' => 20, 'minimum' => 1, 'maximum' => 300 ),
			'page'     => array( 'type' => 'integer', 'default' => 1, 'minimum' => 1 ),
			'doc_type' => array( 'type' => 'string' ),
			'status'   => array( 'type' => 'string', 'default' => 'active' ),
			'search'   => array( 'type' => 'string' ),
			'tags'     => array( 'type' => 'string', 'description' => 'Comma-separated tag IDs to filter by.' ),
			'order_by' => array( 'type' => 'string', 'default' => 'updated_at', 'enum' => array( 'title', 'status', 'created_at', 'updated_at' ) ),
			'order'    => array( 'type' => 'string', 'default' => 'desc', 'enum' => array( 'asc', 'desc' ) ),
		);
	}

	/**
	 * Pagination parameters for history embedded in a document detail response.
	 *
	 * @return array
	 */
	private function get_history_params() {
		$page     = array( 'type' => 'integer', 'default' => 1, 'minimum' => 1 );
		$per_page = array( 'type' => 'integer', 'default' => 100, 'minimum' => 1, 'maximum' => 300 );

		return array(
			'sessions_page'         => $page,
			'sessions_per_page'     => $per_page,
			'observations_page'     => $page,
			'observations_per_page' => $per_page,
		);
	}

	/**
	 * Normalize model pagination data for the document detail response.
	 *
	 * @param array $page Model page result.
	 * @return array
	 */
	private function page_metadata( $page ) {
		$total       = (int) $page['total'];
		$per_page    = max( 1, (int) $page['per_page'] );
		$current     = max( 1, (int) $page['page'] );
		$total_pages = (int) ceil( $total / $per_page );

		return array(
			'page'        => $current,
			'per_page'    => $per_page,
			'total'       => $total,
			'total_pages' => $total_pages,
			'returned'    => count( $page['items'] ),
			'truncated'   => count( $page['items'] ) < $total,
		);
	}
}

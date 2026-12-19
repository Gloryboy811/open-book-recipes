<?php
/**
 * Authenticated REST API for creating, reading and updating Open Book Recipes, plus image uploads.
 */

defined( 'ABSPATH' ) || exit;

require_once dirname( __DIR__ ) . '/admin/class-recipe-service.php';

class RecipeBook_REST_Controller {

    const NAMESPACE = 'open-book-recipes/v1';

    /** Register API routes. */
    public static function register_routes() {
        register_rest_route( self::NAMESPACE, '/recipes', array(
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => array( __CLASS__, 'create_recipe' ),
            'permission_callback' => array( __CLASS__, 'can_create_recipe' ),
            'args'                => array(
                'title' => array(
                    'required'          => true,
                    'type'              => 'string',
                    'sanitize_callback' => 'sanitize_text_field',
                    'validate_callback' => function ( $value ) {
                        return is_string( $value ) && '' !== trim( $value );
                    },
                ),
                'content' => array( 'type' => 'string', 'default' => '' ),
                'excerpt' => array( 'type' => 'string', 'default' => '' ),
                'status' => array(
                    'type'    => 'string',
                    'default' => 'draft',
                    'enum'    => array( 'draft', 'pending', 'publish' ),
                ),
                'recipe' => array( 'required' => true, 'type' => 'object' ),
            ),
        ) );

        register_rest_route( self::NAMESPACE, '/recipes', array(
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => array( __CLASS__, 'list_recipes' ),
            'permission_callback' => array( __CLASS__, 'can_read_recipes' ),
            'args'                => array(
                'search' => array( 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ),
                'ingredient' => array( 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ),
                'mealtime' => array( 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ),
                'cuisine' => array( 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ),
                'status' => array( 'type' => 'string', 'default' => 'publish', 'enum' => array( 'publish', 'draft', 'pending', 'any' ) ),
                'per_page' => array( 'type' => 'integer', 'default' => 20, 'minimum' => 1, 'maximum' => 100 ),
                'page' => array( 'type' => 'integer', 'default' => 1, 'minimum' => 1 ),
            ),
        ) );

        register_rest_route( self::NAMESPACE, '/recipes/(?P<id>\\d+)', array(
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => array( __CLASS__, 'get_recipe' ),
            'permission_callback' => array( __CLASS__, 'can_read_recipe' ),
            'args'                => array(
                'id' => array( 'required' => true, 'type' => 'integer', 'minimum' => 1, 'sanitize_callback' => 'absint' ),
            ),
        ) );

        register_rest_route( self::NAMESPACE, '/recipes/(?P<id>\\d+)', array(
            'methods'             => WP_REST_Server::EDITABLE,
            'callback'            => array( __CLASS__, 'update_recipe' ),
            'permission_callback' => array( __CLASS__, 'can_update_recipe' ),
            'args'                => array(
                'id' => array( 'required' => true, 'type' => 'integer', 'minimum' => 1, 'sanitize_callback' => 'absint' ),
            ),
        ) );

        register_rest_route( self::NAMESPACE, '/media', array(
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => array( __CLASS__, 'upload_media' ),
            'permission_callback' => array( __CLASS__, 'can_upload_media' ),
        ) );
    }

    /** Require an authenticated WordPress user for recipe reads. */
    public static function can_read_recipes() {
        if ( ! is_user_logged_in() ) {
            return new WP_Error( 'recipebook_rest_unauthorized', __( 'Authentication is required.', 'recipebook' ), array( 'status' => 401 ) );
        }
        return true;
    }

    /** Published recipes are readable; non-public recipes require edit permission. */
    public static function can_read_recipe( $request ) {
        $auth = self::can_read_recipes();
        if ( is_wp_error( $auth ) ) {
            return $auth;
        }

        $post_id = absint( $request['id'] );
        $post = get_post( $post_id );
        if ( ! $post || 'recipes' !== $post->post_type ) {
            return new WP_Error( 'recipebook_rest_recipe_not_found', __( 'Recipe not found.', 'recipebook' ), array( 'status' => 404 ) );
        }
        if ( 'publish' === $post->post_status ) {
            return true;
        }
        if ( current_user_can( 'edit_post', $post_id ) ) {
            return true;
        }
        return new WP_Error( 'recipebook_rest_recipe_forbidden', __( 'You are not allowed to read this recipe.', 'recipebook' ), array( 'status' => 403 ) );
    }

    /** Return a paginated, permission-filtered recipe summary list. */
    public static function list_recipes( WP_REST_Request $request ) {
        $status = $request->get_param( 'status' ) ? sanitize_key( $request->get_param( 'status' ) ) : 'publish';
        $per_page = min( 100, max( 1, absint( $request->get_param( 'per_page' ) ) ?: 20 ) );
        $page = max( 1, absint( $request->get_param( 'page' ) ) ?: 1 );
        $can_edit_recipes = current_user_can( get_post_type_object( 'recipes' )->cap->edit_posts );

        if ( 'publish' === $status ) {
            $post_status = array( 'publish' );
        } elseif ( ! $can_edit_recipes ) {
            $post_status = array( 'publish' );
            if ( 'draft' === $status || 'pending' === $status ) {
                $post_status = array();
            }
        } elseif ( 'any' === $status ) {
            $post_status = array( 'publish', 'draft', 'pending' );
        } else {
            $post_status = array( $status );
        }

        if ( empty( $post_status ) ) {
            return rest_ensure_response( array( 'recipes' => array(), 'total' => 0, 'pages' => 0, 'page' => $page, 'per_page' => $per_page ) );
        }

        $args = array(
            'post_type'      => 'recipes',
            'post_status'    => $post_status,
            'posts_per_page' => -1,
            'orderby'        => 'date',
            'order'          => 'DESC',
            'no_found_rows'  => true,
        );

        $search = $request->get_param( 'search' );
        if ( is_string( $search ) && '' !== trim( $search ) ) {
            $args['s'] = sanitize_text_field( $search );
            $args['search_columns'] = array( 'post_title' );
        }

        $ingredient = $request->get_param( 'ingredient' );
        if ( is_string( $ingredient ) && '' !== trim( $ingredient ) ) {
            $args['meta_query'] = array( array(
                'key'     => '_rb_recipe_components',
                'value'   => '%' . $GLOBALS['wpdb']->esc_like( sanitize_text_field( $ingredient ) ) . '%',
                'compare' => 'LIKE',
            ) );
        }

        $tax_query = array();
        foreach ( array( 'mealtime', 'cuisine' ) as $taxonomy ) {
            $term_value = $request->get_param( $taxonomy );
            if ( null === $term_value || '' === $term_value ) {
                continue;
            }
            $term = is_numeric( $term_value )
                ? get_term( absint( $term_value ), $taxonomy )
                : get_term_by( 'slug', sanitize_title( $term_value ), $taxonomy );
            if ( ! $term || is_wp_error( $term ) ) {
                return new WP_Error( 'recipebook_rest_unknown_term', sprintf( __( 'Unknown %s term.', 'recipebook' ), $taxonomy ), array( 'status' => 400 ) );
            }
            $tax_query[] = array(
                'taxonomy' => $taxonomy,
                'field'    => 'term_id',
                'terms'    => absint( $term->term_id ),
            );
        }
        if ( $tax_query ) {
            $tax_query['relation'] = 'AND';
            $args['tax_query'] = $tax_query;
        }

        $query = new WP_Query( $args );
        $visible_posts = array();
        foreach ( $query->posts as $post ) {
            if ( 'publish' !== $post->post_status && ! current_user_can( 'edit_post', $post->ID ) ) {
                continue;
            }
            $visible_posts[] = $post;
        }

        $total = count( $visible_posts );
        $pages = (int) ceil( $total / $per_page );
        $page_posts = array_slice( $visible_posts, ( $page - 1 ) * $per_page, $per_page );
        $recipes = array();
        foreach ( $page_posts as $post ) {
            $recipes[] = array(
                'id'             => absint( $post->ID ),
                'title'          => get_the_title( $post ),
                'status'         => $post->post_status,
                'link'           => get_permalink( $post ),
                'excerpt'        => get_the_excerpt( $post ),
                'featured_media' => absint( get_post_thumbnail_id( $post->ID ) ),
            );
        }

        return rest_ensure_response( array(
            'recipes'  => $recipes,
            'total'    => $total,
            'pages'    => $pages,
            'page'     => $page,
            'per_page' => $per_page,
        ) );
    }

    /** Return complete recipe content only after the permission callback succeeds. */
    public static function get_recipe( WP_REST_Request $request ) {
        $post_id = absint( $request['id'] );
        $post = get_post( $post_id );
        if ( ! $post || 'recipes' !== $post->post_type ) {
            return new WP_Error( 'recipebook_rest_recipe_not_found', __( 'Recipe not found.', 'recipebook' ), array( 'status' => 404 ) );
        }
        return self::recipe_response( $post_id, 200 );
    }

    /** Require the capability WordPress assigns to creating this post type. */
    public static function can_create_recipe() {
        if ( ! is_user_logged_in() ) {
            return new WP_Error( 'recipebook_rest_unauthorized', __( 'Authentication is required.', 'recipebook' ), array( 'status' => 401 ) );
        }

        $post_type = get_post_type_object( 'recipes' );
        if ( ! $post_type || ! current_user_can( $post_type->cap->create_posts ) ) {
            return new WP_Error( 'recipebook_rest_forbidden', __( 'You are not allowed to create recipes.', 'recipebook' ), array( 'status' => 403 ) );
        }

        return true;
    }

    /** Create a recipe using the shared persistence service. */
    public static function create_recipe( WP_REST_Request $request ) {
        $params = $request->get_json_params();
        if ( ! is_array( $params ) ) {
            return new WP_Error( 'recipebook_rest_invalid_json', __( 'A JSON object is required.', 'recipebook' ), array( 'status' => 400 ) );
        }

        foreach ( array( 'title', 'content', 'excerpt' ) as $text_field ) {
            if ( isset( $params[ $text_field ] ) && ! is_string( $params[ $text_field ] ) ) {
                return new WP_Error( 'recipebook_rest_invalid_' . $text_field, sprintf( __( '%s must be a string.', 'recipebook' ), $text_field ), array( 'status' => 400 ) );
            }
        }
        if ( ! isset( $params['title'] ) || '' === trim( $params['title'] ) ) {
            return new WP_Error( 'recipebook_rest_missing_title', __( 'A recipe title is required.', 'recipebook' ), array( 'status' => 400 ) );
        }

        $status = isset( $params['status'] ) ? sanitize_key( $params['status'] ) : 'draft';
        if ( ! in_array( $status, array( 'draft', 'pending', 'publish' ), true ) ) {
            return new WP_Error( 'recipebook_rest_invalid_status', __( 'Status must be draft, pending or publish.', 'recipebook' ), array( 'status' => 400 ) );
        }
        if ( 'publish' === $status ) {
            $post_type = get_post_type_object( 'recipes' );
            if ( ! $post_type || ! current_user_can( $post_type->cap->publish_posts ) ) {
                return new WP_Error( 'recipebook_rest_publish_forbidden', __( 'You are not allowed to publish recipes.', 'recipebook' ), array( 'status' => 403 ) );
            }
        }

        $unknown_top = array_diff( array_keys( $params ), array( 'title', 'content', 'excerpt', 'status', 'recipe' ) );
        if ( $unknown_top ) {
            return new WP_Error(
                'recipebook_rest_unknown_fields',
                sprintf(
                    /* translators: %s: comma-separated field names. */
                    __( 'Unsupported field(s): %s. Allowed fields are title, content, excerpt, status and recipe. Ingredients belong in recipe.components and method instructions in recipe.steps, not in content.', 'recipebook' ),
                    implode( ', ', $unknown_top )
                ),
                array( 'status' => 400, 'fields' => array_values( $unknown_top ) )
            );
        }

        $recipe = isset( $params['recipe'] ) ? $params['recipe'] : null;
        if ( ! is_array( $recipe ) ) {
            return new WP_Error( 'recipebook_rest_invalid_recipe', __( 'The recipe field must be a JSON object with components and steps.', 'recipebook' ), array( 'status' => 400 ) );
        }

        $recipe_data = self::normalize_recipe_payload( $recipe, false );
        if ( is_wp_error( $recipe_data ) ) {
            return $recipe_data;
        }

        // Replays with the same key return the previously created recipe for 24 hours.
        $idempotency_key = trim( (string) $request->get_header( 'idempotency-key' ) );
        $idempotency_transient = '';
        if ( '' !== $idempotency_key ) {
            if ( strlen( $idempotency_key ) > 200 ) {
                return new WP_Error( 'recipebook_rest_invalid_idempotency_key', __( 'Idempotency-Key must be 200 characters or fewer.', 'recipebook' ), array( 'status' => 400 ) );
            }
            $idempotency_transient = 'rb_recipe_api_' . hash( 'sha256', get_current_user_id() . ':' . $idempotency_key );
            $existing_id = absint( get_transient( $idempotency_transient ) );
            if ( $existing_id && 'recipes' === get_post_type( $existing_id ) ) {
                return self::recipe_response( $existing_id, 200 );
            }
        }

        $post_id = RecipeBook_Recipe_Service::create(
            array(
                'post_type'    => 'recipes',
                'post_status'  => $status,
                'post_title'   => isset( $params['title'] ) ? $params['title'] : '',
                'post_content' => isset( $params['content'] ) ? $params['content'] : '',
                'post_excerpt' => isset( $params['excerpt'] ) ? $params['excerpt'] : '',
            ),
            $recipe_data
        );

        if ( is_wp_error( $post_id ) ) {
            return $post_id;
        }

        if ( $idempotency_transient ) {
            set_transient( $idempotency_transient, absint( $post_id ), DAY_IN_SECONDS );
        }

        return self::recipe_response( $post_id, 201 );
    }

    /** Ensure a referenced attachment is an image the current user may use. */
    private static function validate_media_permission( $attachment_id ) {
        if ( ! $attachment_id ) {
            return true;
        }
        if ( 'attachment' !== get_post_type( $attachment_id ) || ! wp_attachment_is_image( $attachment_id ) ) {
            return new WP_Error( 'recipebook_rest_invalid_media', __( 'Media IDs must reference image attachments.', 'recipebook' ), array( 'status' => 400 ) );
        }
        if ( ! current_user_can( 'edit_post', $attachment_id ) ) {
            return new WP_Error( 'recipebook_rest_media_forbidden', __( 'You are not allowed to use one of the requested images.', 'recipebook' ), array( 'status' => 403 ) );
        }
        return true;
    }

    /** Resolve taxonomy slugs or IDs to existing term IDs; never create terms implicitly. */
    private static function resolve_taxonomies( $taxonomies ) {
        if ( ! is_array( $taxonomies ) ) {
            return new WP_Error( 'recipebook_rest_invalid_taxonomies', __( 'recipe.taxonomies must be an object.', 'recipebook' ), array( 'status' => 400 ) );
        }

        $unknown_taxonomies = array_diff( array_keys( $taxonomies ), array( 'mealtime', 'cuisine' ) );
        if ( $unknown_taxonomies ) {
            return new WP_Error( 'recipebook_rest_unknown_taxonomy', __( 'Only mealtime and cuisine taxonomies are supported.', 'recipebook' ), array( 'status' => 400 ) );
        }

        $resolved = array();
        foreach ( array( 'mealtime', 'cuisine' ) as $taxonomy ) {
            if ( ! array_key_exists( $taxonomy, $taxonomies ) ) {
                continue;
            }
            if ( ! is_array( $taxonomies[ $taxonomy ] ) || ! taxonomy_exists( $taxonomy ) ) {
                return new WP_Error( 'recipebook_rest_invalid_taxonomy', __( 'Taxonomy values must be arrays of existing term IDs or slugs.', 'recipebook' ), array( 'status' => 400 ) );
            }
            $taxonomy_object = get_taxonomy( $taxonomy );
            if ( $taxonomy_object && ! current_user_can( $taxonomy_object->cap->assign_terms ) ) {
                return new WP_Error( 'recipebook_rest_terms_forbidden', __( 'You are not allowed to assign recipe taxonomy terms.', 'recipebook' ), array( 'status' => 403 ) );
            }
            $resolved[ $taxonomy ] = array();
            foreach ( $taxonomies[ $taxonomy ] as $term_value ) {
                if ( ! is_scalar( $term_value ) ) {
                    return new WP_Error( 'recipebook_rest_invalid_term', __( 'Taxonomy terms must be IDs or slugs.', 'recipebook' ), array( 'status' => 400 ) );
                }
                $term = is_numeric( $term_value )
                    ? get_term( absint( $term_value ), $taxonomy )
                    : get_term_by( 'slug', sanitize_title( $term_value ), $taxonomy );
                if ( ! $term || is_wp_error( $term ) ) {
                    return new WP_Error( 'recipebook_rest_unknown_term', sprintf( __( 'Unknown %s term: %s', 'recipebook' ), $taxonomy, sanitize_text_field( $term_value ) ), array( 'status' => 400 ) );
                }
                $resolved[ $taxonomy ][] = absint( $term->term_id );
            }
        }
        return $resolved;
    }


    /** Require media upload permission. */
    public static function can_upload_media() {
        if ( ! is_user_logged_in() ) {
            return new WP_Error( 'recipebook_rest_unauthorized', __( 'Authentication is required.', 'recipebook' ), array( 'status' => 401 ) );
        }
        if ( ! current_user_can( 'upload_files' ) ) {
            return new WP_Error( 'recipebook_rest_upload_forbidden', __( 'You are not allowed to upload media.', 'recipebook' ), array( 'status' => 403 ) );
        }
        return true;
    }

    /**
     * Upload an image to the media library from base64 data.
     *
     * Body: filename (required), data_base64 (required, data: URI accepted),
     * alt_text, title, caption (optional strings). Only JPEG/PNG/WebP/GIF
     * images up to 10 MB decoded are accepted; the detected mime type must
     * match the filename extension. Returns the attachment ID and URL so
     * callers can pass the ID as featured_media/gallery_ids when creating
     * or updating a recipe.
     */
    public static function upload_media( WP_REST_Request $request ) {
        $params = $request->get_json_params();
        if ( ! is_array( $params ) ) {
            return new WP_Error( 'recipebook_rest_invalid_json', __( 'A JSON object with filename and data_base64 is required.', 'recipebook' ), array( 'status' => 400 ) );
        }
        $unknown = array_diff( array_keys( $params ), array( 'filename', 'data_base64', 'alt_text', 'title', 'caption' ) );
        if ( $unknown ) {
            return new WP_Error(
                'recipebook_rest_unknown_fields',
                sprintf( __( 'Unsupported field(s): %s. Allowed fields are filename, data_base64, alt_text, title and caption.', 'recipebook' ), implode( ', ', $unknown ) ),
                array( 'status' => 400, 'fields' => array_values( $unknown ) )
            );
        }
        foreach ( array( 'filename', 'data_base64', 'alt_text', 'title', 'caption' ) as $field ) {
            if ( isset( $params[ $field ] ) && ! is_string( $params[ $field ] ) ) {
                return new WP_Error( 'recipebook_rest_invalid_' . $field, sprintf( __( '%s must be a string.', 'recipebook' ), $field ), array( 'status' => 400 ) );
            }
        }

        $max_bytes = 10 * 1024 * 1024;
        $data = isset( $params['data_base64'] ) ? trim( $params['data_base64'] ) : '';
        if ( preg_match( '#^data:([^;,]+)?(;base64)?,(.*)$#s', $data, $matches ) ) {
            $data = trim( $matches[3] );
        }
        $data = preg_replace( '/\s+/', '', $data );
        if ( '' === $data ) {
            return new WP_Error( 'recipebook_rest_missing_image_data', __( 'data_base64 is required: send the image bytes base64-encoded (a data: URI prefix is also accepted).', 'recipebook' ), array( 'status' => 400 ) );
        }
        if ( strlen( $data ) > (int) ceil( $max_bytes * 4 / 3 ) + 1024 ) {
            return new WP_Error( 'recipebook_rest_image_too_large', __( 'Image is too large: the limit is 10 MB decoded. Crop or resize the photo first (around 1600px on the long edge is plenty for a recipe).', 'recipebook' ), array( 'status' => 400 ) );
        }
        if ( ! preg_match( '#^[A-Za-z0-9+/]+={0,2}$#', $data ) ) {
            return new WP_Error( 'recipebook_rest_invalid_base64', __( 'data_base64 is not valid base64 data.', 'recipebook' ), array( 'status' => 400 ) );
        }
        $decoded = base64_decode( $data, true );
        if ( false === $decoded || '' === $decoded ) {
            return new WP_Error( 'recipebook_rest_invalid_base64', __( 'data_base64 could not be decoded as base64.', 'recipebook' ), array( 'status' => 400 ) );
        }
        if ( strlen( $decoded ) > $max_bytes ) {
            return new WP_Error( 'recipebook_rest_image_too_large', __( 'Image is too large: the limit is 10 MB decoded. Crop or resize the photo first.', 'recipebook' ), array( 'status' => 400 ) );
        }

        $allowed_mimes = array(
            'image/jpeg' => array( 'jpg', 'jpeg' ),
            'image/png'  => array( 'png' ),
            'image/webp' => array( 'webp' ),
            'image/gif'  => array( 'gif' ),
        );
        $image_info = @getimagesizefromstring( $decoded );
        $mime = is_array( $image_info ) && isset( $image_info['mime'] ) ? (string) $image_info['mime'] : '';
        if ( ! isset( $allowed_mimes[ $mime ] ) ) {
            return new WP_Error(
                'recipebook_rest_invalid_image_type',
                sprintf(
                    __( 'Only JPEG, PNG, WebP or GIF images can be uploaded%s. Convert the file to JPEG or PNG and try again.', 'recipebook' ),
                    '' !== $mime ? sprintf( __( ' (detected type: %s)', 'recipebook' ), $mime ) : __( ' (the data does not look like an image)', 'recipebook' )
                ),
                array( 'status' => 400 )
            );
        }

        $filename = isset( $params['filename'] ) ? sanitize_file_name( basename( trim( $params['filename'] ) ) ) : '';
        $extension = strtolower( pathinfo( $filename, PATHINFO_EXTENSION ) );
        if ( '' === $extension ) {
            $stem = '' !== $filename ? $filename : 'recipe-image';
            $filename = $stem . '.' . $allowed_mimes[ $mime ][0];
        } elseif ( ! in_array( $extension, $allowed_mimes[ $mime ], true ) ) {
            return new WP_Error(
                'recipebook_rest_image_extension_mismatch',
                sprintf( __( 'Filename extension ".%1$s" does not match the image data (%2$s). Rename the file to end in .%3$s or send the correct image.', 'recipebook' ), $extension, $mime, $allowed_mimes[ $mime ][0] ),
                array( 'status' => 400 )
            );
        }
        if ( '' === pathinfo( $filename, PATHINFO_FILENAME ) ) {
            $filename = 'recipe-image.' . $allowed_mimes[ $mime ][0];
        }

        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/media.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';

        $tmp_file = wp_tempnam( $filename );
        if ( ! $tmp_file || false === file_put_contents( $tmp_file, $decoded ) ) {
            if ( $tmp_file && file_exists( $tmp_file ) ) {
                @unlink( $tmp_file );
            }
            return new WP_Error( 'recipebook_rest_upload_failed', __( 'The image could not be written to a temporary file for upload.', 'recipebook' ), array( 'status' => 500 ) );
        }

        // Re-check the mime from the file itself; never trust the client.
        $file_mime = wp_get_image_mime( $tmp_file );
        if ( $file_mime !== $mime ) {
            @unlink( $tmp_file );
            return new WP_Error( 'recipebook_rest_invalid_image_type', __( 'The uploaded data does not match a supported image type (JPEG, PNG, WebP or GIF).', 'recipebook' ), array( 'status' => 400 ) );
        }

        $title = isset( $params['title'] ) && '' !== trim( $params['title'] )
            ? sanitize_text_field( $params['title'] )
            : sanitize_text_field( pathinfo( $filename, PATHINFO_FILENAME ) );
        $attachment_id = media_handle_sideload(
            array(
                'name'     => $filename,
                'type'     => $mime,
                'tmp_name' => $tmp_file,
                'error'    => 0,
                'size'     => strlen( $decoded ),
            ),
            0,
            $title
        );
        if ( is_wp_error( $attachment_id ) ) {
            if ( file_exists( $tmp_file ) ) {
                @unlink( $tmp_file );
            }
            return new WP_Error(
                'recipebook_rest_upload_failed',
                sprintf( __( 'Image upload failed: %s', 'recipebook' ), $attachment_id->get_error_message() ),
                array( 'status' => 400 )
            );
        }

        $alt_text = isset( $params['alt_text'] ) ? sanitize_text_field( $params['alt_text'] ) : '';
        if ( '' !== $alt_text ) {
            update_post_meta( $attachment_id, '_wp_attachment_image_alt', $alt_text );
        }
        if ( isset( $params['caption'] ) && '' !== trim( $params['caption'] ) ) {
            wp_update_post( array(
                'ID'           => $attachment_id,
                'post_excerpt' => sanitize_textarea_field( $params['caption'] ),
            ) );
        }

        $metadata = wp_get_attachment_metadata( $attachment_id );
        $src = wp_get_attachment_image_src( $attachment_id, 'full' );

        return new WP_REST_Response( array(
            'id'        => absint( $attachment_id ),
            'url'       => $src ? $src[0] : wp_get_attachment_url( $attachment_id ),
            'alt_text'  => $alt_text,
            'mime_type' => $mime,
            'width'     => isset( $metadata['width'] ) ? absint( $metadata['width'] ) : ( $src ? absint( $src[1] ) : 0 ),
            'height'    => isset( $metadata['height'] ) ? absint( $metadata['height'] ) : ( $src ? absint( $src[2] ) : 0 ),
            'filename'  => $filename,
        ), 201 );
    }

    /** Require edit permission on the specific recipe being updated. */
    public static function can_update_recipe( $request ) {
        $auth = self::can_read_recipes();
        if ( is_wp_error( $auth ) ) {
            return $auth;
        }
        $post_id = absint( $request['id'] );
        $post = get_post( $post_id );
        if ( ! $post || 'recipes' !== $post->post_type ) {
            return new WP_Error( 'recipebook_rest_recipe_not_found', __( 'Recipe not found.', 'recipebook' ), array( 'status' => 404 ) );
        }
        if ( ! current_user_can( 'edit_post', $post_id ) ) {
            return new WP_Error( 'recipebook_rest_recipe_forbidden', __( 'You are not allowed to update this recipe.', 'recipebook' ), array( 'status' => 403 ) );
        }
        return true;
    }

    /**
     * Partially update a recipe. Only supplied fields change; omitted fields
     * keep their current values. Supplied components/steps replace the
     * existing ones completely and must be complete and valid. Times and
     * details are merged with the stored values so a single field (for
     * example serves) can be repaired on its own.
     */
    public static function update_recipe( WP_REST_Request $request ) {
        $post_id = absint( $request['id'] );
        $post = get_post( $post_id );
        if ( ! $post || 'recipes' !== $post->post_type ) {
            return new WP_Error( 'recipebook_rest_recipe_not_found', __( 'Recipe not found.', 'recipebook' ), array( 'status' => 404 ) );
        }

        $params = $request->get_json_params();
        if ( ! is_array( $params ) || array() === $params ) {
            return new WP_Error( 'recipebook_rest_invalid_json', __( 'A JSON object with at least one field to update is required.', 'recipebook' ), array( 'status' => 400 ) );
        }
        $unknown_top = array_diff( array_keys( $params ), array( 'id', 'title', 'content', 'excerpt', 'status', 'recipe' ) );
        if ( $unknown_top ) {
            return new WP_Error(
                'recipebook_rest_unknown_fields',
                sprintf(
                    /* translators: %s: comma-separated field names. */
                    __( 'Unsupported field(s): %s. Allowed fields are title, content, excerpt, status and recipe.', 'recipebook' ),
                    implode( ', ', $unknown_top )
                ),
                array( 'status' => 400, 'fields' => array_values( $unknown_top ) )
            );
        }
        foreach ( array( 'title', 'content', 'excerpt' ) as $text_field ) {
            if ( isset( $params[ $text_field ] ) && ! is_string( $params[ $text_field ] ) ) {
                return new WP_Error( 'recipebook_rest_invalid_' . $text_field, sprintf( __( '%s must be a string.', 'recipebook' ), $text_field ), array( 'status' => 400 ) );
            }
        }
        if ( isset( $params['title'] ) && '' === trim( $params['title'] ) ) {
            return new WP_Error( 'recipebook_rest_missing_title', __( 'A recipe title cannot be empty; omit title to keep the current one.', 'recipebook' ), array( 'status' => 400 ) );
        }

        $post_data = array();
        if ( isset( $params['title'] ) ) {
            $post_data['post_title'] = sanitize_text_field( $params['title'] );
        }
        if ( isset( $params['content'] ) ) {
            $post_data['post_content'] = wp_kses_post( $params['content'] );
        }
        if ( isset( $params['excerpt'] ) ) {
            $post_data['post_excerpt'] = sanitize_textarea_field( $params['excerpt'] );
        }
        if ( isset( $params['status'] ) ) {
            $status = sanitize_key( $params['status'] );
            if ( ! in_array( $status, array( 'draft', 'pending', 'publish' ), true ) ) {
                return new WP_Error( 'recipebook_rest_invalid_status', __( 'Status must be draft, pending or publish.', 'recipebook' ), array( 'status' => 400 ) );
            }
            if ( 'publish' === $status && 'publish' !== $post->post_status
                && ! current_user_can( get_post_type_object( 'recipes' )->cap->publish_posts ) ) {
                return new WP_Error( 'recipebook_rest_publish_forbidden', __( 'You are not allowed to publish recipes.', 'recipebook' ), array( 'status' => 403 ) );
            }
            $post_data['post_status'] = $status;
        }

        $recipe_data = array();
        if ( isset( $params['recipe'] ) ) {
            if ( ! is_array( $params['recipe'] ) || array() === $params['recipe'] ) {
                return new WP_Error( 'recipebook_rest_invalid_recipe', __( 'The recipe field must be a non-empty JSON object; omit it to leave recipe data unchanged.', 'recipebook' ), array( 'status' => 400 ) );
            }
            $recipe_data = self::normalize_recipe_payload( $params['recipe'], true );
            if ( is_wp_error( $recipe_data ) ) {
                return $recipe_data;
            }
            // Merge times/details with stored values so single fields can be repaired.
            foreach ( array( 'times' => '_rb_recipe_times', 'details' => '_rb_recipe_details' ) as $field => $meta_key ) {
                if ( isset( $recipe_data[ $field ] ) ) {
                    $existing = json_decode( (string) get_post_meta( $post_id, $meta_key, true ), true );
                    if ( is_array( $existing ) ) {
                        $recipe_data[ $field ] = array_merge( $existing, $recipe_data[ $field ] );
                    }
                }
            }
        }

        if ( array() === $post_data && array() === $recipe_data ) {
            return new WP_Error( 'recipebook_rest_nothing_to_update', __( 'Nothing to update: supply at least one field to change.', 'recipebook' ), array( 'status' => 400 ) );
        }

        $updated = RecipeBook_Recipe_Service::update( $post_id, $post_data, $recipe_data );
        if ( is_wp_error( $updated ) ) {
            return $updated;
        }

        return self::recipe_response( $post_id, 200 );
    }

    /**
     * Validate and normalise a recipe payload.
     *
     * Incomplete recipes are rejected with messages that name the offending
     * field and the expected shape, so API/MCP clients can correct themselves
     * instead of silently storing blank ingredients, steps, times or details.
     * Common aliases (servings, prep, ingredient name/quantity/unit) are
     * normalised to the stored keys.
     *
     * @param array $recipe  Raw recipe fields.
     * @param bool  $partial When true, components/steps may be omitted.
     * @return array|WP_Error Normalised recipe data for the persistence service.
     */
    private static function normalize_recipe_payload( $recipe, $partial ) {
        $allowed_recipe_keys = array( 'components', 'steps', 'notes', 'times', 'details', 'nutrition_titles', 'nutrition_amounts', 'gallery_ids', 'featured_media', 'taxonomies' );
        $unknown_keys = array_diff( array_keys( $recipe ), $allowed_recipe_keys );
        if ( $unknown_keys ) {
            return new WP_Error(
                'recipebook_rest_unknown_recipe_fields',
                sprintf(
                    /* translators: %s: comma-separated field names. */
                    __( 'Unsupported recipe field(s): %s. Allowed fields are components, steps, notes, times, details, nutrition_titles, nutrition_amounts, gallery_ids, featured_media and taxonomies. Ingredients belong in components and method instructions in steps.', 'recipebook' ),
                    implode( ', ', $unknown_keys )
                ),
                array( 'status' => 400, 'fields' => array_values( $unknown_keys ) )
            );
        }

        $data = array();

        if ( array_key_exists( 'components', $recipe ) || ! $partial ) {
            $components = self::normalize_components( isset( $recipe['components'] ) ? $recipe['components'] : null );
            if ( is_wp_error( $components ) ) {
                return $components;
            }
            $data['components'] = $components;
        }
        if ( array_key_exists( 'steps', $recipe ) || ! $partial ) {
            $steps = self::normalize_steps( isset( $recipe['steps'] ) ? $recipe['steps'] : null );
            if ( is_wp_error( $steps ) ) {
                return $steps;
            }
            $data['steps'] = $steps;
        }
        if ( array_key_exists( 'notes', $recipe ) ) {
            if ( ! is_string( $recipe['notes'] ) ) {
                return new WP_Error( 'recipebook_rest_invalid_notes', __( 'recipe.notes must be a string.', 'recipebook' ), array( 'status' => 400 ) );
            }
            $data['notes'] = $recipe['notes'];
        }
        if ( array_key_exists( 'times', $recipe ) ) {
            $times = self::normalize_times( $recipe['times'] );
            if ( is_wp_error( $times ) ) {
                return $times;
            }
            $data['times'] = $times;
        }
        if ( array_key_exists( 'details', $recipe ) ) {
            $details = self::normalize_details( $recipe['details'] );
            if ( is_wp_error( $details ) ) {
                return $details;
            }
            $data['details'] = $details;
        }

        $has_titles = array_key_exists( 'nutrition_titles', $recipe );
        $has_amounts = array_key_exists( 'nutrition_amounts', $recipe );
        if ( $has_titles xor $has_amounts ) {
            return new WP_Error( 'recipebook_rest_invalid_nutrition', __( 'Send nutrition_titles and nutrition_amounts together, with the same number of entries in each, or omit both.', 'recipebook' ), array( 'status' => 400 ) );
        }
        if ( $has_titles ) {
            foreach ( array( 'nutrition_titles', 'nutrition_amounts' ) as $nutrition_key ) {
                if ( ! is_array( $recipe[ $nutrition_key ] ) ) {
                    return new WP_Error( 'recipebook_rest_invalid_nutrition', sprintf( __( 'recipe.%s must be an array of strings.', 'recipebook' ), $nutrition_key ), array( 'status' => 400 ) );
                }
                foreach ( $recipe[ $nutrition_key ] as $value ) {
                    if ( ! is_scalar( $value ) ) {
                        return new WP_Error( 'recipebook_rest_invalid_nutrition', __( 'Nutrition values must be strings.', 'recipebook' ), array( 'status' => 400 ) );
                    }
                }
                $data[ $nutrition_key ] = array_map( 'strval', array_values( $recipe[ $nutrition_key ] ) );
            }
            if ( count( $data['nutrition_titles'] ) !== count( $data['nutrition_amounts'] ) ) {
                return new WP_Error( 'recipebook_rest_invalid_nutrition', __( 'nutrition_titles and nutrition_amounts must have the same number of entries.', 'recipebook' ), array( 'status' => 400 ) );
            }
        }

        if ( array_key_exists( 'featured_media', $recipe ) ) {
            if ( ! is_numeric( $recipe['featured_media'] ) || absint( $recipe['featured_media'] ) != $recipe['featured_media'] ) {
                return new WP_Error( 'recipebook_rest_invalid_featured_media', __( 'featured_media must be an image attachment ID.', 'recipebook' ), array( 'status' => 400 ) );
            }
            $featured_media = absint( $recipe['featured_media'] );
            $media_error = self::validate_media_permission( $featured_media );
            if ( is_wp_error( $media_error ) ) {
                return $media_error;
            }
            $data['featured_media'] = $featured_media;
        }
        if ( array_key_exists( 'gallery_ids', $recipe ) ) {
            if ( ! is_array( $recipe['gallery_ids'] ) ) {
                return new WP_Error( 'recipebook_rest_invalid_gallery_ids', __( 'gallery_ids must be an array of image attachment IDs.', 'recipebook' ), array( 'status' => 400 ) );
            }
            $data['gallery_ids'] = array();
            foreach ( $recipe['gallery_ids'] as $attachment_id ) {
                if ( ! is_numeric( $attachment_id ) || absint( $attachment_id ) != $attachment_id ) {
                    return new WP_Error( 'recipebook_rest_invalid_gallery_ids', __( 'gallery_ids must contain image attachment IDs.', 'recipebook' ), array( 'status' => 400 ) );
                }
                $media_error = self::validate_media_permission( absint( $attachment_id ) );
                if ( is_wp_error( $media_error ) ) {
                    return $media_error;
                }
                $data['gallery_ids'][] = absint( $attachment_id );
            }
        }
        if ( array_key_exists( 'taxonomies', $recipe ) ) {
            $taxonomies = self::resolve_taxonomies( $recipe['taxonomies'] );
            if ( is_wp_error( $taxonomies ) ) {
                return $taxonomies;
            }
            $data['taxonomies'] = $taxonomies;
        }

        return $data;
    }

    /** Validate ingredient components; every component needs titled ingredients. */
    private static function normalize_components( $components ) {
        if ( ! is_array( $components ) || array() === $components ) {
            return new WP_Error(
                'recipebook_rest_invalid_components',
                __( 'recipe.components must be a non-empty array of ingredient groups, for example [{"title":"Main","ingredients":[{"title":"Chicken thighs","amount":"600","denom":"g","extra":""}]}]. Do not put ingredients in content instead.', 'recipebook' ),
                array( 'status' => 400 )
            );
        }

        $normalized = array();
        foreach ( array_values( $components ) as $index => $component ) {
            $label = 'components[' . $index . ']';
            if ( ! is_array( $component ) ) {
                return new WP_Error( 'recipebook_rest_invalid_components', sprintf( __( '%s must be an object with title and ingredients.', 'recipebook' ), $label ), array( 'status' => 400 ) );
            }
            if ( isset( $component['name'] ) && ! isset( $component['title'] ) ) {
                $component['title'] = $component['name'];
                unset( $component['name'] );
            }
            $unknown = array_diff( array_keys( $component ), array( 'title', 'ingredients' ) );
            if ( $unknown ) {
                return new WP_Error(
                    'recipebook_rest_invalid_components',
                    sprintf( __( '%1$s has unsupported field(s): %2$s. A component only has title and ingredients.', 'recipebook' ), $label, implode( ', ', $unknown ) ),
                    array( 'status' => 400 )
                );
            }
            $title = isset( $component['title'] ) && is_scalar( $component['title'] ) && '' !== trim( (string) $component['title'] )
                ? trim( (string) $component['title'] ) : 'Main';
            $ingredients = isset( $component['ingredients'] ) ? $component['ingredients'] : null;
            if ( ! is_array( $ingredients ) || array() === $ingredients ) {
                return new WP_Error(
                    'recipebook_rest_invalid_components',
                    sprintf( __( '%1$s ("%2$s") must contain a non-empty ingredients array. Each ingredient needs title, amount, denom and extra (amount/denom/extra may be empty strings).', 'recipebook' ), $label, $title ),
                    array( 'status' => 400 )
                );
            }

            $normalized_ingredients = array();
            foreach ( array_values( $ingredients ) as $ingredient_index => $ingredient ) {
                $ingredient_label = $label . '.ingredients[' . $ingredient_index . ']';
                if ( is_string( $ingredient ) ) {
                    return new WP_Error(
                        'recipebook_rest_invalid_ingredient',
                        sprintf( __( '%1$s must be an object, not a plain string. Split "%2$s" into {"title":"...","amount":"...","denom":"...","extra":"..."}.', 'recipebook' ), $ingredient_label, $ingredient ),
                        array( 'status' => 400 )
                    );
                }
                if ( ! is_array( $ingredient ) ) {
                    return new WP_Error( 'recipebook_rest_invalid_ingredient', sprintf( __( '%s must be an object with title, amount, denom and extra.', 'recipebook' ), $ingredient_label ), array( 'status' => 400 ) );
                }
                $aliases = array(
                    'name' => 'title', 'ingredient' => 'title',
                    'quantity' => 'amount', 'qty' => 'amount',
                    'unit' => 'denom', 'units' => 'denom', 'denominator' => 'denom',
                    'note' => 'extra', 'notes' => 'extra', 'preparation' => 'extra',
                );
                foreach ( $aliases as $alias => $canonical ) {
                    if ( isset( $ingredient[ $alias ] ) && ! isset( $ingredient[ $canonical ] ) ) {
                        $ingredient[ $canonical ] = $ingredient[ $alias ];
                    }
                    unset( $ingredient[ $alias ] );
                }
                $unknown = array_diff( array_keys( $ingredient ), array( 'title', 'amount', 'denom', 'extra' ) );
                if ( $unknown ) {
                    return new WP_Error(
                        'recipebook_rest_invalid_ingredient',
                        sprintf( __( '%1$s has unsupported field(s): %2$s. An ingredient only has title, amount, denom and extra (title is the name, amount the quantity, denom the unit).', 'recipebook' ), $ingredient_label, implode( ', ', $unknown ) ),
                        array( 'status' => 400 )
                    );
                }
                $normalized_ingredient = array();
                foreach ( array( 'title', 'amount', 'denom', 'extra' ) as $field ) {
                    $value = isset( $ingredient[ $field ] ) ? $ingredient[ $field ] : '';
                    if ( ! is_scalar( $value ) ) {
                        return new WP_Error( 'recipebook_rest_invalid_ingredient', sprintf( __( '%1$s.%2$s must be a string.', 'recipebook' ), $ingredient_label, $field ), array( 'status' => 400 ) );
                    }
                    $normalized_ingredient[ $field ] = trim( (string) $value );
                }
                if ( '' === $normalized_ingredient['title'] ) {
                    return new WP_Error(
                        'recipebook_rest_invalid_ingredient',
                        sprintf( __( '%s is missing its ingredient title (the ingredient name). Every ingredient needs a title; amount, denom and extra may be empty strings.', 'recipebook' ), $ingredient_label ),
                        array( 'status' => 400 )
                    );
                }
                $normalized_ingredients[] = $normalized_ingredient;
            }

            $normalized[] = array(
                'title'       => $title,
                'ingredients' => $normalized_ingredients,
            );
        }

        return $normalized;
    }

    /** Validate method steps; one non-empty instruction string per entry. */
    private static function normalize_steps( $steps ) {
        if ( ! is_array( $steps ) || array() === $steps ) {
            return new WP_Error(
                'recipebook_rest_invalid_steps',
                __( 'recipe.steps must be a non-empty array of instruction strings, one step per string. Do not put the method in content instead.', 'recipebook' ),
                array( 'status' => 400 )
            );
        }
        $normalized = array();
        foreach ( array_values( $steps ) as $index => $step ) {
            if ( ! is_string( $step ) || '' === trim( $step ) ) {
                return new WP_Error(
                    'recipebook_rest_invalid_steps',
                    sprintf( __( 'steps[%d] must be a non-empty instruction string. Send one plain-text instruction per array entry.', 'recipebook' ), $index ),
                    array( 'status' => 400 )
                );
            }
            $normalized[] = trim( $step );
        }
        return $normalized;
    }

    /** Validate times, normalising prep/cook/total aliases to minute keys. */
    private static function normalize_times( $times ) {
        if ( ! is_array( $times ) ) {
            return new WP_Error( 'recipebook_rest_invalid_times', __( 'recipe.times must be an object using only prepHrs, prepMins, cookHrs, cookMins, totalHrs and totalMins.', 'recipebook' ), array( 'status' => 400 ) );
        }
        $aliases = array(
            'prep' => 'prepMins', 'prep_time' => 'prepMins', 'prepTime' => 'prepMins',
            'cook' => 'cookMins', 'cook_time' => 'cookMins', 'cookTime' => 'cookMins',
            'total' => 'totalMins', 'total_time' => 'totalMins', 'totalTime' => 'totalMins',
        );
        foreach ( $aliases as $alias => $canonical ) {
            if ( isset( $times[ $alias ] ) && ! isset( $times[ $canonical ] ) ) {
                $times[ $canonical ] = $times[ $alias ];
            }
            unset( $times[ $alias ] );
        }
        $allowed = array( 'prepHrs', 'prepMins', 'cookHrs', 'cookMins', 'totalHrs', 'totalMins' );
        $unknown = array_diff( array_keys( $times ), $allowed );
        if ( $unknown ) {
            return new WP_Error(
                'recipebook_rest_invalid_times',
                sprintf( __( 'recipe.times has unsupported key(s): %1$s. Allowed keys are %2$s (for example use prepMins, not prep).', 'recipebook' ), implode( ', ', $unknown ), implode( ', ', $allowed ) ),
                array( 'status' => 400 )
            );
        }
        $normalized = array();
        foreach ( $times as $field => $value ) {
            if ( ! is_numeric( $value ) || absint( $value ) != $value ) {
                return new WP_Error( 'recipebook_rest_invalid_times', sprintf( __( 'times.%s must be a non-negative whole number.', 'recipebook' ), $field ), array( 'status' => 400 ) );
            }
            $normalized[ $field ] = absint( $value );
        }
        return $normalized;
    }

    /** Validate details, normalising servings/calories aliases. */
    private static function normalize_details( $details ) {
        if ( ! is_array( $details ) ) {
            return new WP_Error( 'recipebook_rest_invalid_details', __( 'recipe.details must be an object using only cals, serves, url and difficulty.', 'recipebook' ), array( 'status' => 400 ) );
        }
        $aliases = array(
            'servings' => 'serves', 'serving' => 'serves',
            'calories' => 'cals', 'kcal' => 'cals',
        );
        foreach ( $aliases as $alias => $canonical ) {
            if ( isset( $details[ $alias ] ) && ! isset( $details[ $canonical ] ) ) {
                $details[ $canonical ] = $details[ $alias ];
            }
            unset( $details[ $alias ] );
        }
        $allowed = array( 'cals', 'serves', 'url', 'difficulty' );
        $unknown = array_diff( array_keys( $details ), $allowed );
        if ( $unknown ) {
            return new WP_Error(
                'recipebook_rest_invalid_details',
                sprintf( __( 'recipe.details has unsupported key(s): %1$s. Allowed keys are %2$s (for example use serves, not servings).', 'recipebook' ), implode( ', ', $unknown ), implode( ', ', $allowed ) ),
                array( 'status' => 400 )
            );
        }
        $normalized = array();
        foreach ( $details as $field => $value ) {
            if ( 'cals' === $field || 'serves' === $field ) {
                if ( '' === $value ) {
                    $normalized[ $field ] = '';
                } elseif ( ! is_numeric( $value ) || absint( $value ) != $value ) {
                    return new WP_Error( 'recipebook_rest_invalid_details', sprintf( __( 'details.%s must be a non-negative whole number.', 'recipebook' ), $field ), array( 'status' => 400 ) );
                } else {
                    $normalized[ $field ] = absint( $value );
                }
            } else {
                if ( ! is_scalar( $value ) ) {
                    return new WP_Error( 'recipebook_rest_invalid_details', sprintf( __( 'details.%s must be a string.', 'recipebook' ), $field ), array( 'status' => 400 ) );
                }
                $normalized[ $field ] = trim( (string) $value );
            }
        }
        return $normalized;
    }

    /** Format the full recipe response used by create, read and update. */
    private static function recipe_response( $post_id, $status_code ) {
        $post = get_post( $post_id );
        if ( ! $post || 'recipes' !== $post->post_type ) {
            return new WP_Error( 'recipebook_rest_recipe_missing', __( 'The recipe could not be found.', 'recipebook' ), array( 'status' => 500 ) );
        }

        $components = array();
        foreach ( (array) get_post_meta( $post_id, '_rb_recipe_components', false ) as $component_json ) {
            $component = is_string( $component_json ) ? json_decode( $component_json, true ) : null;
            if ( is_array( $component ) ) {
                $components[] = array(
                    'title' => isset( $component['title'] ) ? (string) $component['title'] : '',
                    'ingredients' => isset( $component['ingredients'] ) && is_array( $component['ingredients'] ) ? $component['ingredients'] : array(),
                );
            }
        }

        $times = json_decode( (string) get_post_meta( $post_id, '_rb_recipe_times', true ), true );
        $details = json_decode( (string) get_post_meta( $post_id, '_rb_recipe_details', true ), true );
        $gallery_ids = array_filter( array_map( 'absint', (array) get_post_meta( $post_id, 'gallery_images', true ) ), function ( $id ) {
            return $id && 'attachment' === get_post_type( $id ) && wp_attachment_is_image( $id );
        } );
        $featured_media = absint( get_post_thumbnail_id( $post_id ) );
        if ( $featured_media && ( 'attachment' !== get_post_type( $featured_media ) || ! wp_attachment_is_image( $featured_media ) ) ) {
            $featured_media = 0;
        }

        $taxonomies = array();
        foreach ( array( 'mealtime', 'cuisine' ) as $taxonomy ) {
            $term_ids = wp_get_object_terms( $post_id, $taxonomy, array( 'fields' => 'ids' ) );
            $taxonomies[ $taxonomy ] = is_wp_error( $term_ids ) ? array() : array_map( 'absint', $term_ids );
        }

        return new WP_REST_Response( array(
            'id'             => absint( $post_id ),
            'title'          => get_the_title( $post_id ),
            'status'         => $post->post_status,
            'link'           => get_permalink( $post_id ),
            'content'        => $post->post_content,
            'excerpt'        => $post->post_excerpt,
            'featured_media' => $featured_media,
            'gallery_ids'    => array_values( $gallery_ids ),
            'recipe'         => array(
                'components'        => $components,
                'steps'             => array_values( (array) get_post_meta( $post_id, '_rb_recipe_steps', false ) ),
                'notes'             => (string) get_post_meta( $post_id, '_rb_recipe_notes', true ),
                'times'             => is_array( $times ) ? $times : array( 'prepHrs' => '', 'prepMins' => '', 'cookHrs' => '', 'cookMins' => '', 'totalHrs' => '', 'totalMins' => '' ),
                'details'           => is_array( $details ) ? $details : array( 'cals' => '', 'serves' => '', 'url' => '', 'difficulty' => '' ),
                'nutrition_titles'  => array_values( (array) get_post_meta( $post_id, '_rb_nut_titles', true ) ),
                'nutrition_amounts' => array_values( (array) get_post_meta( $post_id, '_rb_nut_amounts', true ) ),
                'taxonomies'        => $taxonomies,
            ),
        ), $status_code );
    }
}

add_action( 'rest_api_init', array( 'RecipeBook_REST_Controller', 'register_routes' ) );

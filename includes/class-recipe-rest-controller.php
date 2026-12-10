<?php
/**
 * Authenticated REST API for creating and reading Open Book Recipes.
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

        return rest_ensure_response( array(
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
        ) );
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

        $recipe = isset( $params['recipe'] ) ? $params['recipe'] : null;
        if ( ! is_array( $recipe ) ) {
            return new WP_Error( 'recipebook_rest_invalid_recipe', __( 'The recipe field must be a JSON object.', 'recipebook' ), array( 'status' => 400 ) );
        }

        $allowed_recipe_keys = array( 'components', 'steps', 'notes', 'times', 'details', 'nutrition_titles', 'nutrition_amounts', 'gallery_ids', 'featured_media', 'taxonomies' );
        $unknown_keys = array_diff( array_keys( $recipe ), $allowed_recipe_keys );
        if ( $unknown_keys ) {
            return new WP_Error( 'recipebook_rest_unknown_recipe_fields', __( 'The recipe contains unsupported fields.', 'recipebook' ), array( 'status' => 400, 'fields' => array_values( $unknown_keys ) ) );
        }

        $recipe_data = array(
            'components'        => isset( $recipe['components'] ) ? $recipe['components'] : array(),
            'steps'             => isset( $recipe['steps'] ) ? $recipe['steps'] : array(),
            'notes'             => isset( $recipe['notes'] ) ? $recipe['notes'] : '',
            'times'             => isset( $recipe['times'] ) ? $recipe['times'] : array(),
            'details'           => isset( $recipe['details'] ) ? $recipe['details'] : array(),
            'nutrition_titles'  => isset( $recipe['nutrition_titles'] ) ? $recipe['nutrition_titles'] : array(),
            'nutrition_amounts' => isset( $recipe['nutrition_amounts'] ) ? $recipe['nutrition_amounts'] : array(),
            'gallery_ids'       => isset( $recipe['gallery_ids'] ) ? $recipe['gallery_ids'] : array(),
        );

        foreach ( array( 'components', 'steps', 'times', 'details', 'nutrition_titles', 'nutrition_amounts', 'gallery_ids' ) as $array_key ) {
            if ( ! is_array( $recipe_data[ $array_key ] ) ) {
                return new WP_Error( 'recipebook_rest_invalid_' . $array_key, sprintf( __( 'recipe.%s must be an array or object.', 'recipebook' ), $array_key ), array( 'status' => 400 ) );
            }
        }
        if ( ! is_scalar( $recipe_data['notes'] ) ) {
            return new WP_Error( 'recipebook_rest_invalid_notes', __( 'recipe.notes must be text.', 'recipebook' ), array( 'status' => 400 ) );
        }

        if ( isset( $recipe['featured_media'] ) ) {
            if ( ! is_numeric( $recipe['featured_media'] ) || absint( $recipe['featured_media'] ) != $recipe['featured_media'] ) {
                return new WP_Error( 'recipebook_rest_invalid_featured_media', __( 'featured_media must be an image attachment ID.', 'recipebook' ), array( 'status' => 400 ) );
            }
            $featured_media = absint( $recipe['featured_media'] );
            $media_error = self::validate_media_permission( $featured_media );
            if ( is_wp_error( $media_error ) ) {
                return $media_error;
            }
            $recipe_data['featured_media'] = $featured_media;
        }

        foreach ( $recipe_data['gallery_ids'] as $attachment_id ) {
            if ( ! is_numeric( $attachment_id ) || absint( $attachment_id ) != $attachment_id ) {
                return new WP_Error( 'recipebook_rest_invalid_gallery_ids', __( 'gallery_ids must contain image attachment IDs.', 'recipebook' ), array( 'status' => 400 ) );
            }
            $media_error = self::validate_media_permission( absint( $attachment_id ) );
            if ( is_wp_error( $media_error ) ) {
                return $media_error;
            }
        }

        if ( isset( $recipe['taxonomies'] ) ) {
            $taxonomies = self::resolve_taxonomies( $recipe['taxonomies'] );
            if ( is_wp_error( $taxonomies ) ) {
                return $taxonomies;
            }
            $recipe_data['taxonomies'] = $taxonomies;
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

    /** Format a consistent REST response. */
    private static function recipe_response( $post_id, $status_code ) {
        $post = get_post( $post_id );
        if ( ! $post || 'recipes' !== $post->post_type ) {
            return new WP_Error( 'recipebook_rest_recipe_missing', __( 'The created recipe could not be found.', 'recipebook' ), array( 'status' => 500 ) );
        }

        return new WP_REST_Response( array(
            'id'             => absint( $post_id ),
            'title'          => get_the_title( $post_id ),
            'status'         => $post->post_status,
            'link'           => get_permalink( $post_id ),
            'featured_media' => absint( get_post_thumbnail_id( $post_id ) ),
            'gallery_ids'    => array_map( 'absint', (array) get_post_meta( $post_id, 'gallery_images', true ) ),
        ), $status_code );
    }
}

add_action( 'rest_api_init', array( 'RecipeBook_REST_Controller', 'register_routes' ) );

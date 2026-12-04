<?php
/**
 * Shared recipe persistence for the admin editor and future integrations.
 *
 * The service owns the plugin's legacy metadata format. Callers should pass
 * normalized recipe data and must handle authentication/capability checks.
 */

defined( 'ABSPATH' ) || exit;

class RecipeBook_Recipe_Service {

    /**
     * Create a recipe post and persist its recipe data.
     *
     * @param array $post_data    WordPress post fields.
     * @param array $recipe_data  Normalized recipe fields.
     * @return int|WP_Error
     */
    public static function create( $post_data, $recipe_data ) {
        $post_data = wp_parse_args( $post_data, array(
            'post_type'    => 'recipes',
            'post_status'  => 'draft',
            'post_title'   => '',
            'post_content' => '',
            'post_excerpt' => '',
        ) );

        if ( 'recipes' !== $post_data['post_type'] || '' === trim( (string) $post_data['post_title'] ) ) {
            return new WP_Error( 'recipebook_invalid_post', __( 'A recipe title is required.', 'recipebook' ) );
        }

        $post_data['post_title'] = sanitize_text_field( $post_data['post_title'] );
        $post_data['post_content'] = wp_kses_post( $post_data['post_content'] );
        $post_data['post_excerpt'] = sanitize_textarea_field( $post_data['post_excerpt'] );
        $post_data['post_status'] = sanitize_key( $post_data['post_status'] );

        $post_id = wp_insert_post( wp_slash( $post_data ), true );
        if ( is_wp_error( $post_id ) ) {
            return $post_id;
        }

        $saved = self::save( $post_id, $recipe_data );
        if ( is_wp_error( $saved ) ) {
            wp_delete_post( $post_id, true );
            return $saved;
        }

        return $post_id;
    }

    /**
     * Update an existing recipe post and its recipe data.
     *
     * @param int   $post_id
     * @param array $post_data
     * @param array $recipe_data
     * @return int|WP_Error
     */
    public static function update( $post_id, $post_data, $recipe_data ) {
        $post = get_post( $post_id );
        if ( ! $post || 'recipes' !== $post->post_type ) {
            return new WP_Error( 'recipebook_invalid_recipe', __( 'The requested recipe does not exist.', 'recipebook' ) );
        }

        $post_data['ID'] = absint( $post_id );
        $post_data['post_type'] = 'recipes';
        $updated = wp_update_post( wp_slash( $post_data ), true );
        if ( is_wp_error( $updated ) ) {
            return $updated;
        }

        $saved = self::save( $post_id, $recipe_data );
        return is_wp_error( $saved ) ? $saved : absint( $post_id );
    }

    /**
     * Persist normalized recipe metadata using the existing storage schema.
     *
     * Expected keys: components, steps, notes, times, details, nutrition_titles,
     * nutrition_amounts, gallery_ids and featured_media.
     *
     * @param int   $post_id
     * @param array $data
     * @return true|WP_Error
     */
    public static function save( $post_id, $data ) {
        $post = get_post( $post_id );
        if ( ! $post || 'recipes' !== $post->post_type || ! is_array( $data ) ) {
            return new WP_Error( 'recipebook_invalid_recipe_data', __( 'Invalid recipe or recipe data.', 'recipebook' ) );
        }

        // Validate the complete payload before changing any existing metadata.
        foreach ( array( 'components', 'steps', 'times', 'details', 'nutrition_titles', 'nutrition_amounts', 'gallery_ids' ) as $array_key ) {
            if ( array_key_exists( $array_key, $data ) && ! is_array( $data[ $array_key ] ) ) {
                return new WP_Error( 'recipebook_invalid_' . $array_key, __( 'Invalid recipe data structure.', 'recipebook' ) );
            }
        }
        if ( isset( $data['components'] ) ) {
            foreach ( $data['components'] as $component ) {
                if ( ! is_array( $component ) || ( isset( $component['ingredients'] ) && ! is_array( $component['ingredients'] ) ) ) {
                    return new WP_Error( 'recipebook_invalid_components', __( 'Each recipe component must contain an ingredients array.', 'recipebook' ) );
                }
                if ( isset( $component['title'] ) && ! is_scalar( $component['title'] ) ) {
                    return new WP_Error( 'recipebook_invalid_component_title', __( 'Component titles must be text.', 'recipebook' ) );
                }
                if ( isset( $component['ingredients'] ) ) {
                    foreach ( $component['ingredients'] as $ingredient ) {
                        if ( ! is_array( $ingredient ) ) {
                            return new WP_Error( 'recipebook_invalid_ingredient', __( 'Each ingredient must be an object.', 'recipebook' ) );
                        }
                        foreach ( array( 'title', 'amount', 'denom', 'extra' ) as $field ) {
                            if ( isset( $ingredient[ $field ] ) && ! is_scalar( $ingredient[ $field ] ) ) {
                                return new WP_Error( 'recipebook_invalid_ingredient_field', __( 'Ingredient fields must be text.', 'recipebook' ) );
                            }
                        }
                    }
                }
            }
        }
        if ( isset( $data['steps'] ) ) {
            foreach ( $data['steps'] as $step ) {
                if ( ! is_scalar( $step ) ) {
                    return new WP_Error( 'recipebook_invalid_step', __( 'Each recipe step must be text.', 'recipebook' ) );
                }
            }
        }
        if ( array_key_exists( 'notes', $data ) && ! is_scalar( $data['notes'] ) ) {
            return new WP_Error( 'recipebook_invalid_notes', __( 'Recipe notes must be text.', 'recipebook' ) );
        }
        if ( isset( $data['times'] ) ) {
            foreach ( $data['times'] as $value ) {
                if ( ! is_scalar( $value ) ) {
                    return new WP_Error( 'recipebook_invalid_times', __( 'Recipe time values must be numeric.', 'recipebook' ) );
                }
            }
        }
        if ( isset( $data['details'] ) ) {
            foreach ( $data['details'] as $value ) {
                if ( ! is_scalar( $value ) ) {
                    return new WP_Error( 'recipebook_invalid_details', __( 'Recipe detail values must be text or numeric.', 'recipebook' ) );
                }
            }
        }
        foreach ( array( 'nutrition_titles', 'nutrition_amounts' ) as $nutrition_key ) {
            if ( isset( $data[ $nutrition_key ] ) ) {
                foreach ( $data[ $nutrition_key ] as $value ) {
                    if ( ! is_scalar( $value ) ) {
                        return new WP_Error( 'recipebook_invalid_nutrition', __( 'Nutrition values must be text.', 'recipebook' ) );
                    }
                }
            }
        }
        if ( isset( $data['taxonomies'] ) && ! is_array( $data['taxonomies'] ) ) {
            return new WP_Error( 'recipebook_invalid_taxonomies', __( 'Recipe taxonomies must be an object.', 'recipebook' ) );
        }
        if ( isset( $data['taxonomies'] ) ) {
            foreach ( array( 'mealtime', 'cuisine' ) as $taxonomy ) {
                if ( isset( $data['taxonomies'][ $taxonomy ] ) && ! taxonomy_exists( $taxonomy ) ) {
                    return new WP_Error( 'recipebook_invalid_taxonomy', __( 'A requested recipe taxonomy is unavailable.', 'recipebook' ) );
                }
                if ( isset( $data['taxonomies'][ $taxonomy ] ) ) {
                    foreach ( (array) $data['taxonomies'][ $taxonomy ] as $term ) {
                        if ( ! is_scalar( $term ) ) {
                            return new WP_Error( 'recipebook_invalid_taxonomy_term', __( 'Taxonomy terms must be text or IDs.', 'recipebook' ) );
                        }
                    }
                }
            }
        }
        if ( isset( $data['gallery_ids'] ) ) {
            foreach ( $data['gallery_ids'] as $attachment_id ) {
                $attachment_id = absint( $attachment_id );
                if ( $attachment_id && ( 'attachment' !== get_post_type( $attachment_id ) || ! wp_attachment_is_image( $attachment_id ) ) ) {
                    return new WP_Error( 'recipebook_invalid_gallery_image', __( 'Every gallery item must be an image attachment.', 'recipebook' ) );
                }
            }
        }
        if ( isset( $data['featured_media'] ) ) {
            $attachment_id = absint( $data['featured_media'] );
            if ( $attachment_id && ( 'attachment' !== get_post_type( $attachment_id ) || ! wp_attachment_is_image( $attachment_id ) ) ) {
                return new WP_Error( 'recipebook_invalid_featured_media', __( 'The featured image must be a valid image attachment.', 'recipebook' ) );
            }
        }

        if ( isset( $data['components'] ) ) {
            delete_post_meta( $post_id, '_rb_recipe_components' );
            foreach ( $data['components'] as $component ) {
                if ( ! is_array( $component ) ) {
                    continue;
                }
                $title = isset( $component['title'] ) ? sanitize_text_field( $component['title'] ) : '';
                $ingredients = isset( $component['ingredients'] ) && is_array( $component['ingredients'] )
                    ? $component['ingredients'] : array();
                $normalized_ingredients = array();

                foreach ( $ingredients as $ingredient ) {
                    if ( ! is_array( $ingredient ) ) {
                        continue;
                    }
                    $name = isset( $ingredient['title'] ) ? sanitize_text_field( $ingredient['title'] ) : '';
                    if ( '' === $name ) {
                        continue;
                    }
                    $normalized_ingredients[] = array(
                        'title'  => $name,
                        'amount' => isset( $ingredient['amount'] ) ? sanitize_text_field( $ingredient['amount'] ) : '',
                        'denom'  => isset( $ingredient['denom'] ) ? sanitize_text_field( $ingredient['denom'] ) : '',
                        'extra'  => isset( $ingredient['extra'] ) ? sanitize_text_field( $ingredient['extra'] ) : '',
                    );
                }

                add_post_meta( $post_id, '_rb_recipe_components', wp_json_encode( array(
                    'title'       => $title,
                    'ingredients' => $normalized_ingredients,
                ) ), false );
            }
        }

        if ( isset( $data['steps'] ) ) {
            delete_post_meta( $post_id, '_rb_recipe_steps' );
            foreach ( $data['steps'] as $step ) {
                $step = sanitize_textarea_field( $step );
                if ( '' !== $step ) {
                    add_post_meta( $post_id, '_rb_recipe_steps', $step, false );
                }
            }
        }

        if ( array_key_exists( 'notes', $data ) ) {
            update_post_meta( $post_id, '_rb_recipe_notes', sanitize_textarea_field( $data['notes'] ) );
        }

        if ( isset( $data['times'] ) ) {
            $time_fields = array( 'prepHrs', 'prepMins', 'cookHrs', 'cookMins', 'totalHrs', 'totalMins' );
            $times = array();
            foreach ( $time_fields as $field ) {
                $value = isset( $data['times'][ $field ] ) ? $data['times'][ $field ] : '';
                $times[ $field ] = '' === $value ? '' : absint( $value );
            }
            update_post_meta( $post_id, '_rb_recipe_times', wp_json_encode( $times ) );
        }

        if ( isset( $data['details'] ) ) {
            $details = array(
                'cals'       => isset( $data['details']['cals'] ) && '' !== $data['details']['cals'] ? absint( $data['details']['cals'] ) : '',
                'serves'     => isset( $data['details']['serves'] ) && '' !== $data['details']['serves'] ? absint( $data['details']['serves'] ) : '',
                'url'        => isset( $data['details']['url'] ) ? esc_url_raw( $data['details']['url'] ) : '',
                'difficulty' => isset( $data['details']['difficulty'] ) ? sanitize_text_field( $data['details']['difficulty'] ) : '',
            );
            update_post_meta( $post_id, '_rb_recipe_details', wp_json_encode( $details ) );
            update_post_meta( $post_id, '_rb_recipe_difficulty', $details['difficulty'] );
        }

        if ( isset( $data['nutrition_titles'] ) ) {
            update_post_meta( $post_id, '_rb_nut_titles', array_map( 'sanitize_text_field', (array) $data['nutrition_titles'] ) );
        }
        if ( isset( $data['nutrition_amounts'] ) ) {
            update_post_meta( $post_id, '_rb_nut_amounts', array_map( 'sanitize_text_field', (array) $data['nutrition_amounts'] ) );
        }

        if ( isset( $data['gallery_ids'] ) ) {
            $gallery_result = self::save_gallery( $post_id, $data['gallery_ids'] );
            if ( is_wp_error( $gallery_result ) ) {
                return $gallery_result;
            }
        }

        if ( isset( $data['featured_media'] ) ) {
            $attachment_id = absint( $data['featured_media'] );
            if ( $attachment_id && 'attachment' === get_post_type( $attachment_id ) && wp_attachment_is_image( $attachment_id ) ) {
                set_post_thumbnail( $post_id, $attachment_id );
            } elseif ( 0 === $attachment_id ) {
                delete_post_thumbnail( $post_id );
            } else {
                return new WP_Error( 'recipebook_invalid_featured_media', __( 'The featured image must be a valid image attachment.', 'recipebook' ) );
            }
        }

        if ( isset( $data['taxonomies'] ) && is_array( $data['taxonomies'] ) ) {
            foreach ( array( 'mealtime', 'cuisine' ) as $taxonomy ) {
                if ( isset( $data['taxonomies'][ $taxonomy ] ) ) {
                    $terms = wp_set_object_terms( $post_id, array_map( 'sanitize_text_field', (array) $data['taxonomies'][ $taxonomy ] ), $taxonomy );
                    if ( is_wp_error( $terms ) ) {
                        return $terms;
                    }
                }
            }
        }

        return true;
    }

    /**
     * Save the recipe gallery after validating every attachment ID.
     *
     * @param int   $post_id
     * @param array $attachment_ids
     * @return true|WP_Error
     */
    public static function save_gallery( $post_id, $attachment_ids ) {
        $post = get_post( $post_id );
        if ( ! $post || 'recipes' !== $post->post_type || ! is_array( $attachment_ids ) ) {
            return new WP_Error( 'recipebook_invalid_gallery', __( 'Invalid recipe gallery.', 'recipebook' ) );
        }

        $gallery = array();
        foreach ( $attachment_ids as $attachment_id ) {
            $attachment_id = absint( $attachment_id );
            if ( ! $attachment_id ) {
                continue;
            }
            if ( 'attachment' !== get_post_type( $attachment_id ) || ! wp_attachment_is_image( $attachment_id ) ) {
                return new WP_Error( 'recipebook_invalid_gallery_image', __( 'Every gallery item must be an image attachment.', 'recipebook' ) );
            }
            $gallery[] = $attachment_id;
        }

        update_post_meta( $post_id, 'gallery_images', array_values( array_unique( $gallery ) ) );
        return true;
    }

    /**
     * Convert the existing admin form fields into the service's normalized shape.
     *
     * @param array $post_data Unslashed form data.
     * @return array
     */
    public static function from_admin_post( $post_data ) {
        $components = array();
        $posted_components = isset( $post_data['rb_components'] ) && is_array( $post_data['rb_components'] )
            ? $post_data['rb_components'] : array();

        foreach ( $posted_components as $key => $title ) {
            $key = sanitize_key( (string) $key );
            $prefix = 'rb_component' . $key . '_';
            $names = isset( $post_data[ $prefix . 'rb_ingredient_name' ] ) && is_array( $post_data[ $prefix . 'rb_ingredient_name' ] )
                ? $post_data[ $prefix . 'rb_ingredient_name' ] : array();
            $amounts = isset( $post_data[ $prefix . 'rb_ingredient_amount' ] ) && is_array( $post_data[ $prefix . 'rb_ingredient_amount' ] )
                ? $post_data[ $prefix . 'rb_ingredient_amount' ] : array();
            $denoms = isset( $post_data[ $prefix . 'rb_ingredient_denominator' ] ) && is_array( $post_data[ $prefix . 'rb_ingredient_denominator' ] )
                ? $post_data[ $prefix . 'rb_ingredient_denominator' ] : array();
            $extras = isset( $post_data[ $prefix . 'rb_ingredient_extra' ] ) && is_array( $post_data[ $prefix . 'rb_ingredient_extra' ] )
                ? $post_data[ $prefix . 'rb_ingredient_extra' ] : array();

            $component = array(
                'title'       => sanitize_text_field( $title ),
                'ingredients' => array(),
            );
            foreach ( $names as $index => $name ) {
                $name = sanitize_text_field( $name );
                if ( '' === $name ) {
                    continue;
                }
                $amount = isset( $amounts[ $index ] ) ? sanitize_text_field( $amounts[ $index ] ) : '';
                if ( function_exists( 'recipebook_amount_fraction_convert' ) ) {
                    $amount = recipebook_amount_fraction_convert( $amount );
                }
                $component['ingredients'][] = array(
                    'title'  => $name,
                    'amount' => $amount,
                    'denom'  => isset( $denoms[ $index ] ) ? sanitize_text_field( $denoms[ $index ] ) : '',
                    'extra'  => isset( $extras[ $index ] ) ? sanitize_text_field( $extras[ $index ] ) : '',
                );
            }
            $components[] = $component;
        }

        $times = array();
        $time_fields = array(
            'prepHrs' => 'rb_prep_hrs',
            'prepMins' => 'rb_prep_mins',
            'cookHrs' => 'rb_cook_hrs',
            'cookMins' => 'rb_cook_mins',
            'totalHrs' => 'rb_total_hrs',
            'totalMins' => 'rb_total_mins',
        );
        foreach ( $time_fields as $field => $input_name ) {
            $value = isset( $post_data[ $input_name ] ) ? $post_data[ $input_name ] : '';
            $times[ $field ] = '' === $value ? '' : absint( $value );
        }

        return array(
            'components' => $components,
            'steps' => isset( $post_data['rb_steps'] ) && is_array( $post_data['rb_steps'] ) ? $post_data['rb_steps'] : array(),
            'notes' => isset( $post_data['rb_notes'] ) ? $post_data['rb_notes'] : '',
            'times' => $times,
            'details' => array(
                'cals' => isset( $post_data['rb_d_calories'] ) ? $post_data['rb_d_calories'] : '',
                'serves' => isset( $post_data['rb_d_serves'] ) ? $post_data['rb_d_serves'] : '',
                'url' => isset( $post_data['rb_d_url'] ) ? $post_data['rb_d_url'] : '',
                'difficulty' => isset( $post_data['rb_d_difficulty'] ) ? $post_data['rb_d_difficulty'] : '',
            ),
            'nutrition_titles' => isset( $post_data['rb_n_t'] ) && is_array( $post_data['rb_n_t'] ) ? $post_data['rb_n_t'] : array(),
            'nutrition_amounts' => isset( $post_data['rb_n_a'] ) && is_array( $post_data['rb_n_a'] ) ? $post_data['rb_n_a'] : array(),
        );
    }
}

<?php
/**
 * Abilities API Registration
 *
 * Registers the AI Content Builder ability category and abilities on WordPress 6.9+.
 *
 * @package AI_Content_Builder
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers the ability category for AI Content Builder.
 *
 * Called on the wp_abilities_api_categories_init hook. This category organizes
 * all content-generation abilities provided by the plugin.
 *
 * @return void
 */
function aicb_register_ability_category(): void {
	// Bail if the Abilities API is not available (requires WordPress 6.9+).
	if ( ! function_exists( 'wp_register_ability_category' ) ) {
		return;
	}

	wp_register_ability_category(
		'content-generation',
		array(
			'label'       => 'Content Generation',
			'description' => 'AI-powered content transformation and structuring abilities',
		)
	);
}
add_action( 'wp_abilities_api_categories_init', 'aicb_register_ability_category' );

/**
 * Converts normalized structured content into Gutenberg blocks.
 *
 * Transforms a title and section array into an array of block objects compatible
 * with wp.blocks.createBlock() and wp.data.dispatch('core/block-editor').insertBlocks().
 *
 * @param string $title The post title.
 * @param array  $sections Array of {heading, level, paragraphs[], bullet_points[]}.
 * @return array Array of Gutenberg block objects.
 */
function aicb_sections_to_blocks( string $title, array $sections ): array {
	$blocks = array();

	// Add title as a Heading block (level 2) if present.
	if ( '' !== $title ) {
		$blocks[] = array(
			'name'       => 'core/heading',
			'attributes' => array(
				'content' => $title,
				'level'   => 2,
			),
		);
	}

	// Convert each section into heading + paragraphs + optional list.
	foreach ( $sections as $section ) {
		if ( ! is_array( $section ) ) {
			continue;
		}

		// Section heading.
		$heading = isset( $section['heading'] ) ? trim( (string) $section['heading'] ) : '';
		$level   = isset( $section['level'] ) ? absint( $section['level'] ) : 2;

		if ( '' !== $heading ) {
			$blocks[] = array(
				'name'       => 'core/heading',
				'attributes' => array(
					'content' => $heading,
					'level'   => ( 3 === $level ) ? 3 : 2,
				),
			);
		}

		// Section paragraphs.
		if ( isset( $section['paragraphs'] ) && is_array( $section['paragraphs'] ) ) {
			foreach ( $section['paragraphs'] as $paragraph ) {
				$clean = trim( (string) $paragraph );
				if ( '' !== $clean ) {
					$blocks[] = array(
						'name'       => 'core/paragraph',
						'attributes' => array(
							'content' => $clean,
						),
					);
				}
			}
		}

		// Section bullet points as a list block.
		if ( isset( $section['bullet_points'] ) && is_array( $section['bullet_points'] ) ) {
			$bullet_items_html = '';

			foreach ( $section['bullet_points'] as $bullet_point ) {
				$clean_bullet = trim( sanitize_text_field( (string) $bullet_point ) );
				if ( '' === $clean_bullet ) {
					continue;
				}

				// core/list expects HTML in the `values` attribute.
				$bullet_items_html .= '<li>' . esc_html( $clean_bullet ) . '</li>';
			}

			if ( '' !== $bullet_items_html ) {
				$blocks[] = array(
					'name'       => 'core/list',
					'attributes' => array(
						'values' => '<ul>' . $bullet_items_html . '</ul>',
					),
				);
			}
		}
	}

	return $blocks;
}

/**
 * Handles the json-to-gutenberg-blocks ability callback.
 *
 * Validates input, normalizes structured content, converts to Gutenberg blocks,
 * and returns the block array.
 *
 * @param array $args Ability arguments: {title, sections}.
 * @return array|WP_Error Array of blocks on success, WP_Error on failure.
 */
function aicb_json_to_gutenberg_blocks_callback( array $args ) {
	// Validate required fields.
	if ( ! isset( $args['title'], $args['sections'] ) ) {
		return new \WP_Error(
			'invalid_input',
			'Missing required fields: title, sections',
			array( 'status' => 400 )
		);
	}

	// Normalize the input using the same logic as the custom REST endpoint.
	$normalized = aicb_normalize_structured_post(
		array(
			'title'    => $args['title'],
			'sections' => $args['sections'],
		)
	);

	// Convert to Gutenberg blocks.
	$blocks = aicb_sections_to_blocks( $normalized['title'], $normalized['sections'] );

	return $blocks;
}

/**
 * Normalizes AI output into a predictable title+sections shape.
 *
 * Extracted from the main plugin to allow reuse in Abilities API.
 *
 * @param array $structured Raw decoded AI JSON.
 * @return array{title:string,sections:array<int,array{heading:string,level:int,paragraphs:array<int,string>,bullet_points:array<int,string>}>}
 */
function aicb_normalize_structured_post( array $structured ): array {
	$title = isset( $structured['title'] )
		? sanitize_text_field( (string) $structured['title'] )
		: '';

	$sections = array();

	if ( isset( $structured['sections'] ) && is_array( $structured['sections'] ) ) {
		foreach ( $structured['sections'] as $section ) {
			if ( ! is_array( $section ) ) {
				continue;
			}

			$heading = isset( $section['heading'] )
				? sanitize_text_field( (string) $section['heading'] )
				: '';

			$level = isset( $section['level'] ) && 3 === absint( $section['level'] )
				? 3
				: 2;

			$paragraphs = array();
			if ( isset( $section['paragraphs'] ) && is_array( $section['paragraphs'] ) ) {
				foreach ( $section['paragraphs'] as $paragraph ) {
					$clean_paragraph = trim( sanitize_textarea_field( (string) $paragraph ) );
					if ( '' !== $clean_paragraph ) {
						$paragraphs[] = $clean_paragraph;
					}
				}
			}

			$bullet_points = array();
			if ( isset( $section['bullet_points'] ) && is_array( $section['bullet_points'] ) ) {
				foreach ( $section['bullet_points'] as $bullet_point ) {
					$clean_bullet_point = trim( sanitize_text_field( (string) $bullet_point ) );
					if ( '' !== $clean_bullet_point ) {
						$bullet_points[] = $clean_bullet_point;
					}
				}
			}

			if ( '' === $heading && empty( $paragraphs ) && empty( $bullet_points ) ) {
				continue;
			}

			$sections[] = array(
				'heading'       => $heading,
				'level'         => $level,
				'paragraphs'    => $paragraphs,
				'bullet_points' => $bullet_points,
			);
		}
	}

	return array(
		'title'    => $title,
		'sections' => $sections,
	);
}

/**
 * Registers the json-to-gutenberg-blocks ability.
 *
 * Called on the wp_abilities_api_init hook. This ability exposes the structured
 * content → Gutenberg blocks conversion as a registrable WordPress ability.
 *
 * @return void
 */
function aicb_register_json_to_gutenberg_blocks_ability(): void {
	// Bail if the Abilities API is not available (requires WordPress 6.9+).
	if ( ! function_exists( 'wp_register_ability' ) ) {
		return;
	}

	// Input contract accepted by the ability runtime.
	$input_schema = array(
		'type'       => 'object',
		'properties' => array(
			'title'    => array( 'type' => 'string' ),
			'sections' => array(
				'type'  => 'array',
				'items' => array(
					'type'       => 'object',
					'properties' => array(
						'heading'       => array( 'type' => 'string' ),
						'level'         => array( 'type' => 'integer' ),
						'paragraphs'    => array(
							'type'  => 'array',
							'items' => array( 'type' => 'string' ),
						),
						'bullet_points' => array(
							'type'  => 'array',
							'items' => array( 'type' => 'string' ),
						),
					),
					'required' => array( 'heading', 'level', 'paragraphs' ),
				),
			),
		),
		'required'   => array( 'title', 'sections' ),
	);

	// Output contract returned by the ability runtime.
	// Each item is a Gutenberg block-like object.
	$output_schema = array(
		'type'  => 'array',
		'items' => array(
			'type'       => 'object',
			'properties' => array(
				'name'       => array( 'type' => 'string' ),
				'attributes' => array( 'type' => 'object' ),
				'innerBlocks' => array(
					'type'  => 'array',
					'items' => array( 'type' => 'object' ),
				),
			),
		),
	);

	// Register ability in the centralized WordPress registry.
	wp_register_ability(
		'ai-content-builder/json-to-gutenberg-blocks',
		array(
			'category'            => 'content-generation',
			'title'               => 'JSON to Gutenberg Blocks',
			'description'         => 'Converts AI-generated structured JSON content into Gutenberg-compatible block objects.',
			'input_schema'        => $input_schema,
			'output_schema'       => $output_schema,
			'execute_callback'    => 'aicb_json_to_gutenberg_blocks_callback',
			'permission_callback' => static function (): bool {
				return current_user_can( 'edit_posts' );
			},
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array(
					'readonly'     => true,
					'destructive'  => false,
					'idempotent'   => true,
					'instructions' => 'Transforms structured content (title + sections with headings, paragraphs, and bullet points) into Gutenberg block objects.',
				),
			),
		)
	);
}
add_action( 'wp_abilities_api_init', 'aicb_register_json_to_gutenberg_blocks_ability' );

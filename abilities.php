<?php
/**
 * Abilities API Registration
 *
 * Registers the AI Content Builder New ability category and abilities on WordPress 6.9+.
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
 * all content-generation abilities provided by AI Content Builder New.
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
 * Gets the output language based on the site's default language setting.
 *
 * Maps WordPress locale codes to readable language names for AI prompts.
 *
 * @return string The output language (e.g., 'American English', 'Spanish', 'French').
 */
function aicb_get_output_language(): string {
	$locale = get_locale();
	
	// Map common locales to language names
	$language_map = array(
		// English variants
		'en_US' => 'American English',
		'en_GB' => 'British English',
		'en_AU' => 'Australian English',
		'en_CA' => 'Canadian English',
		'en_NZ' => 'New Zealand English',
		'en_ZA' => 'South African English',
		'en_IE' => 'Irish English',
		// Spanish variants
		'es_ES' => 'Spanish (Spain)',
		'es_MX' => 'Spanish (Mexico)',
		'es_AR' => 'Spanish (Argentina)',
		'es_CO' => 'Spanish (Colombia)',
		// Other languages
		'fr_FR' => 'French',
		'de_DE' => 'German',
		'it_IT' => 'Italian',
		'pt_BR' => 'Portuguese (Brazil)',
		'pt_PT' => 'Portuguese (Portugal)',
		'nl_NL' => 'Dutch',
		'ja' => 'Japanese',
		'zh_CN' => 'Simplified Chinese',
		'zh_TW' => 'Traditional Chinese',
	);
	
	// Return mapped language or extract base language from locale
	if ( isset( $language_map[ $locale ] ) ) {
		return $language_map[ $locale ];
	}
	
	// Fallback: extract base language code (e.g., 'es' from 'es_MX')
	$base_lang = substr( $locale, 0, 2 );
	$base_map = array(
		'en' => 'English',
		'es' => 'Spanish',
		'fr' => 'French',
		'de' => 'German',
		'it' => 'Italian',
		'pt' => 'Portuguese',
		'nl' => 'Dutch',
		'ja' => 'Japanese',
		'zh' => 'Chinese',
	);
	
	return $base_map[ $base_lang ] ?? 'English';
}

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

	// Title is managed as post title in the editor and not duplicated as a block.
	unset( $title );

	// Convert each section into heading + paragraphs + optional list.
	foreach ( $sections as $section ) {
		if ( ! is_array( $section ) ) {
			continue;
		}

		$heading = isset( $section['heading'] ) ? trim( (string) $section['heading'] ) : '';
		if ( '' === $heading ) {
			continue;
		}

		$paragraphs = array();
		if ( isset( $section['paragraphs'] ) && is_array( $section['paragraphs'] ) ) {
			foreach ( $section['paragraphs'] as $paragraph ) {
				$clean = trim( (string) $paragraph );
				if ( '' !== $clean ) {
					$paragraphs[] = $clean;
				}
			}
		}

		// Enforce coherent section shape: every section must include 1+ paragraphs.
		if ( empty( $paragraphs ) ) {
			continue;
		}

		$blocks[] = array(
			'name'       => 'core/heading',
			'attributes' => array(
				'content' => $heading,
				'level'   => 2,
			),
		);

		// Section paragraphs.
		foreach ( $paragraphs as $paragraph ) {
			$blocks[] = array(
				'name'       => 'core/paragraph',
				'attributes' => array(
					'content' => $paragraph,
				),
			);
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
 * Handles the audio-to-gutenberg-blocks ability callback.
 *
 * Orchestrates the full AI pipeline:
 *  1. Retrieves and validates the audio attachment.
 *  2. Transcribes the audio file using the WordPress AI Client.
 *  3. Converts the transcript into structured blog post content.
 *  4. Normalizes the output.
 *  5. Converts to Gutenberg blocks.
 *
 * @param mixed $input Ability input: either {audio_id:int} or int.
 * @return array<string,mixed>|WP_Error Structured payload on success, WP_Error on failure.
 */
function aicb_audio_to_gutenberg_blocks_callback( $input ) {
	// Validate the WordPress AI Client is available.
	if ( ! function_exists( 'wp_ai_client_prompt' ) ) {
		return new \WP_Error(
			'ai_client_unavailable',
			'WordPress AI Client is not available. This plugin requires WordPress 7.0+.',
			array( 'status' => 500 )
		);
	}

	// Respect the site-level AI kill-switch when available.
	if ( function_exists( 'wp_supports_ai' ) && ! wp_supports_ai() ) {
		return new \WP_Error(
			'ai_disabled',
			'AI support is disabled on this site.',
			array( 'status' => 403 )
		);
	}

	// Handle input: could be array {audio_id: int} or direct int.
	$audio_id = 0;
	if ( is_array( $input ) && isset( $input['audio_id'] ) ) {
		$audio_id = absint( $input['audio_id'] );
	} elseif ( is_int( $input ) ) {
		$audio_id = absint( $input );
	} elseif ( is_numeric( $input ) ) {
		$audio_id = absint( $input );
	}

	// Validate audio_id parameter.
	if ( ! $audio_id ) {
		return new \WP_Error(
			'missing_audio_id',
			'Missing or invalid required parameter: audio_id',
			array( 'status' => 400 )
		);
	}

	// Verify the ID belongs to a real media attachment.
	$attachment = get_post( $audio_id );
	if ( ! $attachment || 'attachment' !== $attachment->post_type ) {
		return new \WP_Error(
			'audio_not_found',
			'Audio attachment not found.',
			array( 'status' => 404 )
		);
	}

	// Verify it's an audio file, not an image or document.
	$mime_type = (string) get_post_mime_type( $audio_id );
	if ( 0 !== strpos( $mime_type, 'audio/' ) ) {
		return new \WP_Error(
			'invalid_audio_type',
			'Attachment must be an audio file.',
			array( 'status' => 400 )
		);
	}

	// Resolve the absolute server path of the uploaded file.
	$audio_path = get_attached_file( $audio_id );
	if ( ! $audio_path || ! file_exists( $audio_path ) ) {
		return new \WP_Error(
			'audio_path_missing',
			'Audio file path not found on server.',
			array( 'status' => 404 )
		);
	}

	// Read raw bytes — required to encode the file for the multimodal AI prompt.
	$audio_bytes = file_get_contents( $audio_path );
	if ( false === $audio_bytes ) {
		return new \WP_Error(
			'audio_read_failed',
			'Unable to read audio file.',
			array( 'status' => 500 )
		);
	}

	// Base64-encode so the binary data can be passed as a string.
	$audio_base64 = base64_encode( $audio_bytes );

	$output_language = aicb_get_output_language();

	// ── Step 1: Transcribe the uploaded audio ────────────────────────────────
	$transcription_builder = wp_ai_client_prompt(
		"Transcribe this voice note accurately into $output_language. Return plain text only."
	)
		->with_file( $audio_base64, $mime_type )
		->using_temperature( 0.1 );

	if ( ! $transcription_builder->is_supported_for_text_generation() ) {
		return new \WP_Error(
			'no_supported_model',
			'No configured AI model can process this request.',
			array( 'status' => 400 )
		);
	}

	$transcript = $transcription_builder->generate_text();
	if ( is_wp_error( $transcript ) ) {
		return $transcript;
	}

	$transcript = trim( (string) $transcript );
	if ( '' === $transcript ) {
		return new \WP_Error(
			'empty_transcript',
			'The AI provider returned an empty transcription.',
			array( 'status' => 500 )
		);
	}

	// ── Step 2: Convert transcript to structured post content ────────────────
	$schema = array(
		'type'       => 'object',
		'properties' => array(
			'title'    => array( 'type' => 'string' ),
			'sections' => array(
				'type'  => 'array',
				'items' => array(
					'type'       => 'object',
					'properties' => array(
						'heading'       => array(
							'type'      => 'string',
							'minLength' => 1,
						),
						'level'         => array( 'type' => 'integer' ),
						'paragraphs'    => array(
							'type'  => 'array',
							'minItems' => 1,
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

	$structured_json = wp_ai_client_prompt(
		"Convert the following transcript into a concise, blog-ready draft in $output_language.\n" .
		"Return JSON with a post title and body sections.\n" .
		"Each section must have: heading (non-empty string), level (2), and paragraphs (array with at least one paragraph).\n" .
		"If useful, include bullet_points (array) for short actionable lists.\n" .
		"Use short, clear headings and readable paragraph text.\n\n" .
		"Transcript:\n" . $transcript
	)
		->using_system_instruction( "You are a professional WordPress content editor. Always write in $output_language (use appropriate spelling, grammar, and conventions for that language variant)." )
		->using_temperature( 0.4 )
		->as_json_response( $schema )
		->generate_text();

	if ( is_wp_error( $structured_json ) ) {
		return $structured_json;
	}

	$structured = json_decode( (string) $structured_json, true );
	if ( ! is_array( $structured ) ) {
		return new \WP_Error(
			'invalid_ai_json',
			'Could not parse structured AI response.',
			array( 'status' => 500 )
		);
	}

	// Normalize the output.
	$normalized = aicb_normalize_structured_post( $structured );

	if ( '' === $normalized['title'] && empty( $normalized['sections'] ) ) {
		return new \WP_Error(
			'empty_structured_content',
			'The AI provider returned empty structured content.',
			array( 'status' => 500 )
		);
	}

	// Convert to Gutenberg blocks.
	$blocks = aicb_sections_to_blocks( $normalized['title'], $normalized['sections'] );

	return array(
		'title'      => $normalized['title'],
		'sections'   => $normalized['sections'],
		'blocks'     => $blocks,
		'transcript' => $transcript,
	);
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

			$level = 2;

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

			if ( '' === $heading || empty( $paragraphs ) ) {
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
 * Registers the audio-to-gutenberg-blocks ability.
 *
 * Called on the wp_abilities_api_init hook. This ability exposes the complete audio
 * transcription and content generation pipeline as a registrable WordPress ability.
 *
 * @return void
 */
function aicb_register_audio_to_gutenberg_blocks_ability(): void {
	// Bail if the Abilities API is not available (requires WordPress 6.9+).
	if ( ! function_exists( 'wp_register_ability' ) ) {
		return;
	}

	// Input contract: accepts an audio attachment ID.
	$input_schema = array(
		'type'       => 'object',
		'properties' => array(
			'audio_id' => array(
				'type'        => 'integer',
				'description' => 'The ID of the audio attachment to process and convert into Gutenberg blocks.',
			),
		),
		'required'   => array( 'audio_id' ),
	);

	// Output contract: structured payload for editor insertion.
	$output_schema = array(
		'type'       => 'object',
		'properties' => array(
			'title'      => array( 'type' => 'string' ),
			'sections'   => array(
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
				),
			),
			'blocks'     => array(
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
			),
			'transcript' => array( 'type' => 'string' ),
		),
		'required'   => array( 'title', 'sections', 'blocks', 'transcript' ),
	);

	// Register ability in the centralized WordPress registry.
	wp_register_ability(
		'ai-content-builder/audio-to-gutenberg-blocks',
		array(
			'category'            => 'content-generation',
			'label'               => 'Audio to Gutenberg Blocks',
			'description'         => 'Transcribes audio and converts the content into WordPress Gutenberg-compatible block objects.',
			'input_schema'        => $input_schema,
			'output_schema'       => $output_schema,
			'execute_callback'    => 'aicb_audio_to_gutenberg_blocks_callback',
			'permission_callback' => static function (): bool {
				return current_user_can( 'edit_posts' );
			},
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array(
					'readonly'     => false,
					'destructive'  => false,
					'idempotent'   => false,
					'instructions' => 'Processes an audio attachment: transcribes it, generates structured blog content via AI, and returns Gutenberg-ready block objects.',
				),
			),
		)
	);
}
add_action( 'wp_abilities_api_init', 'aicb_register_audio_to_gutenberg_blocks_ability' );

<?php
/**
 * Plugin Name: AI Content Builder New
 * Description: Gutenberg sidebar plugin that uploads audio and generates post content using the WordPress 7.0 AI Client.
 * Version: 1.0.0
 * Requires at least: 7.0
 * Requires PHP: 8.0
 * Author: Your Name
 * License: GPL-2.0-or-later
 * Text Domain: ai-content-builder
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Load Abilities API integration (WordPress 6.9+).
require_once plugin_dir_path( __FILE__ ) . 'abilities.php';

/**
 * Main plugin class.
 *
 * Encapsulates all registration logic — hooks, REST routes, and asset
 * enqueueing — in a single static class to keep the global namespace clean.
 * Declared final to prevent unintentional subclassing.
 */
final class AI_Content_Builder_Plugin {

	/** REST API namespace shared by all plugin routes. */
	const REST_NAMESPACE = 'ai-content-builder/v1';

	/** Path segment for the content-generation endpoint. */
	const REST_ROUTE     = '/generate';

	/**
	 * Registers all WordPress hooks required by the plugin.
	 *
	 * Called once at the bottom of the file on every request. Intentionally
	 * limited to hook registration so the class has no side-effects at load time.
	 */
	public static function init(): void {
		// Load the sidebar script only inside the block editor, not on the front end.
		add_action( 'enqueue_block_editor_assets', array( __CLASS__, 'enqueue_editor_assets' ) );

		// Register the custom REST endpoint used by the sidebar JS.
		add_action( 'rest_api_init', array( __CLASS__, 'register_rest_routes' ) );

		// Raise the HTTP timeout for AI provider API calls before any request fires.
		add_filter( 'http_request_args', array( __CLASS__, 'set_ai_request_timeout' ), 10, 2 );

		// Apply provider-specific cURL options for long-running AI requests.
		add_action( 'http_api_curl', array( __CLASS__, 'set_ai_curl_options' ), 10, 3 );
	}

	/**
	 * Extends the HTTP timeout for known AI provider endpoints.
	 *
	 * WordPress defaults to 30 s, which is not enough for large model responses
	 * (especially multimodal calls that process audio files). Only requests to
	 * the three known AI provider hostnames are affected; all other WordPress
	 * HTTP calls retain their original timeout.
	 *
	 * @param array  $args Parsed HTTP request arguments.
	 * @param string $url  The request URL.
	 * @return array
	 */
	public static function set_ai_request_timeout( array $args, string $url ): array {
		static $ai_hosts = array(
			'generativelanguage.googleapis.com', // Google Gemini
			'api.openai.com',                    // OpenAI
			'api.anthropic.com',                 // Anthropic Claude
		);

		$host = (string) wp_parse_url( $url, PHP_URL_HOST );

		if ( '' !== $host && in_array( $host, $ai_hosts, true ) ) {
			// Generative requests can legitimately run for several minutes when
			// transcribing longer audio and producing structured output.
			$args['timeout'] = 300; // 5 minutes.

			// Give DNS/TLS/connect negotiation a sensible upper bound without
			// affecting the overall response timeout window.
			$args['connect_timeout'] = 30;

			// Avoid cURL "operation timed out" on low-throughput streaming phases
			// where providers may delay bytes before the first token.
			$args['limit_response_size'] = null;
			$args['redirection'] = 3;
		}

		return $args;
	}

	/**
	 * Applies cURL-level timeout and throughput options for AI provider calls.
	 *
	 * Some providers can spend significant server-side time before emitting the
	 * first bytes. These options reduce false-positive timeout failures during
	 * legitimate long-running generation requests.
	 *
	 * @param resource $handle cURL handle.
	 * @param array    $args   Request arguments.
	 * @param string   $url    Request URL.
	 * @return void
	 */
	public static function set_ai_curl_options( $handle, array $args, string $url ): void {
		static $ai_hosts = array(
			'generativelanguage.googleapis.com',
			'api.openai.com',
			'api.anthropic.com',
		);

		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		if ( '' === $host || ! in_array( $host, $ai_hosts, true ) ) {
			return;
		}

		if ( ! is_resource( $handle ) && ! ( is_object( $handle ) && $handle instanceof \CurlHandle ) ) {
			return;
		}

		// Keep cURL's hard timeout aligned with http_request_args timeout.
		curl_setopt( $handle, CURLOPT_TIMEOUT, 300 );
		curl_setopt( $handle, CURLOPT_CONNECTTIMEOUT, 30 );

		// Allow prolonged periods before first-byte/next-byte during model work.
		curl_setopt( $handle, CURLOPT_LOW_SPEED_LIMIT, 1 );
		curl_setopt( $handle, CURLOPT_LOW_SPEED_TIME, 300 );
	}

	/**
	 * Gets the output language based on the site's default language setting.
	 *
	 * Maps WordPress locale codes to readable language names for AI prompts.
	 *
	 * @return string The output language (e.g., 'American English', 'Spanish', 'French').
	 */
	public static function get_output_language(): string {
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
	 * Enqueues the block editor sidebar script and passes runtime data to it.
	 *
	 * The dependency array maps 1-to-1 with the wp.* globals consumed in
	 * editor.js: wp-plugins (registerPlugin), wp-edit-post (PluginSidebar),
	 * wp-element (createElement, useState), wp-components (Button, Notice…),
	 * wp-block-editor (MediaUpload), wp-blocks (createBlock),
	 * wp-data (dispatch), wp-api-fetch (apiFetch).
	 */
	public static function enqueue_editor_assets(): void {
		$editor_script_path = plugin_dir_path( __FILE__ ) . 'editor.js';
		$editor_script_ver  = file_exists( $editor_script_path ) ? (string) filemtime( $editor_script_path ) : '1.0.0';

		wp_enqueue_script(
			'ai-content-builder-editor',
			plugin_dir_url( __FILE__ ) . 'editor.js',
			array(
				'wp-plugins',
				'wp-edit-post',
				'wp-element',
				'wp-components',
				'wp-block-editor',
				'wp-blocks',
				'wp-data',
				'wp-api-fetch',
			),
			$editor_script_ver,
			true // Load in the footer to avoid render-blocking.
		);

		// Expose the REST path and a fresh nonce to the sidebar JS via AICBData.
		// The nonce is verified by WordPress on every REST request automatically.
		wp_localize_script(
			'ai-content-builder-editor',
			'AICBData',
			array(
				'restPath' => '/' . self::REST_NAMESPACE . self::REST_ROUTE,
				'nonce'    => wp_create_nonce( 'wp_rest' ),
			)
		);
	}

	/**
	 * Registers the POST /ai-content-builder/v1/generate REST endpoint.
	 *
	 * Access is intentionally limited to users with the edit_posts capability
	 * (Authors and above). Stricter checks are applied inside the callback.
	 * The audio_id argument is declared as an integer so WordPress rejects
	 * non-numeric values before the callback is ever invoked.
	 */
	public static function register_rest_routes(): void {
		register_rest_route(
			self::REST_NAMESPACE,
			self::REST_ROUTE,
			array(
				'methods'             => \WP_REST_Server::CREATABLE, // POST only.
				'callback'            => array( __CLASS__, 'handle_generate_request' ),
				'permission_callback' => static function (): bool {
					// Reject unauthenticated or insufficiently privileged requests early.
					return current_user_can( 'edit_posts' );
				},
				'args'                => array(
					'audio_id' => array(
						'type'     => 'integer', // Enforced by WP REST — non-integers return 400.
						'required' => true,
					),
				),
			)
		);
	}

	/**
	 * Handles POST /ai-content-builder/v1/generate.
	 *
	 * Orchestrates the two-step AI pipeline:
	 *  1. Transcribe the uploaded audio file.
	 *  2. Convert the transcript into a structured blog post draft.
	 *
	 * Returns a JSON object with:
	 * - `title`      Suggested post title (to populate the editor title field).
	 * - `sections`   Structured body sections (heading + level + paragraphs + optional bullets).
	 * - `blocks`     Gutenberg-ready block objects generated by the server-side Ability.
	 * - `content`    Plain-text fallback used by older clients.
	 * - `transcript` Raw transcription text for debugging/visibility.
	 *
	 * On failure, returns WP_Error with meaningful HTTP status codes so the
	 * JS client can surface accurate messages in the sidebar.
	 *
	 * @param \WP_REST_Request $request Incoming REST request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function handle_generate_request( \WP_REST_Request $request ) {
		// Guard: wp_ai_client_prompt() is only available on WordPress 7.0+.
		if ( ! function_exists( 'wp_ai_client_prompt' ) ) {
			return new \WP_Error(
				'ai_client_unavailable',
				'WordPress AI Client is not available. This plugin requires WordPress 7.0+.',
				array( 'status' => 500 )
			);
		}

		// Guard: respect the site-level AI kill-switch (WP_AI_SUPPORT constant / filter).
		if ( function_exists( 'wp_supports_ai' ) && ! wp_supports_ai() ) {
			return new \WP_Error(
				'ai_disabled',
				'AI support is disabled on this site.',
				array( 'status' => 403 )
			);
		}

		// absint() prevents negative IDs; the REST schema already blocked non-integers.
		$audio_id = absint( $request->get_param( 'audio_id' ) );
		if ( ! $audio_id ) {
			return new \WP_Error( 'invalid_audio_id', 'Invalid audio ID.', array( 'status' => 400 ) );
		}

		// Verify the ID belongs to a real media attachment, not any other post type.
		$attachment = get_post( $audio_id );
		if ( ! $attachment || 'attachment' !== $attachment->post_type ) {
			return new \WP_Error( 'audio_not_found', 'Audio attachment not found.', array( 'status' => 404 ) );
		}

		// Reject images, documents, or other non-audio attachments.
		$mime_type = (string) get_post_mime_type( $audio_id );
		if ( 0 !== strpos( $mime_type, 'audio/' ) ) {
			return new \WP_Error( 'invalid_audio_type', 'Attachment must be an audio file.', array( 'status' => 400 ) );
		}

		// Resolve the absolute server path of the uploaded file.
		$audio_path = get_attached_file( $audio_id );
		if ( ! $audio_path || ! file_exists( $audio_path ) ) {
			return new \WP_Error( 'audio_path_missing', 'Audio file path not found on server.', array( 'status' => 404 ) );
		}

		// Read raw bytes — required to encode the file for the multimodal AI prompt.
		$audio_bytes = file_get_contents( $audio_path );
		if ( false === $audio_bytes ) {
			return new \WP_Error( 'audio_read_failed', 'Unable to read audio file.', array( 'status' => 500 ) );
		}

		// Base64-encode so the binary data can be passed as a string to with_file().
		$audio_base64 = base64_encode( $audio_bytes );

		// ── Step 1: Transcribe the uploaded audio ────────────────────────────────
		//
		// Build the prompt once so we can call is_supported_for_text_generation()
		// before committing to an actual API call. That check is deterministic
		// and free — no network request is made.
		$output_language = self::get_output_language();
		$transcription_builder = wp_ai_client_prompt(
			"Transcribe this voice note accurately into $output_language. Return plain text only."
		)
			->with_file( $audio_base64, $mime_type ) // Attach the audio as a multimodal input.
			->using_temperature( 0.1 );              // Low temperature for deterministic output.

		if ( ! $transcription_builder->is_supported_for_text_generation() ) {
			// No configured provider supports the current prompt configuration.
			return new \WP_Error(
				'no_supported_model',
				'No configured AI model can process this request. Configure a provider in Settings > Connectors.',
				array( 'status' => 400 )
			);
		}

		// Execute the transcription — this is the first live AI API call.
		$transcript = $transcription_builder->generate_text();
		if ( is_wp_error( $transcript ) ) {
			return $transcript; // Bubble up provider errors as-is.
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
		//
		// Request a block-friendly structure so the editor can create native
		// Gutenberg blocks (H2/H3 + paragraph) instead of one large paragraph.
		$schema = array(
			'type'       => 'object',
			'properties' => array(
				'title'    => array( 'type' => 'string' ),
				'sections' => array(
					'type'  => 'array',
					'items' => array(
						'type'       => 'object',
						'properties' => array(
							'heading'    => array(
								'type'      => 'string',
								'minLength' => 1,
							),
							'level'      => array(
								// Some providers reject numeric enum values in response schemas.
								// Keep this broad and enforce 2/3 server-side in normalization.
								'type' => 'integer',
							),
							'paragraphs' => array(
								'type'  => 'array',
								'minItems' => 1,
								'items' => array( 'type' => 'string' ),
							),
							'bullet_points' => array(
								'type'  => 'array',
								'items' => array( 'type' => 'string' ),
							),
						),
						'required'   => array( 'heading', 'level', 'paragraphs' ),
					),
				),
			),
			'required'   => array( 'title', 'sections' ),
		);

		// Second AI call: text-in, structured JSON-out.
		$structured_json = wp_ai_client_prompt(
			"Convert the following transcript into a concise, blog-ready draft in $output_language.\n" .
			"Return JSON with a post title and body sections.\n" .
			"Each section must have: heading (non-empty string), level (2), and paragraphs (array with at least one paragraph).\n" .
			"If useful, include bullet_points (array) for short actionable lists.\n" .
			"Use short, clear headings and readable paragraph text.\n\n" .
			"Transcript:\n" . $transcript
		)
			->using_system_instruction( "You are a professional WordPress content editor. Always write in $output_language (use appropriate spelling, grammar, and conventions for that language variant)." )
			->using_temperature( 0.4 )          // Slightly higher temp for more natural prose.
			->as_json_response( $schema )       // Enforce schema — AI returns a JSON string.
			->generate_text();

		if ( is_wp_error( $structured_json ) ) {
			return $structured_json;
		}

		// Decode the JSON string returned by the AI into a PHP array.
		$structured = json_decode( (string) $structured_json, true );
		if ( ! is_array( $structured ) ) {
			// Malformed JSON from the provider — surface a clear error instead of
			// passing garbage to normalization or response composition.
			return new \WP_Error(
				'invalid_ai_json',
				'Could not parse structured AI response.',
				array( 'status' => 500 )
			);
		}

		// Sanitize and normalize provider output before exposing it to JS.
		// This ensures title, levels, and paragraphs have predictable types.
		$normalized = self::normalize_structured_post( $structured );

		if ( '' === $normalized['title'] && empty( $normalized['sections'] ) ) {
			return new \WP_Error(
				'empty_structured_content',
				'The AI provider returned empty structured content.',
				array( 'status' => 500 )
			);
		}

		// Keep a plain-text fallback for compatibility with older editor logic.
		$content = self::compose_post_body( $normalized['title'], $normalized['sections'] );

		// Prefer server-side block conversion through the registered Ability.
		$blocks = array();
		if ( function_exists( 'aicb_json_to_gutenberg_blocks_callback' ) ) {
			$ability_result = aicb_json_to_gutenberg_blocks_callback(
				array(
					'title'    => $normalized['title'],
					'sections' => $normalized['sections'],
				)
			);

			if ( is_wp_error( $ability_result ) ) {
				return $ability_result;
			}

			if ( is_array( $ability_result ) ) {
				$blocks = $ability_result;
			}
		}

		// Return structured content for modern block insertion and `content` as
		// fallback for backward compatibility.
		return rest_ensure_response(
			array(
				'title'      => $normalized['title'],
				'sections'   => $normalized['sections'],
				'blocks'     => $blocks,
				'content'    => $content,
				'transcript' => $transcript,
			)
		);
	}

	/**
	 * Sanitizes and normalizes AI output into a predictable title+sections shape.
	 *
	 * Normalized schema:
	 * - title: string
	 * - sections: array of {
	 *     heading: string,
	 *     level: 2,
	 *     paragraphs: string[] (at least one item),
	 *     bullet_points: string[]
	 *   }
	 *
	 * This method also includes a compatibility bridge: when a provider returns
	 * the previous flat schema (`intro`, `key_points`, `conclusion`), it converts
	 * that payload into one or more sections so downstream code still works.
	 *
	 * @param array $structured Raw decoded AI JSON.
	 * @return array{title:string,sections:array<int,array{heading:string,level:int,paragraphs:array<int,string>,bullet_points:array<int,string>}>}
	 */
	private static function normalize_structured_post( array $structured ): array {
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
					'heading'    => $heading,
					'level'      => $level,
					'paragraphs' => $paragraphs,
					'bullet_points' => $bullet_points,
				);
			}
		}

		// Compatibility bridge for the old schema so the plugin remains resilient
		// if a provider ignores schema hints and returns legacy fields.
		if ( empty( $sections ) ) {
			$intro = isset( $structured['intro'] )
				? trim( sanitize_textarea_field( (string) $structured['intro'] ) )
				: '';
			$conclusion = isset( $structured['conclusion'] )
				? trim( sanitize_textarea_field( (string) $structured['conclusion'] ) )
				: '';

			$overview_paragraphs = array();
			if ( '' !== $intro ) {
				$overview_paragraphs[] = $intro;
			}
			if ( '' !== $conclusion ) {
				$overview_paragraphs[] = $conclusion;
			}

			if ( ! empty( $overview_paragraphs ) ) {
				$sections[] = array(
					'heading'    => 'Overview',
					'level'      => 2,
					'paragraphs' => $overview_paragraphs,
					'bullet_points' => array(),
				);
			}

			if ( isset( $structured['key_points'] ) && is_array( $structured['key_points'] ) ) {
				$key_point_bullets = array();
				foreach ( $structured['key_points'] as $point ) {
					$clean_point = trim( sanitize_text_field( (string) $point ) );
					if ( '' !== $clean_point ) {
						$key_point_bullets[] = $clean_point;
					}
				}

				if ( ! empty( $key_point_bullets ) ) {
					$sections[] = array(
						'heading'    => 'Key Points',
						'level'      => 2,
						'paragraphs' => array( 'Key takeaways from this audio note:' ),
						'bullet_points' => $key_point_bullets,
					);
				}
			}
		}

		return array(
			'title'    => $title,
			'sections' => $sections,
		);
	}

	/**
	 * Assembles a plain-text post body from normalized title+section data.
	 *
	 * This is retained as a backward-compatible fallback for clients that still
	 * expect a single `content` string in the REST response.
	 *
	 * @param string $title    Normalized post title.
	 * @param array  $sections Normalized section array.
	 * @return string Plain-text post body.
	 */
	private static function compose_post_body( string $title, array $sections ): string {
		// Build an array of lines, then join at the end for readable concatenation.
		$lines = array();

		if ( '' !== $title ) {
			$lines[] = $title;
			$lines[] = ''; // Blank line separator.
		}

		foreach ( $sections as $section ) {
			if ( ! is_array( $section ) ) {
				continue;
			}

			$heading = isset( $section['heading'] ) ? trim( (string) $section['heading'] ) : '';
			if ( '' !== $heading ) {
				$lines[] = $heading;
			}

			if ( isset( $section['paragraphs'] ) && is_array( $section['paragraphs'] ) ) {
				foreach ( $section['paragraphs'] as $paragraph ) {
					$clean_paragraph = trim( (string) $paragraph );
					if ( '' !== $clean_paragraph ) {
						$lines[] = $clean_paragraph;
					}
				}
			}

			if ( isset( $section['bullet_points'] ) && is_array( $section['bullet_points'] ) ) {
				foreach ( $section['bullet_points'] as $bullet_point ) {
					$clean_bullet_point = trim( (string) $bullet_point );
					if ( '' !== $clean_bullet_point ) {
						$lines[] = '- ' . $clean_bullet_point;
					}
				}
			}

			$lines[] = '';
		}

		// trim() removes any trailing blank line left by the last separator.
		return trim( implode( "\n", $lines ) );
	}
}

// Kick off the plugin — registers all hooks on every request.
AI_Content_Builder_Plugin::init();

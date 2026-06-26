<?php
/**
 * Plugin Name: AI Content Builder Next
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
 * Encapsulates registration logic — editor assets and AI HTTP tuning hooks.
 * enqueueing — in a single static class to keep the global namespace clean.
 * Declared final to prevent unintentional subclassing.
 */
final class AI_Content_Builder_Plugin {

	/** Legacy compatibility route namespace. */
	const LEGACY_REST_NAMESPACE = 'ai-content-builder/v1';

	/** Legacy compatibility route path. */
	const LEGACY_REST_ROUTE     = '/generate';

	/**
	 * Registers all WordPress hooks required by the plugin.
	 *
	 * Called once at the bottom of the file on every request. Intentionally
	 * limited to hook registration so the class has no side-effects at load time.
	 */
	public static function init(): void {
		// Load the sidebar script only inside the block editor, not on the front end.
		add_action( 'enqueue_block_editor_assets', array( __CLASS__, 'enqueue_editor_assets' ) );

		// Register compatibility REST route as fallback when Abilities API isn't available.
		add_action( 'rest_api_init', array( __CLASS__, 'register_compat_rest_route' ) );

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

		// Expose runtime values to the sidebar JS via AICBData.
		// The nonce is verified by WordPress on every REST request automatically.
		wp_localize_script(
			'ai-content-builder-editor',
			'AICBData',
			array(
				'abilityRunPath' => '/wp-abilities/v1/ai-content-builder/audio-to-gutenberg-blocks/run',
				'legacyRestPath' => '/' . self::LEGACY_REST_NAMESPACE . self::LEGACY_REST_ROUTE,
				'nonce'          => wp_create_nonce( 'wp_rest' ),
			)
		);
	}

	/**
	 * Registers a backward-compatible fallback route.
	 *
	 * This endpoint reuses the same ability callback and exists only to support
	 * sites where the Abilities API route is unavailable.
	 *
	 * @return void
	 */
	public static function register_compat_rest_route(): void {
		register_rest_route(
			self::LEGACY_REST_NAMESPACE,
			self::LEGACY_REST_ROUTE,
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'handle_compat_generate_request' ),
				'permission_callback' => static function (): bool {
					return current_user_can( 'edit_posts' );
				},
				'args'                => array(
					'audio_id' => array(
						'type'     => 'integer',
						'required' => true,
					),
				),
			)
		);
	}

	/**
	 * Handles compatibility fallback requests by delegating to the ability callback.
	 *
	 * @param \WP_REST_Request $request Incoming REST request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function handle_compat_generate_request( \WP_REST_Request $request ) {
		if ( ! function_exists( 'aicb_audio_to_gutenberg_blocks_callback' ) ) {
			return new \WP_Error(
				'ability_callback_missing',
				'Audio generation callback is not available.',
				array( 'status' => 500 )
			);
		}

		$audio_id = absint( $request->get_param( 'audio_id' ) );
		$result   = aicb_audio_to_gutenberg_blocks_callback( array( 'audio_id' => $audio_id ) );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return rest_ensure_response( $result );
	}
}

// Kick off the plugin — registers all hooks on every request.
AI_Content_Builder_Plugin::init();

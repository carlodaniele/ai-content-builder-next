/**
 * AI Content Builder New — Gutenberg sidebar plugin.
 *
 * Wrapped in an IIFE to avoid polluting the global scope.
 * The entire sidebar UI is built with native WordPress globals (wp.*),
 * so no build step or npm packages are required.
 */
( function ( wp ) {
	// Bail early if the required wp namespaces are not yet available.
	// This guards against edge cases where the script loads before Gutenberg.
	if ( ! wp || ! wp.plugins || ! wp.editPost ) {
		return;
	}

	// ── WordPress API aliases ────────────────────────────────────────────────
	// Destructure wp.* globals into local constants for brevity and to make
	// the dependency on each WordPress package explicit and easy to audit.

	// wp-element: React-compatible rendering primitives.
	const el = wp.element.createElement;
	const Fragment = wp.element.Fragment;
	const useState = wp.element.useState;

	// wp-plugins + wp-edit-post: sidebar registration API.
	const registerPlugin = wp.plugins.registerPlugin;
	const PluginSidebar = wp.editPost.PluginSidebar;
	const PluginSidebarMoreMenuItem = wp.editPost.PluginSidebarMoreMenuItem;

	// wp-components: native Gutenberg UI primitives.
	const Button = wp.components.Button;
	const PanelBody = wp.components.PanelBody;
	const Notice = wp.components.Notice;
	const Spinner = wp.components.Spinner;
	const ToggleControl = wp.components.ToggleControl;
	const PanelRow = wp.components.PanelRow;
	const TextControl = wp.components.TextControl;
	const Tip = wp.components.Tip;

	// wp-block-editor: media library upload components.
	const MediaUpload = wp.blockEditor.MediaUpload;
	const MediaUploadCheck = wp.blockEditor.MediaUploadCheck;

	// wp-blocks + wp-data: block creation and editor dispatch.
	const createBlock = wp.blocks.createBlock;
	const insertBlocks = wp.data.dispatch( 'core/block-editor' ).insertBlocks;
	const editPost = wp.data.dispatch( 'core/editor' ).editPost;

	// wp-api-fetch: authenticated REST API wrapper (handles nonce automatically).
	const apiFetch = wp.apiFetch;

	/**
	 * Converts API `sections` payload into native Gutenberg blocks.
	 *
	 * Expected section shape:
	 * { heading: string, level: 2|3, paragraphs: string[], bullet_points?: string[] }
	 *
	 * @param {Array} sections Structured section array from the REST endpoint.
	 * @return {Array} Array of block objects ready for insertBlocks().
	 */
	function buildBlocksFromSections( sections ) {
		if ( ! Array.isArray( sections ) ) {
			return [];
		}

		const blocks = [];

		sections.forEach( function ( section ) {
			if ( ! section || 'object' !== typeof section ) {
				return;
			}

			const heading =
				( 'string' === typeof section.heading )
					? section.heading.trim()
					: '';

			const level = ( 3 === section.level ) ? 3 : 2;

			if ( heading ) {
				blocks.push(
					createBlock( 'core/heading', {
						content: heading,
						level: level,
					} )
				);
			}

			const paragraphs = Array.isArray( section.paragraphs )
				? section.paragraphs
				: [];

			paragraphs.forEach( function ( paragraph ) {
				const content =
					( 'string' === typeof paragraph )
						? paragraph.trim()
						: '';

				if ( ! content ) {
					return;
				}

				// Even when `sections` is present, providers can still pack multiple
				// paragraphs and list markers into one string with <br> tags.
				// Re-parse each paragraph payload into paragraph/list blocks.
				const parsedParagraphBlocks = buildBlocksFromFallbackContent( content, {
					allowHeadingDetection: false,
				} );

				if ( parsedParagraphBlocks.length ) {
					parsedParagraphBlocks.forEach( function ( block ) {
						blocks.push( block );
					} );
					return;
				}

				blocks.push(
					createBlock( 'core/paragraph', {
						content: content,
					} )
				);
			} );

			const bulletPoints = Array.isArray( section.bullet_points )
				? section.bullet_points
				: [];

			if ( bulletPoints.length ) {
				// The core/list block expects HTML in `values`; each bullet point is
				// treated as plain text and escaped before interpolation.
				const listItemsHtml = bulletPoints
					.map( function ( bulletPoint ) {
						const text = ( 'string' === typeof bulletPoint ) ? bulletPoint.trim() : '';
						if ( ! text ) {
							return '';
						}
						const escapedText = text
							.replace( /&/g, '&amp;' )
							.replace( /</g, '&lt;' )
							.replace( />/g, '&gt;' )
							.replace( /"/g, '&quot;' )
							.replace( /'/g, '&#39;' );
						return '<li>' + escapedText + '</li>';
					} )
					.filter( function ( itemHtml ) {
						return !! itemHtml;
					} )
					.join( '' );

				if ( listItemsHtml ) {
					blocks.push(
						createBlock( 'core/list', {
							values: '<ul>' + listItemsHtml + '</ul>',
						} )
					);
				}
			}
		} );

		return blocks;
	}

	/**
	 * Normalizes uncertain `sections` payloads into an array.
	 *
	 * Some providers or middleware can return sections as a JSON string or
	 * nested under an object. This helper makes block assembly resilient.
	 *
	 * @param {*} rawSections Raw `response.sections` value.
	 * @return {Array} Safe section array (possibly empty).
	 */
	function normalizeSectionsPayload( rawSections ) {
		if ( Array.isArray( rawSections ) ) {
			return rawSections;
		}

		if ( rawSections && 'object' === typeof rawSections ) {
			if ( Array.isArray( rawSections.sections ) ) {
				return rawSections.sections;
			}
		}

		if ( 'string' === typeof rawSections && rawSections.trim() ) {
			try {
				const parsed = JSON.parse( rawSections );
				if ( Array.isArray( parsed ) ) {
					return parsed;
				}
				if ( parsed && Array.isArray( parsed.sections ) ) {
					return parsed.sections;
				}
			} catch ( error ) {
				// Swallow parse errors and return an empty array below.
			}
		}

		return [];
	}

	/**
	 * Converts fallback plain text into Gutenberg blocks.
	 *
	 * This avoids the "single giant paragraph" output when `sections` are not
	 * available but `content` still contains line breaks and bullet markers.
	 *
	 * Heuristics:
	 * - Convert <br> tags to newlines.
	 * - Split by blank lines into chunks.
	 * - Interpret short first lines as headings.
	 * - Convert lines starting with "- " into a list block.
	 *
	 * @param {string} rawContent Fallback content string from the API.
	 * @param {Object} [options] Parser options.
	 * @param {boolean} [options.allowHeadingDetection=true] Whether to infer headings.
	 * @return {Array} Gutenberg blocks derived from content.
	 */
	function buildBlocksFromFallbackContent( rawContent, options ) {
		if ( 'string' !== typeof rawContent || ! rawContent.trim() ) {
			return [];
		}

		const parserOptions = options || {};
		const allowHeadingDetection = false !== parserOptions.allowHeadingDetection;

		// Normalize common line-break formats returned by models.
		const normalizedContent = rawContent
			// Strip Gutenberg block comments if they leak into plain-text output.
			.replace( /<!--\s*\/?wp:[^>]*-->/gi, '' )
			// Convert paragraph wrappers into explicit paragraph boundaries.
			.replace( /<\/p>\s*<p>/gi, '\n\n' )
			.replace( /<\/?p>/gi, '' )
			.replace( /<br\s*\/?>/gi, '\n' )
			.replace( /\r\n/g, '\n' )
			.replace( /\r/g, '\n' )
			.trim();

		const chunks = normalizedContent
			.split( /\n\s*\n+/ )
			.map( function ( chunk ) {
				return chunk.trim();
			} )
			.filter( function ( chunk ) {
				return !! chunk;
			} );

		const blocks = [];

		chunks.forEach( function ( chunk, chunkIndex ) {
			const lines = chunk
				.split( '\n' )
				.map( function ( line ) {
					return line.trim();
				} )
				.filter( function ( line ) {
					return !! line;
				} );

			if ( ! lines.length ) {
				return;
			}

			const firstLine = lines[0];
			const bulletLines = lines.filter( function ( line ) {
				return /^-\s+/.test( line );
			} );

			// Treat non-first chunks with a short first line as section headings.
			const hasHeadingCandidate =
				allowHeadingDetection &&
				chunkIndex > 0 &&
				lines.length > 1 &&
				firstLine.length <= 90 &&
				! /^-\s+/.test( firstLine );

			let bodyLines = lines;
			if ( hasHeadingCandidate ) {
				blocks.push(
					createBlock( 'core/heading', {
						content: firstLine,
						level: 2,
					} )
				);
				bodyLines = lines.slice( 1 );
			}

			const bodyBulletLines = bodyLines.filter( function ( line ) {
				return /^-\s+/.test( line );
			} );

			const bodyParagraphLines = bodyLines.filter( function ( line ) {
				return ! /^-\s+/.test( line );
			} );

			if ( bodyParagraphLines.length ) {
				blocks.push(
					createBlock( 'core/paragraph', {
						content: bodyParagraphLines.join( ' ' ),
					} )
				);
			}

			const effectiveBullets = bodyBulletLines.length ? bodyBulletLines : bulletLines;
			if ( effectiveBullets.length ) {
				const listItemsHtml = effectiveBullets
					.map( function ( bulletLine ) {
						const text = bulletLine.replace( /^-\s+/, '' ).trim();
						if ( ! text ) {
							return '';
						}
						const escapedText = text
							.replace( /&/g, '&amp;' )
							.replace( /</g, '&lt;' )
							.replace( />/g, '&gt;' )
							.replace( /"/g, '&quot;' )
							.replace( /'/g, '&#39;' );
						return '<li>' + escapedText + '</li>';
					} )
					.filter( function ( itemHtml ) {
						return !! itemHtml;
					} )
					.join( '' );

				if ( listItemsHtml ) {
					blocks.push(
						createBlock( 'core/list', {
							values: '<ul>' + listItemsHtml + '</ul>',
						} )
					);
				}
			}
		} );

		return blocks;
	}

	// ── Sidebar component ────────────────────────────────────────────────────
	/**
	 * AIContentBuilderSidebar
	 *
		 * Renders the "AI Content Builder New" sidebar panel inside the block editor.
	 * Manages its own local state — no external store is needed for this plugin.
	 */
	function AIContentBuilderSidebar() {
		// ID of the selected audio attachment (0 = none selected).
		const [ audioId, setAudioId ] = useState( 0 );

		// Human-readable label shown below the upload button.
		const [ audioLabel, setAudioLabel ] = useState( '' );

		// Tracks whether a generation request is in progress.
		const [ isLoading, setIsLoading ] = useState( false );

		// Controls whether the AI title should overwrite the current editor title.
		const [ shouldReplaceTitle, setShouldReplaceTitle ] = useState( true );

		// Holds the current notice object { status, message } or null.
		const [ notice, setNotice ] = useState( null );

		/**
		 * Callback fired by MediaUpload when the user selects a file.
		 * Stores the attachment ID and a display label, and clears any
		 * previous notice so the UI stays clean for the next generation.
		 *
		 * @param {Object} media - Media object returned by the media library.
		 */
		const onSelectAudio = function ( media ) {
			if ( ! media || ! media.id ) {
				return;
			}
			setAudioId( media.id );
			// Prefer title, fall back to filename, then a generic label.
			setAudioLabel( media.title || media.filename || ( 'Audio #' + media.id ) );
			setNotice( null );
		};

		/**
		 * Sends the selected audio ID to the REST endpoint and inserts the
		 * generated content as structured blocks in the editor.
		 *
		 * The function is async so we can use await for the apiFetch call
		 * while keeping isLoading state accurate via the finally block.
		 */
		const onGenerate = async function () {
			// Prevent duplicate submissions while a request is already running.
			if ( ! audioId || isLoading ) {
				return;
			}

			setIsLoading( true );
			setNotice( null );

			try {
				// POST to the PHP REST endpoint. AICBData.nonce is injected via
				// wp_localize_script() and authenticates the request.
				const response = await apiFetch( {
					path: AICBData.restPath,
					method: 'POST',
					headers: {
						'X-WP-Nonce': AICBData.nonce,
					},
					data: {
						audio_id: audioId,
					},
				} );

				// The endpoint returns structured data:
				// { title, sections, content, transcript, blocks }.
				if ( ! response ) {
					throw new Error( 'Empty response from server.' );
				}

				// Optionally set the editor post title from AI output.
				// This updates only the in-editor state (draft), not publication.
				if ( shouldReplaceTitle && 'string' === typeof response.title && response.title.trim() ) {
					editPost( {
						title: response.title.trim(),
					} );
				}

				// Priority 1: WordPress 6.9+ Abilities API blocks.
				// The server-side Ability converts structured JSON into native block descriptors,
				// available in response.blocks. This is the most reliable path.
				if ( Array.isArray( response.blocks ) && response.blocks.length ) {
					const serverBlocks = response.blocks.map( function ( blockDescriptor ) {
						if ( ! blockDescriptor || ! blockDescriptor.name ) {
							return null;
						}
						return createBlock( blockDescriptor.name, blockDescriptor.attributes || {} );
					} ).filter( function ( block ) {
						return null !== block;
					} );

					if ( serverBlocks.length ) {
						insertBlocks( serverBlocks );
					} else {
						throw new Error( 'Blocks returned by server were invalid or empty.' );
					}
				} else {
					// Priority 2: Fallback to sections payload (custom REST endpoint or older servers).
					const normalizedSections = normalizeSectionsPayload( response.sections );
					const structuredBlocks = buildBlocksFromSections( normalizedSections );

					// Priority 3: Fallback to plain text parsing when sections unavailable.
					const fallbackStructuredBlocks = buildBlocksFromFallbackContent( response.content );

					if ( structuredBlocks.length ) {
						insertBlocks( structuredBlocks );
					} else if ( fallbackStructuredBlocks.length ) {
						insertBlocks( fallbackStructuredBlocks );
					} else if ( 'string' === typeof response.content && response.content.trim() ) {
						// Last-resort fallback for legacy responses with no detectable structure.
						insertBlocks(
							createBlock( 'core/paragraph', {
								content: response.content.trim(),
							} )
						);
					} else {
						throw new Error( 'No usable content returned by server.' );
					}
				}

				setNotice( {
					status: 'success',
					message: shouldReplaceTitle
						? 'Title and structured content inserted into the editor.'
						: 'Structured content inserted into the editor.',
				} );
			} catch ( error ) {
				// Surface the server error message when available, otherwise show
				// a generic fallback so the user always sees actionable feedback.
				const message =
					( error && error.message ) ?
						error.message :
						'Could not generate content.';
				setNotice( { status: 'error', message: message } );
			} finally {
				// Always re-enable the button, whether the request succeeded or failed.
				setIsLoading( false );
			}
		};

		// ── Render ───────────────────────────────────────────────────────────
		// Fragment wraps two sibling elements: the "More menu" item that opens
		// the sidebar, and the sidebar panel itself.
		return el(
			Fragment,
			null,
			// Adds "AI Content Builder New" to the editor's sidebar More menu (⋮).
			el(
				PluginSidebarMoreMenuItem,
				{ target: 'ai-content-builder-sidebar' },
				'AI Content Builder'
			),
			// The sidebar panel. `name` must match the target above.
			el(
				PluginSidebar,
				{
					name: 'ai-content-builder-sidebar',
					title: 'AI Content Builder New',
				},
				el(
					PanelBody,
					{ title: 'Voice Note to Post', initialOpen: true },
					// MediaUploadCheck renders nothing (and hides the child button)
					// when the current user lacks the upload_files capability.
					el(
						MediaUploadCheck,
						null,
						el( MediaUpload, {
							onSelect: onSelectAudio,
							allowedTypes: [ 'audio' ], // Restricts the media library to audio files.
							value: audioId,            // Keeps the selection highlighted on re-open.
							render: function ( obj ) {
								// obj.open() triggers the native WordPress media library modal.
								return el(
									Button,
									{
										variant: 'secondary',
										onClick: obj.open,
									},
									audioId ? 'Replace audio note' : 'Upload audio note'
								);
							},
						} )
					),
					// Visual audio selection status using TextControl for better UX.
					el( PanelRow, null,
						el( TextControl, {
							label: 'Selected Audio',
							value: audioLabel || 'None',
							disabled: true,
							help: audioLabel ? 'Ready to generate content.' : 'Upload an audio file to start.',
						} )
					),
					// Title replacement toggle with improved spacing and help text.
					el( PanelRow, null,
						el( ToggleControl, {
							label: 'Replace existing post title with AI title',
							checked: shouldReplaceTitle,
							onChange: function () {
								setShouldReplaceTitle( function ( currentValue ) {
									return ! currentValue;
								} );
							},
							help: shouldReplaceTitle
								? 'Enabled: AI title will overwrite the current draft title.'
								: 'Disabled: your current draft title is preserved.',
						} )
					),
					// Primary action button row with generate button and inline help.
					el( PanelRow, null,
						el( 'div', { style: { width: '100%' } },
							el( Button, {
								variant: 'primary',
								onClick: onGenerate,
								disabled: ! audioId || isLoading,
								style: { width: '100%', padding: '10px 16px', fontSize: '15px' },
							},
							isLoading ? el( Fragment, null, el( Spinner ), ' Generating...' ) : 'Generate Content'
							),
							el( Tip, null,
								'The plugin will transcribe your audio and generate structured post content with H2/H3 headings, paragraphs, and optional bullet points.'
							)
						)
					),
					// Render a dismissible success or error notice when available.
					notice ? el( PanelRow, null,
						el( Notice, {
							status: notice.status,
							isDismissible: true,
							onRemove: function () {
								setNotice( null ); // Clear the notice on dismiss.
							},
						},
						notice.message
						)
					) : null
				)
			)
		);
	}

	// Register the plugin with Gutenberg. The `render` function mounts the
	// sidebar component; `icon` sets the dashicon shown in the More menu.
	registerPlugin( 'ai-content-builder', {
		icon: 'edit-page',
		render: AIContentBuilderSidebar,
	} );
} )( window.wp );

# AI Content Builder New

AI Content Builder New is a lightweight WordPress 7.0 plugin that transforms uploaded audio voice notes into structured post content directly inside the Block Editor. It uses the native WordPress AI Client to transcribe audio and generate clean editorial output without hardcoded provider credentials.

## Key Features

- Native Gutenberg Sidebar integration through WordPress core editor components.
- Provider-agnostic AI integration via `wp_ai_client_prompt()`, relying on active providers configured in **Settings > Connectors**.
- Two-step AI processing pipeline:
  - Audio transcription from uploaded media.
   - Structured post composition using JSON schema output (`title` + `sections`).
- Block-first editor insertion:
   - Sets AI title as post title (optional via sidebar toggle).
   - Inserts native Gutenberg blocks (`core/heading`, `core/paragraph`, `core/list`).
   - Supports optional `bullet_points` per section.
- Robust fallback parser:
   - Converts plain text / HTML-like output (`<br>`, `<p>`, `- bullets`) into structured blocks.
   - Avoids the “single giant paragraph block” issue when providers return unstructured content.
- Hardened AI networking:
   - Request timeout extended to 300 seconds for known AI hosts.
   - Additional cURL tuning for long-running generation requests.
   - Scoped only to known AI provider hostnames to avoid affecting unrelated WordPress requests.
- Automatic cache busting for editor script via file modification time.

## Architecture Overview

### WordPress 6.9+ with Abilities API (Recommended)

On WordPress 6.9 and later, the plugin leverages the centralized **WordPress Abilities API** for cleaner separation of concerns:

```
Audio Upload
    ↓
Custom REST Endpoint (/ai-content-builder/v1/generate)
    ├─ Transcribe audio with wp_ai_client_prompt()
    ├─ Generate structured JSON {title, sections}
    └─ Invoke Registered Ability: "ai-content-builder/json-to-gutenberg-blocks"
         │
         ├─ Ability Category: "content-generation"
         ├─ Permission: current_user_can('edit_posts')
         ├─ Input Schema: {title: string, sections: array}
         └─ Output Schema: [{name: string, attributes: object}, ...]
              │
              └─ Callback: aicb_json_to_gutenberg_blocks_callback()
                   ├─ Validates input
                   ├─ Normalizes structured post
                   └─ Converts sections → block descriptors
                         ├─ core/heading (from section.heading)
                         ├─ core/paragraph (from section.paragraphs)
                         └─ core/list (from section.bullet_points)
    ↓
REST Response: {title, blocks, sections, content, transcript}
    ↓
Client (editor.js) - Priority Logic
    ├─ Priority 1: response.blocks (Ability-generated descriptors) ✓ PREFERRED
    ├─ Priority 2: response.sections (fallback for pre-6.9)
    ├─ Priority 3: response.content (plain text parsing)
    └─ Priority 4: Single paragraph (last resort)
    ↓
Gutenberg Editor: Blocks inserted via wp.blocks.createBlock()
```

**Benefits:**
- Conversion logic lives on server (Abilities API)
- Client-side simplified: just `createBlock(name, attributes)`
- Reusable: Ability can be called from CLI, REST, or other tools
- Standards-compliant: Follows WordPress 6.9+ architecture patterns

### WordPress 6.8 and Earlier (Backward Compatibility)

The plugin gracefully degrades on older WordPress versions by skipping Ability registration:

```
Audio Upload
    ↓
Custom REST Endpoint (same)
    ├─ Transcribe audio
    ├─ Generate structured JSON {title, sections}
    └─ Check: if function_exists('aicb_json_to_gutenberg_blocks_callback')
         └─ NO → Skip Ability, proceed with fallback
    ↓
REST Response: {title, sections, content, transcript} (no blocks field)
    ↓
Client (editor.js) - Priority Logic
    ├─ Priority 1: Array.isArray(response.blocks) → FALSE (not present)
    ├─ Priority 2: response.sections → Parse via buildBlocksFromSections() ✓ USED
    ├─ Priority 3: response.content (plain text parsing)
    └─ Priority 4: Single paragraph (last resort)
    ↓
Gutenberg Editor: Blocks inserted as before
```

**Result:** No breaking changes. Plugin works identically on WP 6.8 and earlier.

## Prerequisites & Requirements

- WordPress **6.8+** (full backward compatibility)
- WordPress **6.9+** (recommended for Abilities API integration)
- WordPress **7.0+** (required for AI Client support)
- PHP **8.0+**
- At least one active AI provider configured in **Settings > Connectors**

## Installation

1. Create the plugin folder:
   - `/wp-content/plugins/ai-content-builder/`
2. Copy these files into the folder:
   - `ai-content-builder.php` (main plugin file)
   - `abilities.php` (Abilities API registration, for WP 6.9+)
   - `editor.js` (Gutenberg sidebar component)
3. In WordPress Admin, go to **Plugins**.
4. Activate **AI Content Builder**.
5. Go to **Settings > Connectors** and ensure an AI provider is configured and active.

**Note:** `abilities.php` is safely included regardless of WordPress version. On WP 6.8 and earlier, Ability registration is automatically skipped via `function_exists()` checks.

## How to Use

1. Open a post or page in the WordPress Block Editor.
2. Open the **AI Content Builder** sidebar from the editor menu.
3. Click **Upload audio note** and select an audio file.
4. Choose whether to replace the current post title with the AI-generated title.
5. Click **Generate Content**.
6. Wait for processing to complete.
7. Review generated title and structured content blocks in the editor.

## Technical Notes

### REST Endpoint
- **Route:** `POST /ai-content-builder/v1/generate`
- **Capability:** `current_user_can( 'edit_posts' )`
- **Timeout:** 300 seconds for known AI provider hosts

### Response Structure
Regardless of WordPress version, the REST endpoint returns:
```json
{
  "title": "string",
  "blocks": "[array] (WP 6.9+ only, generated by Abilities API)",
  "sections": "array",
  "content": "string (plain-text fallback)",
  "transcript": "string (raw transcript)"
}
```

**Field Details:**
- `title` - AI-generated post title
- `blocks` - Array of block descriptors `{name, attributes}` (WordPress 6.9+ only)
  - Only populated when Ability callback executes successfully
  - Each block ready for `wp.blocks.createBlock(name, attributes)`
- `sections` - Structured content (always present)
  - Each section: `{heading, level, paragraphs[], bullet_points[]}`
  - Fallback when blocks unavailable
- `content` - Plain-text version (always present)
  - Legacy fallback for extremely old clients
- `transcript` - Raw audio transcription

### Abilities API (WordPress 6.9+)

The plugin registers a centralized ability for block generation:

**Ability Name:** `ai-content-builder/json-to-gutenberg-blocks`
- **Category:** `content-generation`
- **Description:** Converts AI-generated structured JSON into Gutenberg block objects
- **Permission:** `current_user_can('edit_posts')`
- **Input Schema:**
  ```json
  {
    "title": "string",
    "sections": [
      {
        "heading": "string",
        "level": 2 | 3,
        "paragraphs": ["string"],
        "bullet_points": ["string"]
      }
    ]
  }
  ```
- **Output Schema:**
  ```json
  [
    {
      "name": "core/heading | core/paragraph | core/list",
      "attributes": { ... }
    }
  ]
  ```

**File:** `abilities.php`
- `aicb_register_ability_category()` - Registers content-generation category
- `aicb_register_json_to_gutenberg_blocks_ability()` - Registers the main ability
- `aicb_json_to_gutenberg_blocks_callback()` - Executes block generation
- `aicb_normalize_structured_post()` - Sanitizes and validates input
- `aicb_sections_to_blocks()` - Core conversion logic

**Defensive Programming:**
```php
if ( ! function_exists( 'wp_register_ability_category' ) ) {
    return; // WP 6.8 or earlier - silently skip
}
```

This pattern ensures compatibility with older WordPress versions.

### Section Object Shape
Used throughout the plugin for structured content:
- `heading` (string) - Section title
- `level` (integer) - Heading level (2 or 3)
  - Normalized server-side: anything else → level 2
- `paragraphs` (string[]) - Paragraph text blocks
- `bullet_points` (string[]) - Unordered list items (optional)

### Block Mapping
How structured content converts to Gutenberg blocks:

| Source | Target Block | Attributes |
|--------|--------------|-----------|
| `section.heading` (level 2) | `core/heading` | `{content, level: 2}` |
| `section.heading` (level 3) | `core/heading` | `{content, level: 3}` |
| `section.paragraphs[i]` | `core/paragraph` | `{content}` |
| `section.bullet_points` | `core/list` | `{values: "<ul><li>...</li></ul>"}` |

### Client-Side Priority Logic (editor.js)

The sidebar script follows a cascading insertion strategy:

1. **Priority 1 (WordPress 6.9+):** `response.blocks`
   - Direct block descriptors from Ability callback
   - Fastest and most reliable
   - `if (Array.isArray(response.blocks) && response.blocks.length)`

2. **Priority 2 (Fallback):** `response.sections`
   - Structured content from REST endpoint
   - Parsed by `buildBlocksFromSections()`
   - Used on WP 6.8 or if Ability fails

3. **Priority 3 (Fallback):** `response.content`
   - Plain text parsing via `buildBlocksFromFallbackContent()`
   - Heuristics for headings, paragraphs, lists

4. **Priority 4 (Last Resort):** Single paragraph
   - `createBlock('core/paragraph', {content: response.content})`
   - Only if no other format available

### AI Provider Hosts (Timeout Extended)

These hosts receive extended HTTP timeout (300 seconds):
- `generativelanguage.googleapis.com` (Google Gemini)
- `api.openai.com` (OpenAI)
- `api.anthropic.com` (Anthropic Claude)

### Backward Compatibility

The plugin is fully compatible with WordPress versions 6.8 and earlier:

| Version | Abilities API | Block Generation | Result |
|---------|--------------|------------------|--------|
| WP 6.8 or earlier | ❌ Not available | Via sections | ✅ Works |
| WP 6.9+ | ✅ Available | Via Ability callback | ✅ Works (preferred) |

**Mechanism:** 
- Abilities registration functions guarded by `function_exists()` checks
- REST endpoint generates both `blocks` (if available) and `sections` (always)
- Client skips `blocks` processing if field absent
- Fallback paths triggered automatically

## Example Response Payload

Below is a representative success payload returned by `POST /ai-content-builder/v1/generate` on **WordPress 6.9+**:

```json
{
   "title": "A Rest Day in Marrakech",
   "blocks": [
      {
         "name": "core/heading",
         "attributes": {
            "content": "A Rest Day in Marrakech",
            "level": 2
         }
      },
      {
         "name": "core/heading",
         "attributes": {
            "content": "A Day Off for Seven Riders",
            "level": 2
         }
      },
      {
         "name": "core/paragraph",
         "attributes": {
            "content": "On April 24, the group parked their bikes for a full day of rest in Marrakech."
         }
      },
      {
         "name": "core/paragraph",
         "attributes": {
            "content": "The break gave everyone time to explore the city on foot and recharge."
         }
      },
      {
         "name": "core/heading",
         "attributes": {
            "content": "The Medina and Jemaa el-Fnaa",
            "level": 2
         }
      },
      {
         "name": "core/paragraph",
         "attributes": {
            "content": "Walking through the Medina, we discovered local food, vibrant colors, and traditional crafts."
         }
      },
      {
         "name": "core/list",
         "attributes": {
            "values": "<ul><li>Try Moroccan and Berber dishes</li><li>Shop in the souks</li><li>Meet local residents</li></ul>"
         }
      }
   ],
   "sections": [
      {
         "heading": "A Day Off for Seven Riders",
         "level": 2,
         "paragraphs": [
            "On April 24, the group parked their bikes for a full day of rest in Marrakech.",
            "The break gave everyone time to explore the city on foot and recharge."
         ],
         "bullet_points": []
      },
      {
         "heading": "The Medina and Jemaa el-Fnaa",
         "level": 2,
         "paragraphs": [
            "Walking through the Medina, we discovered local food, vibrant colors, and traditional crafts."
         ],
         "bullet_points": [
            "Try Moroccan and Berber dishes",
            "Shop in the souks",
            "Meet local residents"
         ]
      }
   ],
   "content": "A Rest Day in Marrakech\n\nA Day Off for Seven Riders\n\nOn April 24, the group parked their bikes for a full day of rest in Marrakech. The break gave everyone time to explore the city on foot and recharge.\n\nThe Medina and Jemaa el-Fnaa\n\nWalking through the Medina, we discovered local food, vibrant colors, and traditional crafts.\n\n- Try Moroccan and Berber dishes\n- Shop in the souks\n- Meet local residents",
   "transcript": "Full audio transcription text..."
}
```

**On WordPress 6.8 or earlier**, the `blocks` field is omitted, but all other fields remain identical.

## Payload Processing

### How `blocks` is Generated (WP 6.9+)

1. Server generates structured JSON: `{title, sections}`
2. Passes to Ability callback: `aicb_json_to_gutenberg_blocks_callback()`
3. Ability normalizes sections and converts each to block descriptors
4. Returned blocks array added to REST response

## File Structure

```
ai-content-builder/
├── ai-content-builder.php      # Main plugin file (150 KB)
│   ├── AI_Content_Builder_Plugin class
│   ├── REST endpoint registration
│   ├── Transcription + structured generation
│   ├── Block generation (calls Ability callback)
│   └── Timeout/cURL customization
├── abilities.php               # Abilities API integration (6 KB)
│   ├── Category registration
│   ├── Ability registration
│   ├── Block conversion logic
│   └── Input sanitization & validation
├── editor.js                   # Gutenberg sidebar (12 KB)
│   ├── MediaUpload component
│   ├── REST API communication
│   ├── Priority-based block insertion
│   ├── Fallback content parsing
│   └── Error handling & UI state
├── README.md                   # This file
├── TEST_PLAN.md                # End-to-end test scenarios
├── CODE_VERIFICATION_REPORT.md # Structural integrity report
└── .git/                       # Version control
```

## Development & Contribution

### Core Architecture Layers

1. **Server-Side Processing** (ai-content-builder.php)
   - Audio transcription orchestration
   - Structured JSON generation
   - Ability callback invocation
   - REST response assembly

2. **Abilities API Layer** (abilities.php)
   - Centralized block generation
   - Input/output schema validation
   - Permission checking
   - WordPress 6.9+ integration

3. **Client-Side UI** (editor.js)
   - Gutenberg sidebar components
   - Audio upload handling
   - REST communication
   - Multi-path block insertion

### Adding Custom Block Types

To support additional block types (e.g., `core/image`, `core/quote`):

1. **Update input schema** in `abilities.php`:
   ```php
   // Add custom section fields
   'custom_field' => array( 'type' => 'array' )
   ```

2. **Extend conversion logic** in `aicb_sections_to_blocks()`:
   ```php
   if ( ! empty( $section['custom_field'] ) ) {
       $blocks[] = array(
           'name'       => 'core/quote',
           'attributes' => array( 'value' => $section['custom_field'] )
       );
   }
   ```

3. **Test fallback parsing** in `buildBlocksFromFallbackContent()` if applicable.

### Testing

See [TEST_PLAN.md](TEST_PLAN.md) for complete testing scenarios including:
- WordPress 6.9+ (Abilities API path)
- WordPress 6.8 (backward compat path)
- Error handling
- Content parsing fallback

Run structural verification: see [CODE_VERIFICATION_REPORT.md](CODE_VERIFICATION_REPORT.md)

### Security Considerations

- Input sanitization: `sanitize_text_field()`, `sanitize_textarea_field()`
- Output escaping: `esc_html()` for all user-facing content
- Permission checks: `current_user_can('edit_posts')`
- Nonce validation: Handled by WordPress REST infrastructure
- No inline JavaScript: All script loaded via `wp_enqueue_script()`

## Troubleshooting

### Common Issues

- **"Generate" button disabled or no sidebar appears**
  - Ensure you're in the Block Editor (not Classic Editor)
  - Check browser console for JavaScript errors
  - Verify `editor.js` is enqueued correctly

- **Blocks appear as one paragraph instead of structured content**
  - Hard-refresh the page (Cmd+Shift+R or Ctrl+Shift+R)
  - Check that AI provider is returning valid structured JSON
  - Examine REST response in DevTools Network tab

- **"Could not generate content" error**
  - Verify AI provider credentials in **Settings > Connectors**
  - Check that provider is active and connected
  - Try with shorter audio file (some providers timeout on large files)
  - Check WordPress debug log for detailed error

- **WP 6.8: Blocks never use Ability callback**
  - This is expected — Ability API doesn't exist
  - Plugin automatically falls back to `sections` → `buildBlocksFromSections()`
  - Content quality should be identical

### Debug Logging

Enable WordPress debug mode:
```php
// wp-config.php
define( 'WP_DEBUG', true );
define( 'WP_DEBUG_LOG', true );
define( 'WP_DEBUG_DISPLAY', false );

// Logs appear in: /wp-content/debug.log
```

Then check logs for:
- Ability registration messages
- REST endpoint processing
- AI provider API calls
- Block generation details

## License

GPL-2.0-or-later

## Changelog

### Version 1.0.0 (2026-06-23)

- ✨ Initial release with Abilities API integration (WP 6.9+)
- ✅ Full backward compatibility with WordPress 6.8 and earlier
- 🔧 Server-side block generation via Ability callback
- 📱 Responsive Gutenberg sidebar component
- 🛡️ Comprehensive error handling and fallbacks
- 📚 Complete end-to-end test plan
- 📖 Detailed technical documentation

# Architecture: Abilities API Integration

## High-Level Overview

The AI Content Builder New plugin follows a **three-tier architecture** that separates concerns and enables seamless WordPress version compatibility:

```
┌─────────────────────────────────────────────────────────────┐
│                                                             │
│  TIER 1: User Interface (Client)                           │
│  ───────────────────────────────────────────────────────   │
│  • Gutenberg sidebar component (React-like)                │
│  • Audio upload via MediaUpload                            │
│  • Generated content insertion via wp.blocks.createBlock() │
│  • Multi-path fallback logic (Priority 1-4)                │
│                                                             │
│  File: editor.js (~420 lines)                              │
│                                                             │
└─────────────────────────────────────────────────────────────┘
                            ↕
                    REST API Boundary
                            ↕
┌─────────────────────────────────────────────────────────────┐
│                                                             │
│  TIER 2: Content Generation (Server)                       │
│  ───────────────────────────────────────────────────────   │
│  • Audio transcription orchestration                       │
│  • Structured JSON generation from transcript             │
│  • Conditional Ability callback invocation                │
│  • Unified response assembly                              │
│                                                             │
│  File: ai-content-builder.php (~500 lines)                 │
│  Route: POST /ai-content-builder/v1/generate              │
│                                                             │
└─────────────────────────────────────────────────────────────┘
                            ↕
             (Optional on WP 6.9+)
                            ↕
┌─────────────────────────────────────────────────────────────┐
│                                                             │
│  TIER 3: Block Generation (Abilities API)                  │
│  ───────────────────────────────────────────────────────   │
│  • Structured content normalization                        │
│  • JSON schema validation                                  │
│  • Block descriptor generation                            │
│  • Centralized registry integration                        │
│                                                             │
│  File: abilities.php (~310 lines)                          │
│  WordPress Version: 6.9+ required                          │
│                                                             │
└─────────────────────────────────────────────────────────────┘
```

---

## Design Principles

### 1. **Separation of Concerns**

| Layer | Responsibility | Location |
|-------|-----------------|----------|
| **UI** | Display, user interaction, state management | editor.js |
| **REST** | Orchestration, business logic, data flow | ai-content-builder.php |
| **Ability** | Data transformation, schema validation | abilities.php |

Each layer is independently testable and maintainable.

### 2. **Graceful Degradation**

The plugin gracefully removes features when they're unavailable:

```javascript
// WordPress 6.9+: Ability present
if ( function_exists( 'wp_register_ability' ) ) {
    wp_register_ability(...);  // ✅ Register Ability
}

// WordPress 6.8 or earlier: Function doesn't exist
// Block continues silently — no errors, feature just unavailable
```

### 3. **Multi-Path Fallback**

The client follows a priority-based insertion strategy to maximize compatibility:

```
Path 1: Blocks from Ability (fastest, most reliable)
        ↓ if empty/unavailable
Path 2: Sections from REST (legacy, proven)
        ↓ if empty/unavailable
Path 3: Plain text parsing (universal, slower)
        ↓ if empty/unavailable
Path 4: Single paragraph (last resort, always works)
```

### 4. **Data-Driven Architecture**

All processing uses plain data structures (not objects or closures):
- Block descriptors: `{name: string, attributes: object}`
- Sections: `{heading, level, paragraphs[], bullet_points[]}`
- REST response: JSON with optional `blocks` field

This enables easy serialization, logging, and schema validation.

---

## Request/Response Flow

### Scenario 1: WordPress 6.9+ (With Abilities API)

```
┌────────────────────────────────────────────────────────────┐
│ USER: Clicks "Generate Content" in sidebar                │
└────────────────┬─────────────────────────────────────────────┘
                 │ setIsLoading(true)
                 ↓
┌────────────────────────────────────────────────────────────┐
│ CLIENT (editor.js)                                         │
│ • apiFetch() POST /ai-content-builder/v1/generate         │
│ • Payload: {audio_id: 123}                                │
│ • Headers: X-WP-Nonce: [CSRF token]                       │
└────────────────┬─────────────────────────────────────────────┘
                 │ HTTP POST
                 ↓
┌────────────────────────────────────────────────────────────┐
│ SERVER: aicb_handle_generate_request()                    │
│ • Validate capability: current_user_can('edit_posts')     │
│ • Load attachment (get_attached_file)                     │
│ • Transcribe: wp_ai_client_prompt($audio)                 │
│ • Generate: wp_ai_client_prompt($transcript, schema)      │
│ • Result: {title, sections}                              │
└────────────────┬─────────────────────────────────────────────┘
                 │ Check: function_exists('aicb_json_to_gutenberg_blocks_callback')
                 │        → YES (Ability loaded)
                 ↓
┌────────────────────────────────────────────────────────────┐
│ ABILITY CALLBACK: aicb_json_to_gutenberg_blocks_callback()│
│ • Input: {title, sections}                                │
│ • Call: aicb_normalize_structured_post()                  │
│   ├─ Sanitize all text fields                             │
│   ├─ Validate heading levels (2 or 3)                     │
│   └─ Result: {title, sections} (clean)                    │
│ • Call: aicb_sections_to_blocks(title, sections)          │
│   ├─ For each section:                                    │
│   │  ├─ Create heading block (if present)                 │
│   │  ├─ Create paragraph blocks (from paragraphs[])       │
│   │  └─ Create list block (from bullet_points[])          │
│   └─ Result: [{name, attributes}, ...]                    │
│ • Return: Block descriptors array                         │
└────────────────┬─────────────────────────────────────────────┘
                 │ Return to REST handler
                 ↓
┌────────────────────────────────────────────────────────────┐
│ SERVER: Assemble Response                                 │
│ • response['title'] = $title                              │
│ • response['blocks'] = $ability_result (block descriptors)│
│ • response['sections'] = $sections (fallback)             │
│ • response['content'] = compose_post_body() (fallback)    │
│ • response['transcript'] = $transcript                    │
│ • REST response: rest_ensure_response($response)          │
└────────────────┬─────────────────────────────────────────────┘
                 │ HTTP 200 + JSON
                 ↓
┌────────────────────────────────────────────────────────────┐
│ CLIENT (editor.js): onGenerate() success branch            │
│ • Parse response (blocks, sections, content, transcript)  │
│ • Set title: editPost({title})                            │
│ • Check: Array.isArray(response.blocks) && .length        │
│   → YES: Use Priority 1 path                              │
│ • Convert: response.blocks.map(b =>                       │
│     createBlock(b.name, b.attributes)                     │
│   )                                                        │
│ • Insert: insertBlocks(gutenbergBlocks)                   │
│ • Show: setNotice({status: 'success', message: '...'})    │
│ • Stop loading: setIsLoading(false)                       │
└────────────────┬─────────────────────────────────────────────┘
                 │ DOM Update
                 ↓
┌────────────────────────────────────────────────────────────┐
│ GUTENBERG EDITOR                                          │
│ • Blocks inserted at cursor position                      │
│ • User can edit, delete, reorder blocks                   │
│ • Success message shown then dismissed                    │
└────────────────────────────────────────────────────────────┘
```

### Scenario 2: WordPress 6.8 or Earlier (Without Abilities API)

```
[Same as above until ABILITY CALLBACK]
                 │ Check: function_exists('aicb_json_to_gutenberg_blocks_callback')
                 │        → NO (functions not registered)
                 ↓
┌────────────────────────────────────────────────────────────┐
│ SERVER: Skip Ability, continue with fallback              │
│ • response['blocks'] = [] (empty, not included)           │
│ • response['sections'] = $sections                        │
│ • response['content'] = compose_post_body()               │
│ • response['transcript'] = $transcript                    │
│ • REST response: rest_ensure_response($response)          │
└────────────────┬─────────────────────────────────────────────┘
                 │ HTTP 200 + JSON (no blocks field)
                 ↓
┌────────────────────────────────────────────────────────────┐
│ CLIENT (editor.js): onGenerate() success branch            │
│ • Parse response (NO blocks field)                        │
│ • Set title: editPost({title})                            │
│ • Check: Array.isArray(response.blocks) && .length        │
│   → FALSE: Skip Priority 1 path                           │
│ • Use: Priority 2 path                                    │
│ • Call: normalizeSectionsPayload(response.sections)       │
│ • Call: buildBlocksFromSections(sections)                 │
│ • Insert: insertBlocks(gutenbergBlocks)                   │
│ • Show: setNotice({status: 'success', message: '...'})    │
│ • Stop loading: setIsLoading(false)                       │
└────────────────┬─────────────────────────────────────────────┘
                 │ DOM Update
                 ↓
┌────────────────────────────────────────────────────────────┐
│ GUTENBERG EDITOR                                          │
│ • Blocks inserted (same quality as WP 6.9+)               │
│ • User experience identical                               │
└────────────────────────────────────────────────────────────┘
```

---

## Data Structure Examples

### Block Descriptor (Generated by Ability)

```javascript
// Input to Ability callback
{
  title: "Building a Blog",
  sections: [
    {
      heading: "Getting Started",
      level: 2,
      paragraphs: ["Write your first post"],
      bullet_points: ["Use headings", "Add images"]
    }
  ]
}

// Output from Ability callback
[
  {
    name: "core/heading",
    attributes: { content: "Building a Blog", level: 2 }
  },
  {
    name: "core/heading",
    attributes: { content: "Getting Started", level: 2 }
  },
  {
    name: "core/paragraph",
    attributes: { content: "Write your first post" }
  },
  {
    name: "core/list",
    attributes: { values: "<ul><li>Use headings</li><li>Add images</li></ul>" }
  }
]
```

### REST Response (Server → Client)

```json
{
  "title": "Building a Blog",
  "blocks": [
    {"name": "core/heading", "attributes": {...}},
    {"name": "core/paragraph", "attributes": {...}}
  ],
  "sections": [
    {
      "heading": "Getting Started",
      "level": 2,
      "paragraphs": ["..."],
      "bullet_points": ["..."]
    }
  ],
  "content": "Plain text version...",
  "transcript": "Raw transcript from audio..."
}
```

---

## Key Functions & Their Roles

### Server-Side (ai-content-builder.php)

| Function | Responsibility | Returns |
|----------|-----------------|---------|
| `init()` | Hook registration | void |
| `register_rest_routes()` | REST endpoint registration | void |
| `aicb_handle_generate_request()` | Main request handler | WP_REST_Response or WP_Error |
| `aicb_dispatch_ai_request()` | Audio transcription + JSON generation | array |
| `compose_post_body()` | Plain-text content assembly (fallback) | string |

### Ability Layer (abilities.php)

| Function | Responsibility | Returns |
|----------|-----------------|---------|
| `aicb_register_ability_category()` | Register category on hook | void |
| `aicb_register_json_to_gutenberg_blocks_ability()` | Register ability on hook | void |
| `aicb_json_to_gutenberg_blocks_callback()` | Ability execution | array\|WP_Error |
| `aicb_normalize_structured_post()` | Input sanitization | array |
| `aicb_sections_to_blocks()` | Conversion logic | array |

### Client-Side (editor.js)

| Function | Responsibility | Returns |
|----------|-----------------|---------|
| `AIContentBuilderSidebar()` | Main sidebar component | JSX/elements |
| `onGenerate()` | Request handler | Promise |
| `buildBlocksFromSections()` | Convert sections to blocks | array |
| `buildBlocksFromFallbackContent()` | Parse plain text to blocks | array |
| `normalizeSectionsPayload()` | Handle various section formats | array |

---

## Security Architecture

### Input Validation

1. **Capability Checks**
   ```php
   current_user_can( 'edit_posts' )  // REST endpoint + Ability
   ```

2. **Nonce Verification**
   ```javascript
   headers: { 'X-WP-Nonce': AICBData.nonce }  // CSRF protection
   ```

3. **Data Sanitization**
   ```php
   sanitize_text_field()      // Headings, paragraphs
   sanitize_textarea_field()  // Longer text
   esc_html()                 // HTML output
   ```

### Output Safety

1. **Block Attributes**
   - All user content passed to `createBlock()` as attributes
   - WordPress automatically handles escaping on render

2. **JSON Responses**
   - Handled by `rest_ensure_response()`
   - Automatic JSON encoding/escaping

---

## Performance Considerations

### Caching & Optimization

- **No client-side caching** of generated content (fresh on each generation)
- **Extended timeouts** only for known AI hosts (preserves performance for other requests)
- **Async/await pattern** prevents UI blocking during long-running requests

### Request Lifecycle

```
User Click
  ↓ (setIsLoading: true)
HTTP Request (300s timeout for AI hosts)
  ↓ Transcription (30-60s typical)
  ↓ Structured generation (10-30s typical)
  ↓ (Ability callback ~1ms if available)
  ↓ Response assembly (~5ms)
Client Processing
  ↓ (Priority logic, block creation)
UI Update
  ↓ (setIsLoading: false, show blocks)
Total: 40-90 seconds typical
```

---

## Extension Points

### Adding New Block Types

1. Extend `aicb_sections_to_blocks()` in abilities.php
2. Update input schema to accept new fields
3. Test in `buildBlocksFromFallbackContent()` if applicable

### Supporting New AI Providers

1. Add provider hostname to timeout allowlist in ai-content-builder.php
2. Ensure provider supports `wp_ai_client_prompt()` interface
3. Test end-to-end flow

### Custom Ability Consumers

External code can invoke the Ability directly (WP 6.9+):

```php
// Get Ability instance
$ability = wp_get_ability( 'ai-content-builder/json-to-gutenberg-blocks' );

// Execute
$result = $ability->execute( [
    'title' => '...',
    'sections' => [...]
] );
```

---

## Version Compatibility Matrix

| WordPress | Abilities API | Block Generation | REST Endpoint | Status |
|-----------|--------------|------------------|---------------|--------|
| 6.7 or earlier | ❌ | ❌ | ✅ | Not tested |
| 6.8 | ❌ | Via sections | ✅ | ✅ Supported |
| 6.9 | ✅ | Via Ability | ✅ | ✅ Supported (recommended) |
| 7.0+ | ✅ | Via Ability | ✅ | ✅ Supported (recommended) |

---

## Testing Strategy

See [TEST_PLAN.md](TEST_PLAN.md) for complete end-to-end test scenarios covering:

1. WordPress 6.9+ (Ability path)
2. WordPress 6.8 (fallback path)
3. Error handling
4. Edge cases

See [CODE_VERIFICATION_REPORT.md](CODE_VERIFICATION_REPORT.md) for:

1. Function definition checklist
2. Hook registration verification
3. Logical flow validation
4. Data type consistency

---

## Conclusion

The AI Content Builder plugin demonstrates how to elegantly integrate WordPress 6.9+ Abilities API while maintaining full backward compatibility with older versions. By layering functionality and using graceful degradation patterns, the plugin provides the best user experience regardless of WordPress version while keeping the codebase maintainable and extensible.

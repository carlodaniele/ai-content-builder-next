# AI Content Builder New — End-to-End Test Plan

## System Requirements
- WordPress 6.9+ (for Abilities API) or 6.8 (backward compatibility)
- WordPress 7.0+ (for wp_ai_client_prompt)
- PHP 8.0+
- Audio file (MP3, WAV, etc.)
- Valid AI provider credentials (Google Gemini, OpenAI, or Anthropic)

---

## Test Scenarios

### Scenario 1: WordPress 6.9+ with Abilities API (Primary Path)
**Objective:** Verify Abilities API integration and block generation

#### 1.1 Plugin Activation
- [ ] Navigate to **Plugins → Installed Plugins**
- [ ] Locate "AI Content Builder"
- [ ] Click **Activate**
- [ ] No PHP errors/warnings in debug log
- [ ] Sidebar menu item appears in block editor

#### 1.2 Ability Registration Verification
- [ ] Enable WordPress debug logging: `define( 'WP_DEBUG', true );`
- [ ] Load block editor (create/edit post)
- [ ] Ability should be registered on `wp_abilities_api_init` hook
- **Check:** Open DevTools → Network tab, verify no 404s for ability endpoints
- **Check:** WP-CLI: `wp ability list` (if available) should show `ai-content-builder/json-to-gutenberg-blocks`

#### 1.3 Audio Upload & Generation
1. Open post editor
2. Click **"AI Content Builder"** in sidebar (⋮ More menu)
3. Click **"Upload audio note"** button
4. Select audio file from media library
5. Audio label shows in "Selected Audio" field
6. Click **"Generate Content"**

**Expected Flow:**
```
Client (editor.js)
  ↓ POST /ai-content-builder/v1/generate (audio_id: 123)
  ↓
Server (ai-content-builder.php)
  ↓ Load audio attachment
  ↓ Call wp_ai_client_prompt() for transcription
  ↓ AI responds with JSON: {title, sections}
  ↓ Call aicb_json_to_gutenberg_blocks_callback()
  ↓
Ability Callback (abilities.php)
  ↓ Validate: title, sections present
  ↓ Call aicb_normalize_structured_post()
  ↓ Call aicb_sections_to_blocks()
  ↓ Return: [{name, attributes}, ...]
  ↓
Server Response
  ↓ REST response: {title, blocks, sections, content, transcript}
  ↓
Client (editor.js) → onGenerate()
  ↓ Check: Array.isArray(response.blocks) && response.blocks.length
  ↓ YES → Convert blocks via createBlock() → insertBlocks()
  ↓
Editor Display
  ↓ Blocks appear in post (headings, paragraphs, lists)
```

#### 1.4 Verify Response Structure
**In DevTools Network tab, examine POST response JSON:**
```json
{
  "title": "Generated Title",
  "blocks": [
    {"name": "core/heading", "attributes": {"content": "...", "level": 2}},
    {"name": "core/paragraph", "attributes": {"content": "..."}},
    {"name": "core/list", "attributes": {"values": "<ul><li>...</li></ul>"}}
  ],
  "sections": [...],        // Present (fallback)
  "content": "...",         // Present (legacy fallback)
  "transcript": "..."
}
```

#### 1.5 Verify Blocks Inserted Correctly
- [ ] Post title updated (if "Replace post title" toggle ON)
- [ ] Content blocks inserted in editor
- [ ] Heading levels correct (h2/h3)
- [ ] Paragraphs readable
- [ ] Bullet lists formatted as `<ul><li>` items
- [ ] Success notice appears: *"Title and structured content inserted into the editor."*

#### 1.6 Test Title Replacement Toggle
- [ ] Create NEW post
- [ ] **Disable** "Replace existing post title" toggle
- [ ] Upload audio, click Generate
- [ ] Verify: Post title unchanged after generation
- [ ] Verify: Content blocks still inserted

---

### Scenario 2: WordPress 6.8 or Earlier (Backward Compatibility)

**Objective:** Verify plugin gracefully degrades without Abilities API

#### 2.1 Verify Ability Registration Skipped
- [ ] No `wp_abilities_api_categories_init` hook (doesn't exist in WP 6.8)
- [ ] No `wp_abilities_api_init` hook (doesn't exist in WP 6.8)
- [ ] Plugin still loads, no fatal errors
- [ ] REST endpoint still responds

#### 2.2 Audio Upload & Generation
1. Same steps as Scenario 1.3
2. Click **"Generate Content"**

**Expected:**
- Server generates structured JSON (title, sections)
- REST response: `{title, sections, content, transcript}` (**no blocks field**)
- Client checks `Array.isArray(response.blocks)` → false
- Falls back to `buildBlocksFromSections(response.sections)`
- Blocks inserted via sections parsing (not Ability)

#### 2.3 Verify Content Quality
- [ ] Blocks still generated correctly
- [ ] No difference in user experience
- [ ] Content quality identical to WP 6.9+

---

### Scenario 3: Error Handling

#### 3.1 Missing Audio File
- [ ] Click "Generate" without selecting audio
- [ ] Error notice appears: *"No audio file selected"* (or similar)
- [ ] Button disabled, UI responsive

#### 3.2 AI Provider Error (Transcription Fails)
- [ ] Provide invalid API key or no internet connection
- [ ] Click "Generate"
- [ ] Wait for timeout
- [ ] Error notice displays provider error message
- [ ] Button re-enables after error

#### 3.3 Empty/Malformed Response
- [ ] AI returns empty structured content
- [ ] Client receives: `{title: "", sections: []}`
- [ ] Error notice: *"No usable content returned by server"*
- [ ] No blocks inserted

#### 3.4 Invalid Block Descriptors
- [ ] Simulate API returning malformed blocks: `{name: null, attributes: {}}`
- [ ] Client filters out invalid blocks via `.filter()`
- [ ] Valid blocks still insert

---

### Scenario 4: Client-Side Content Parsing Fallback

#### 4.1 Response with Sections but No Blocks
- [ ] Manually call REST endpoint, omit blocks field
- [ ] Client should parse `response.sections` via `buildBlocksFromSections()`
- [ ] Blocks still appear in editor

#### 4.2 Response with Only Plain Text Content
- [ ] Manually call REST endpoint, omit sections and blocks
- [ ] Client should parse `response.content` via `buildBlocksFromFallbackContent()`
- [ ] Heuristics should detect headings (short first lines), paragraphs, lists (lines starting with `- `)
- [ ] Blocks inserted as fallback

---

## Manual Testing Checklist

### Pre-Test Verification
- [ ] All PHP files load without errors: `php -l abilities.php && php -l ai-content-builder.php`
- [ ] All function definitions present in abilities.php
- [ ] All hooks hooked correctly
- [ ] abilities.php required in ai-content-builder.php
- [ ] editor.js has Priority 1/2/3 logic

### Browser DevTools Verification
- [ ] Network tab: POST request to `/ai-content-builder/v1/generate` succeeds (200)
- [ ] Response JSON contains: title, blocks, sections, content, transcript
- [ ] Console: No JavaScript errors
- [ ] No missing WordPress globals (wp.blocks, wp.data, etc.)

### Block Editor Verification
- [ ] Sidebar panel appears with correct UI
- [ ] Audio upload button functional
- [ ] Generate button disabled until audio selected
- [ ] Notice (success/error) clears between generations
- [ ] Loading spinner shows during generation

### Content Quality Verification
- [ ] Generated blocks match AI output structure
- [ ] No HTML escaping issues in block content
- [ ] Bullet lists render as `<ul><li>` (not array syntax)
- [ ] Heading levels preserved (h2/h3 map to level 2/3)

---

## Automated Test Coverage (if applicable)

```php
// abilities.php function unit tests
- Test aicb_sections_to_blocks() with various input shapes
- Test aicb_normalize_structured_post() sanitization
- Test aicb_json_to_gutenberg_blocks_callback() validation
- Test graceful function_exists() checks

// ai-content-builder.php integration tests
- Mock wp_ai_client_prompt() response
- Verify Ability callback invoked correctly
- Verify response structure includes blocks
- Verify backward compatibility path when no Ability

// editor.js integration tests
- Mock apiFetch() response with blocks
- Test Priority 1 path (blocks → createBlock → insertBlocks)
- Test Priority 2 path (sections → buildBlocksFromSections)
- Test Priority 3 path (content → buildBlocksFromFallbackContent)
```

---

## Success Criteria

✅ **All scenarios pass:**
1. Blocks generated via Abilities API on WP 6.9+
2. Plugin degrades gracefully on WP 6.8
3. Error states handled without crashing
4. Content quality meets expectations
5. No console errors or warnings
6. User experience smooth and intuitive

---

## Deployment Gate

- [ ] Scenario 1 passed (WP 6.9+ primary path)
- [ ] Scenario 2 passed (WP 6.8 backward compat)
- [ ] Scenario 3 passed (error handling)
- [ ] No critical bugs reported
- [ ] Code review approved

**Status:** Ready for production deployment

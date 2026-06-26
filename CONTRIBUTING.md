# Contributing to AI Content Builder New

Thank you for your interest in contributing to the AI Content Builder plugin! This document outlines the development workflow and guidelines.

## Getting Started

1. **Fork the repository** on GitHub
2. **Clone locally:**
   ```bash
   git clone https://github.com/your-username/ai-content-builder-next.git
   cd ai-content-builder-next
   ```

3. **Create a feature branch:**
   ```bash
   git checkout -b feature/your-feature-name
   ```

## Development Environment

### Requirements
- WordPress 6.8+ (6.9+ recommended)
- PHP 8.0+
- Active AI provider configured in Settings > Connectors
- Modern browser with DevTools

### File Structure
```
ai-content-builder-next/
├── ai-content-builder.php      # Main plugin (edit carefully)
├── abilities.php               # Abilities API (WordPress 6.9+)
├── editor.js                   # Gutenberg sidebar component
├── README.md                   # User-facing documentation
├── ARCHITECTURE.md             # Technical design document
├── TEST_PLAN.md                # End-to-end test scenarios
├── CODE_VERIFICATION_REPORT.md # Structural integrity report
└── CONTRIBUTING.md             # This file
```

## Code Style & Standards

### PHP (ai-content-builder.php, abilities.php)

- **Standard:** WordPress Coding Standards (WPCS)
- **Type hints:** PHP 8.0+ (e.g., `string $title, array $sections`)
- **Return types:** Explicit (e.g., `: array`, `: void`)
- **Docblocks:** PHPDoc format with full parameter/return documentation
- **Sanitization:** Always sanitize user input (`sanitize_text_field`, `sanitize_textarea_field`)
- **Escaping:** Always escape output (`esc_html`, `esc_attr`)

Example:
```php
/**
 * Converts normalized structured content into Gutenberg blocks.
 *
 * @param string $title Title of the post.
 * @param array  $sections Array of section objects.
 * @return array Array of block descriptors {name, attributes}.
 */
function aicb_sections_to_blocks( string $title, array $sections ): array {
    // ...
}
```

### JavaScript (editor.js)

- **Standard:** WordPress JavaScript Coding Standards
- **Format:** ES6+ (modern syntax)
- **Comments:** JSDoc for functions, inline for complex logic
- **No build step:** Pure vanilla JS, no transpilation
- **Global scope:** Wrapped in IIFE to avoid pollution

Example:
```javascript
/**
 * Converts API sections payload into native Gutenberg blocks.
 *
 * @param {Array} sections Structured section array.
 * @return {Array} Gutenberg block objects.
 */
function buildBlocksFromSections( sections ) {
    if ( ! Array.isArray( sections ) ) {
        return [];
    }
    // ...
}
```

## Making Changes

### 1. Adding Features

**Before editing:**
1. Check TEST_PLAN.md for coverage
2. Review ARCHITECTURE.md to understand data flow
3. Identify affected files (server, ability, client, or all three)

**For server-side changes:**
- Update ai-content-builder.php
- Modify REST response if data structure changes
- Update abilities.php if input/output schema changes

**For client-side changes:**
- Update editor.js
- Ensure Priority logic (blocks → sections → content) still works
- Test in both modern and legacy browsers

**For Abilities API changes:**
- Update abilities.php
- Add function_exists() guards for backward compatibility
- Update TEST_PLAN.md if schema changes

### 2. Backward Compatibility

**Critical:** Maintain support for WordPress 6.8 and earlier.

```php
// ✅ GOOD: Silent fallback
if ( ! function_exists( 'wp_register_ability' ) ) {
    return;
}

// ❌ BAD: Will break on WP 6.8
wp_register_ability( ... );  // Fatal if function doesn't exist
```

### 3. Testing Your Changes

Follow TEST_PLAN.md scenarios:

1. **WordPress 6.9+ test:**
   - Audio upload → blocks generated via Ability → inserted
   - DevTools: Verify `response.blocks` populated

2. **WordPress 6.8 test:**
   - Audio upload → blocks via sections → inserted
   - DevTools: Verify `response.blocks` absent
   - Content quality must match 6.9+ version

3. **Error handling:**
   - Missing audio → error notice
   - AI provider error → error notice with details
   - Malformed response → graceful fallback

4. **Edge cases:**
   - Empty sections → single paragraph
   - Invalid heading levels → normalized to 2
   - Ampersands in content → properly escaped

## Submitting Changes

### 1. Commit Messages

Follow conventional format:

```
type(scope): brief description

Longer explanation if needed, wrapped at 72 characters.

Fixes #123
Related to #456
```

**Types:** feat, fix, refactor, docs, test, chore

**Example:**
```
feat(abilities): support custom block types

- Extend aicb_sections_to_blocks() to handle images
- Add image schema to input validation
- Update TEST_PLAN.md with image handling tests

Fixes #42
```

### 2. Pull Request

1. **Title:** Follow commit message format
2. **Description:** Link to issues, explain changes
3. **Testing:** Describe test scenarios completed
4. **Backward compat:** Confirm WP 6.8+ still works

**PR Template:**
```markdown
## Changes
- [ ] Feature/fix description
- [ ] Related issue: #123

## Testing
- [x] WordPress 6.9+ (Abilities path)
- [x] WordPress 6.8 (fallback path)
- [x] Error handling
- [x] Manual browser testing

## Backward Compatibility
- [x] Works on WP 6.8 (verified)
- [x] No breaking changes
- [x] function_exists() guards added
```

### 3. Code Review Checklist

**Before requesting review:**
- [ ] Code follows style guide
- [ ] Type hints complete
- [ ] Docblocks updated
- [ ] Backward compat maintained
- [ ] Test scenarios covered
- [ ] No console errors
- [ ] No debug logs left
- [ ] Comments explain *why*, not *what*

**Reviewers will check:**
- [ ] Logic correctness
- [ ] Security (sanitization, escaping, permissions)
- [ ] Performance impact
- [ ] Test coverage
- [ ] Documentation accuracy

## Documentation

### When to Update Documentation

| File | When | What |
|------|------|------|
| README.md | Feature added/removed | User-facing documentation |
| ARCHITECTURE.md | Data flow changes | Technical design |
| TEST_PLAN.md | New test scenarios | Test coverage |
| CODE_VERIFICATION_REPORT.md | Structural changes | Verification checklist |
| Inline comments | Complex logic | Explain *why* |
| Docblocks | Function signature changes | Parameters, returns, behavior |

### Documentation Standards

- Use clear, concise language
- Include code examples where helpful
- Keep diagrams up-to-date
- Link to related sections
- Explain both happy path and error paths

## Common Development Tasks

### Debugging a Feature

```javascript
// editor.js: Add logging to Priority logic
console.log( 'response.blocks:', response.blocks );
console.log( 'Array check:', Array.isArray( response.blocks ) );
console.log( 'Length check:', response.blocks.length );
```

```php
// abilities.php: Log Ability invocation
error_log( 'Ability called with: ' . wp_json_encode( $args ) );
error_log( 'Blocks generated: ' . count( $blocks ) );
```

### Testing Backward Compatibility

1. **Disable Abilities API** (simulate WP 6.8):
   ```php
   // In abilities.php, temporarily comment out:
   // add_action( 'wp_abilities_api_init', ... );
   ```

2. **Verify fallback path:**
   - Upload audio
   - Check REST response lacks `blocks` field
   - Confirm `buildBlocksFromSections()` used

### Adding a New AI Provider

1. Add hostname to timeout allowlist in ai-content-builder.php:
   ```php
   'new-provider.api.com'  // Add this
   ```

2. Test full flow with new provider

3. Document in README.md technical notes

## Performance Considerations

- **Don't add heavy dependencies** (plugin should be lightweight)
- **Minimize client bundle** (editor.js should stay under 15KB)
- **Cache intelligently** (avoid redundant API calls)
- **Timeout carefully** (don't hang UI longer than necessary)

## Security Checklist

Before submitting PR:

- [ ] User input sanitized (`sanitize_*()`)
- [ ] Output escaped (`esc_*()`)
- [ ] Capability checked (`current_user_can()`)
- [ ] Nonce verified (handled by WordPress REST)
- [ ] No hardcoded credentials
- [ ] No sensitive data in comments/logs
- [ ] SQL injection protected (using prepared statements)

## Questions or Need Help?

- **Issues:** Open a GitHub issue with clear description
- **Discussions:** Use GitHub Discussions for design questions
- **Code review:** Ask for feedback on draft PRs

## License

By contributing, you agree that your contributions will be licensed under GPL-2.0-or-later (same as the plugin).

---

## Recognition

Contributors will be recognized in:
- CHANGELOG.md
- GitHub commit history
- README.md (if significant contribution)

Thank you for contributing to AI Content Builder! 🙏

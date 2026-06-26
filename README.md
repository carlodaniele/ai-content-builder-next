# AI Content Builder Next

Plugin WordPress che converte un file audio in blocchi Gutenberg.

## Cosa fa

- Trascrive un audio (`audio_id`)
- Genera contenuto strutturato (`title`, `sections`)
- Converte in blocchi Gutenberg (`blocks`)

## Endpoint usati

1. Primario (Abilities API)
- `POST /wp-json/wp-abilities/v1/ai-content-builder/audio-to-gutenberg-blocks/run`

2. Fallback compatibilità
- `POST /wp-json/ai-content-builder/v1/generate`

Il fallback richiama la stessa callback server-side (nessuna duplicazione della pipeline AI).

## Requisiti

- WordPress 7.0+
- PHP 8.0+
- Provider AI configurato in Settings > Connectors

## Payload input

```json
{ "audio_id": 1234 }
```

## Payload output

```json
{
  "title": "string",
  "sections": [],
  "blocks": [],
  "transcript": "string"
}
```

## Errori principali

- `missing_audio_id` (400)
- `audio_not_found` (404)
- `invalid_audio_type` (400)
- `audio_path_missing` (404)
- `audio_read_failed` (500)
- `no_supported_model` (400)
- `empty_transcript` (500)
- `invalid_ai_json` (500)
- `empty_structured_content` (500)
- `ai_disabled` (403)

## File principali

- `abilities.php`: pipeline AI + registrazione ability
- `ai-content-builder.php`: bootstrap plugin + route fallback
- `editor.js`: UI editor + fallback client automatico

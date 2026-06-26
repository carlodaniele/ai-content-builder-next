# Test Plan (Essenziale)

## Prerequisiti

- Plugin attivo
- Utente con `edit_posts`
- Provider AI attivo
- `audio_id` valido

## 1) Discovery

```bash
curl -s https://example.com/wp-json/ | jq '.namespaces'
```

Verifica presenza di:
- `ai-content-builder/v1`
- `wp-abilities/v1` (se disponibile)

## 2) Happy path endpoint primario

```bash
curl -i -X POST \
  -u "USER:APP_PASSWORD" \
  -H "Content-Type: application/json" \
  -d '{"audio_id":1234}' \
  "https://example.com/wp-json/wp-abilities/v1/ai-content-builder/audio-to-gutenberg-blocks/run"
```

Atteso: `200` + `title, sections, blocks, transcript`.

## 3) Happy path endpoint fallback

```bash
curl -i -X POST \
  -u "USER:APP_PASSWORD" \
  -H "Content-Type: application/json" \
  -d '{"audio_id":1234}' \
  "https://example.com/wp-json/ai-content-builder/v1/generate"
```

Atteso: `200` + stesso payload.

## 4) Error path minimi

Missing audio_id:

```bash
curl -i -X POST \
  -u "USER:APP_PASSWORD" \
  -H "Content-Type: application/json" \
  -d '{}' \
  "https://example.com/wp-json/ai-content-builder/v1/generate"
```

Atteso: `400` + `missing_audio_id`.

Non audio:

```bash
curl -i -X POST \
  -u "USER:APP_PASSWORD" \
  -H "Content-Type: application/json" \
  -d '{"audio_id":5678}' \
  "https://example.com/wp-json/ai-content-builder/v1/generate"
```

Atteso: `400` + `invalid_audio_type`.

## 5) UI fallback

In editor, avvia Generate e verifica su Network:
- prova endpoint ability
- se non trovato, chiamata fallback

Atteso: contenuto inserito senza errore bloccante.

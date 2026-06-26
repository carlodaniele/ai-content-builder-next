# Architecture (Essenziale)

## Struttura

1. Client (`editor.js`)
- Upload audio
- Chiamata endpoint primario
- Fallback automatico se `rest_no_route`

2. Server pipeline (`abilities.php`)
- Validazione input/audio
- Trascrizione
- Generazione struttura
- Conversione blocchi
- Response uniforme

3. Transport compat (`ai-content-builder.php`)
- Route fallback `/ai-content-builder/v1/generate`
- Delega alla stessa callback ability

## Strategia endpoint

- Primario: `/wp-json/wp-abilities/v1/ai-content-builder/audio-to-gutenberg-blocks/run`
- Fallback: `/wp-json/ai-content-builder/v1/generate`

## Contratto response

`{ title, sections, blocks, transcript }`

## Obiettivo

- Pipeline unica
- Compatibilità runtime
- UX editor invariata

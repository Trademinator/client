# Translating Trademinator Client

The bundled `en.json` defines the shared vocabulary in neutral English. Use
the language manager's `--template=es` option to export a complete Spanish
template. Keep each key unchanged, translate its value and omit any entries
you have not translated. Keep named placeholders such as `:count` intact.

A partial Spanish package can look like this.

```json
{
    "format": 1,
    "package": "trademinator/client/es",
    "version": "1.0.0",
    "messages": {
        "sign_in": "Iniciar sesión",
        "market": "Mercado",
        "activity_count": "Eventos registrados: :count"
    }
}
```

Use two or three lowercase letters for a language. To override a base language
for one region, use a suffix such as `es-MX` or `es-419`. The Client looks up
each message in the regional package, then the base language, then neutral
English. The bundled English dictionary stays available even if an installed
package is missing or damaged.

## Sharing and updating a package

Use UTF-8 JSON with plain text, a three-part version number and the four
fields shown above. The maximum size is 256 KiB per package and 1,024 bytes
per message. The installer checks keys against the bundled dictionary.
Avoid HTML, control characters and executable files.

A maintainer can distribute the JSON as a GitHub release asset alongside its
SHA-256 digest. Download the file from a trusted maintainer and supply a
trusted digest through `--sha256` when installing it with `--install=PATH`.
The Client installs packages in the selected instance only. Installing another
version for that locale replaces it after validation. Keep the previous
download if you want to roll back. Use `--remove=es` to remove Spanish.

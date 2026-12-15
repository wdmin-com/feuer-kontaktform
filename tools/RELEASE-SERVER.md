# Update-Server (nur Entwicklung, nicht im Plugin-ZIP)

Webordner je Plugin: `wdmin.com/projekt/plugins/<plugin-slug>/`, ohne Unterordner für Versionen.

| Datei | Inhalt |
|---|---|
| `update.json` | Version und `download_url`; zuletzt hochladen |
| `<slug>.zip` | aktuelle Version |
| `<slug>-<version>.zip` | dieselbe Datei mit Versionsnummer (optional) |
| `index.php` | Produktseite |

Alte Installationen (Feuer-Kontaktform bis 3.10.0, Feuer-Cookie bis 2.0.7) lesen weiter die alten Adressen:

- Feuer-Kontaktform: **nicht umleiten.** Der alte Updater nimmt nur Pakete unter der alten Adresse an. Dort muss eine eigene `update.json` mit altem Paketpfad und das ZIP liegen.
- Feuer-Cookie: Eine Umleitung der alten `update.json` auf die neue wäre möglich.

Testserver: Konstante `FEUER_KONTAKTFORM_UPDATE_BASE` bzw. `FEUER_COOKIE_UPDATE_BASE` in der `wp-config.php` (https).

Ablauf: Version erhöhen, `tools\build-release.ps1` ausführen, ZIP hochladen, danach `update.json`.

# tModLoader Manager für Pelican

Plugin für das [Pelican Panel](https://pelican.dev). Server mit dem tModLoader-Egg bekommen eine Seite **Mods**:

- **Liste hochladen:** `install.txt`, `enabled.json` oder beide. Laden, prüfen und aktivieren läuft danach von allein.
- **Steam Workshop** durchsuchen und Mods samt Abhängigkeiten installieren.
- **Mods hinzufügen** über Links, IDs oder Sammlungen.
- **Aktualisieren**, einzeln oder alle zusammen.
- Aktivieren, deaktivieren, entfernen und die letzte Änderung zurücknehmen.

Die Seite nutzt Tabellen und Dialoge des Panels und liegt auf Deutsch und Englisch vor.

**Version 1.0.3** für Pelican 1.0.1 und Wings 1.0.0. Was geprüft ist und warum es so gebaut ist, steht im [Plan](PLAN.md).

## Installation

1. Im Adminbereich unter Plugins „Von URL importieren“ wählen und `https://github.com/peterzw98/pelican-tmodloader-manager/archive/refs/heads/main.zip` eintragen. Alternativ `plugin.json`, `config`, `database`, `lang` und `src` nach `plugins/tmodloader-manager` kopieren. Die Dateien müssen dem Benutzer des Webservers gehören.
2. Beim Plugin auf „Installieren“ klicken oder im Panelverzeichnis `php artisan p:plugin:install tmodloader-manager` ausführen.
3. Den Steam-Schlüssel über das Zahnrad beim Plugin eintragen.

**Update:** Gibt es eine neue Version, zeigt die Plugin-Liste das an. In den drei Punkten beim Plugin „Aktualisieren“ wählen. Dieselbe Adresse noch einmal zu importieren geht auch. Wer Dateien kopiert, wiederholt Schritt 2. Vorher müssen laufende Änderungen abgeschlossen sein.

| Variable | Bedeutung |
|---|---|
| `TMM_STEAM_KEY` | [Steam-Schlüssel](https://steamcommunity.com/dev/apikey), optional. Geht auch im Panel, siehe unten. Ohne ihn fehlen die Suche, automatisch ergänzte Abhängigkeiten und das Hochladen einer `enabled.json` ohne `install.txt`. |
| `TMM_EGGS` | UUIDs der Eggs, mit Komma getrennt. Standard ist das [tModLoader-Egg](https://github.com/pelican-eggs/games-standalone/tree/main/terraria/tmodloader) von Pelican. |
| `QUEUE_CONNECTION` | Muss `database` sein. |

Den Steam-Schlüssel kannst du auch im Adminbereich unter Plugins über das Zahnrad eintragen, sobald das Plugin installiert ist. Pelican speichert ihn in der `.env` des Panels. Ist er schon in der Umgebung des Containers gesetzt, gilt dieser Wert und das Feld ist gesperrt.

Stehen die Variablen nur in der Datei `.env`, darf das Panel keinen Konfigurationscache verwenden (`php artisan config:cache` oder `optimize`). Laravel liest die Datei dann nicht mehr, und `TMM_STEAM_KEY` und `TMM_EGGS` fehlen. `php artisan config:clear` behebt das. Das offizielle Docker-Image legt keinen solchen Cache an.

Mit dem Steam-Schlüssel sind je Benutzer 1000 Anfragen in der Stunde möglich, für alle zusammen 90.000 am Tag. Steam erlaubt 100.000.

**Backups:** Gibt es schon eine Welt, ist vor Updates, Entfernen, Deaktivieren, Zurücknehmen und Listen ein Backup Pflicht. Pelican legt Server ohne Angabe aber mit einem Backup-Limit von 0 an. Dann läuft die Änderung **ohne** Backup, der Dialog weist darauf hin. Sind alle Plätze belegt oder gab es schon zwei Backups in zehn Minuten (Standard von Pelican), lehnt schon der Dialog die Änderung ab. Backups enthalten auch die Mods, bei großen Listen also mehrere Gigabyte.

## Liste hochladen

Am besten die `install.txt`. Im Spiel: Workshop → Mod Packs → „Save Enabled as New Mod Pack“ → „Open Mod Pack Folder“.

- Die Liste beschreibt, was aktiv sein soll. Andere vorhandene Mods werden ausgeschaltet, aber nicht gelöscht. Was eine Mod aus der Liste braucht, bleibt an.
- Mods, die nur bei Spielern laufen, werden übersprungen und genannt.
- Gibt es zu einem Namen aus der `enabled.json` mehrere Einträge im Workshop, wird keiner davon genommen. Diese Mod per Link hinzufügen.
- Geladen wird immer die aktuelle Fassung aus dem Workshop. Mods, die schon in dieser Fassung auf dem Server liegen, lädt das Plugin nicht noch einmal.

Eigene `.tmod`-Dateien kommen über den Dateimanager nach `mods/`. Danach auf der Seite **Mods einlesen** wählen.

## Vorhandene Mods

Workshop-Mods und `.tmod`-Dateien, die schon auf dem Server liegen, erscheinen sofort als „Nicht eingelesen“. **Mods einlesen** liest Name, Version und Abhängigkeiten, ohne etwas neu zu laden. Ein laufender Server wird dafür gestoppt. Steht eine von Hand hochgeladene Mod auch in einer `install.txt`, nutzt das Plugin die vorhandene Datei, wenn sie die aktuelle Version für dein tModLoader hat. Sonst lädt es die neue zusätzlich aus dem Workshop. Dafür braucht es den Steam-Schlüssel, ohne ihn lädt es die Mod immer. Eine `enabled.json` allein nutzt stets die vorhandene Datei.

Liegen nicht eingelesene Mods auf dem Server, liest jede andere Änderung sie gleich mit ein.

## Verhalten

- Vor jeder Änderung zeigt ein Dialog, was passiert. Ein laufender Server wird sauber gestoppt und auf Wunsch danach gestartet. Solange die Änderung läuft, lässt er sich nicht starten.
- Neue Mods landen zuerst in `.tmodloader-manager/` und werden geprüft. Scheitert eine, bleibt alles beim Alten. Scheitert der Tausch, setzt das Plugin ihn zurück.
- Gelingt auch das nicht, bleibt der Server gesperrt, bis jemand **Erneut zurücksetzen** oder **Sperre aufheben** wählt. Dateien aus so einer Änderung hebt die nächste in `.tmodloader-manager/kept-…` auf. Der Ordner lässt sich löschen, wenn nichts darin fehlt.
- Antwortet der Node am Ende nicht, wiederholt das Plugin das Entsperren bis zu einen Tag lang und startet den Server erst danach. Gelingt es erst nach über einer Stunde, startet er nicht mehr von selbst.
- Eine ungültige `mods/enabled.json` lehnt das Plugin ab, statt alle Mods auszuschalten.
- **Letzte Änderung zurücknehmen** betrifft nur die Mods. Hat der Server die Welt schon mit den neuen Mods gespeichert, hilft nur das Backup.
- Die vorherige Fassung bleibt bis zur nächsten Änderung liegen und braucht so lange Platz.
- Egg, tModLoader und `serverconfig.txt` ändert das Plugin nicht. Eine normale Neuinstallation über das Panel geht weiterhin und behält die Mods.
- tModLoader läuft laut offizieller Doku nicht auf ARM-Nodes. Das Plugin prüft das nicht.
- Mods sind fremder Code und werden nicht auf Schadcode geprüft.

## Rechte

Besitzer und Administratoren dürfen alles. Unterbenutzer brauchen `tmodloader.mods`, dazu die Rechte zum Lesen, Anlegen, Ändern und Löschen von Dateien und zum Sehen und Erstellen von Backups. Bei laufendem Server kommen Stoppen und Starten dazu.

## Zusammen mit Minecraft Manager

Beide Plugins können im selben Panel laufen. Jedes sperrt nur seine eigenen Server.

## Tests

`sh tests/panel.sh` prüft Logik und Einbindung in einem Panel-Container ohne Netz (Podman, mit `ENGINE=docker` auch Docker).

## Lizenz

GPL-3.0-only

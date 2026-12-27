# tModLoader Manager für Pelican: Plan

Stand: 27.12.2026. Ziel: Pelican 1.0.1 und Wings 1.0.0. Version 1 ist umgesetzt, die Bedienung beschreibt die [README](README.md).

Die Aussagen stammen aus Quelltext, Doku, Abfragen der Steam-API und Versuchen in einer Test-VM. Was geprüft ist und was nicht, steht im [Testplan](#testplan).

## Kurzfassung

- Für Pelican gibt es noch keinen Mod-Manager für tModLoader.
- Das Plugin fügt Servern mit dem tModLoader-Egg eine Seite **Mods** hinzu: Mods suchen oder die `install.txt` aus dem Spiel hochladen, Vorschau bestätigen. Laden, prüfen, aktivieren und aktualisieren übernimmt das Plugin.
- Die Mods lädt Valves Programm SteamCMD in einem kurzlebigen Installationscontainer. Das vorhandene Egg bleibt unverändert.
- Der Betreiber hinterlegt einmal einen Steam-Schlüssel. Ohne ihn fehlen die Suche und das Hochladen einer `enabled.json` ohne `install.txt`. Links, Sammlungen, `install.txt` und Updates gehen auch so.

## Was es schon gibt

### Für Pelican

Durchsucht wurden alle 133 Seiten der [offiziellen Pluginliste](https://pelican.dev/plugins) im Volltext, das Repository [pelican-dev/plugins](https://github.com/pelican-dev/plugins) und GitHub. Kein Treffer verwaltet Mods für tModLoader. Private oder sehr neue Plugins können fehlen.

Plugins mit Steam Workshop gibt es nur für andere Spiele:

| Plugin | Spiel |
|---|---|
| [pz-mod-manager](https://github.com/WildBrianNL/pz-mod-manager), [Zomboid Workshop Mods](https://pelican.dev/plugins/zomboid-workshop) | Project Zomboid |
| [ARK Manager](https://pelican.dev/plugins/ark-manager) | ARK |
| [Conan Settings Editor](https://pelican.dev/plugins/conan-settings-editor) | Conan Exiles |
| [DUTC Games](https://pelican.dev/plugins/dutc-games) | Garry's Mod, dazu eine allgemeine Mod Library |

Am nächsten kommt die Mod Library von DUTC Games: Ein Administrator hinterlegt je Mod ein eigenes Bash-Skript, der Besitzer installiert per Klick. Workshop-Suche, Abhängigkeiten und Versionsabgleich für tModLoader gibt es dort nicht. Ob ein Skript SteamCMD ausführen kann, wurde nicht geprüft.

### Außerhalb von Pelican

Diese Lösungen laufen **nicht** in Pelican.

| Lösung | Für | Mods | Hinweis |
|---|---|---|---|
| [Prism Terraria](https://github.com/K3lvin4SY/prism/tree/main/prism-terraria) | Pterodactyl 2.0 | Workshop durchsuchen und installieren | Version 0.1.0, in Entwicklung, braucht Steam-Schlüssel. Keine Lizenz angegeben, Code daher nicht übernehmen. |
| [Terraria von Byteprint](https://github.com/byteprinthq/terraria) | Pterodactyl 2 | Hochladen, schalten, entfernen, kein Workshop-Download | Erst seit 25.12.2026. Die Lizenz verbietet Konkurrenzprodukte, Code daher nicht übernehmen. |
| [tml-panel](https://github.com/KoishiVI2035/tml-panel) | eigenständig | Workshop-Mods | Eigene Weboberfläche |
| [tModLoader Server Loader](https://github.com/Adebush/Tmodloader-server-loader) | eigenständig | Workshop durchsuchen und installieren | MIT, Doku chinesisch |
| [JACOBSMILE/tmodloader1.4](https://github.com/JACOBSMILE/tmodloader1.4) | Docker | Download per Workshop-ID | Keine Weboberfläche für Mods |
| [Offizielles Skript](https://github.com/tModLoader/tModLoader/tree/stable/patches/tModLoader/Terraria/release_extras/DedicatedServerUtils) | Linux, Docker | `install.txt` und `enabled.json` | Kommandozeile |

## Geprüfte Grundlagen

### Mods laden

- Die App-ID ist 1281930. Das [offizielle Skript](https://github.com/tModLoader/tModLoader/blob/stable/patches/tModLoader/Terraria/release_extras/DedicatedServerUtils/manage-tModLoaderServer.sh) (4.0.0.1) meldet sich anonym bei SteamCMD an und ruft je Mod `workshop_download_item 1281930 <ID>` auf. Ein Steam-Konto braucht es dafür nicht.
- Steam liefert für die geprüften Mods keine direkte Download-Adresse, `file_url` ist leer. Das Panel kann sie also nicht selbst laden. SteamCMD muss auf dem Node laufen.
- Mods können groß sein: Calamity 404 MB, die zugehörige Musik 697 MB.
- Der hier genutzte SteamCMD-Weg nennt keine Version. Ein Zurück auf eine alte Mod-Version geht deshalb nur mit selbst aufgehobenen Dateien.

### Dateien auf dem Server

| Datei | Bedeutung |
|---|---|
| `steamapps/workshop/content/1281930/<ID>/` | Workshop-Mod. Ohne `-steamworkshopfolder` sucht der Server laut [Quelltext](https://github.com/tModLoader/tModLoader/blob/stable/patches/tModLoader/Terraria/Social/Steam/WorkshopHelper.TML.cs) genau hier. `workshop.json` muss dabeibleiben. |
| `mods/*.tmod` | Von Hand hochgeladene Mods. Den Ordner legt das Egg mit `-modpath ~/mods` fest. |
| `mods/enabled.json` | Liste der aktiven Mods, mit internem Namen wie `CalamityMod`. |
| `install.txt` | Workshop-IDs, eine je Zeile. Liest nur das offizielle Skript, nicht tModLoader. |
| `tmlversion.txt` | tModLoader-Version eines Mod-Packs. Auch sie liest hier nur das offizielle Skript. |

Zwei Eigenheiten aus [ModOrganizer.cs](https://github.com/tModLoader/tModLoader/blob/stable/patches/tModLoader/Terraria/ModLoader/Core/ModOrganizer.cs):

- Der Server schreibt `enabled.json` beim Start neu und **streicht Namen, deren Mod fehlt**. Das Plugin muss also erst laden und prüfen, dann aktivieren.
- Eine Workshop-Mod kann mehrere Fassungen enthalten, etwa `2026.9/` und `2026.10/`. tModLoader wählt selbst die passende. Deshalb bleibt der Ordner vollständig und nichts wird nach `mods/` kopiert.

### Mod-Packs

- Der Spielclient exportiert ein Mod-Pack mit `install.txt`, `enabled.json`, `tmlversion.txt` und eingefrorenen Kopien der `.tmod`-Dateien ([UIModPacks.cs](https://github.com/tModLoader/tModLoader/blob/stable/patches/tModLoader/Terraria/ModLoader/UI/UIModPacks.cs)).
- Startet der Server mit `-modpack <Name>`, sind nur die Mods aus der JSON-Datei dieses Packs aktiv. Ist ein Mod-Pack im Spiel als aktiv gesetzt, haben dessen eingefrorene Kopien Vorrang.
- Die geladenen Workshop-Mods sind immer die aktuellen, nicht die eingefrorenen des Packs.

### Steam-Schlüssel

| Funktion | Ohne Schlüssel (live getestet) |
|---|---|
| Titel, Bild, Größe, Tags, Änderungsdatum | geht |
| Inhalt einer Sammlung | geht |
| Suche im Panel und Mod-Name → Workshop-ID | abgelehnt (403) |
| Abhängigkeiten vor dem Download über die API | abgelehnt (401) |

Laut [Steam-Bedingungen](https://steamcommunity.com/dev/apiterms) bleibt ein Schlüssel geheim und erlaubt 100.000 Aufrufe am Tag. Die Workshop-Webseite auszulesen wäre ein Ersatz, bricht aber bei jeder Änderung der Seite und entfällt.

Mit Schlüssel kann die [Steam-Suche](https://partner.steamgames.com/doc/webapi/IPublishedFileService) nach Text, Tags und Schlüssel-Wert-Paaren filtern (`required_kv_tags`). tModLoader hinterlegt den internen Mod-Namen als Paar `name` und sucht im Spiel selbst darüber ([SteamedWraps.cs](https://github.com/tModLoader/tModLoader/blob/stable/patches/tModLoader/Terraria/Social/Steam/SteamedWraps.cs)). Mit echtem Schlüssel getestet am 27.12.2026:

- Die Suche nach Text funktioniert, `calamity` ergibt 1955 Treffer. Erst eine Suche mit exaktem Namen ist also eindeutig.
- `CalamityMod` und `MagicStorage` ergeben über `required_kv_tags` je genau einen Eintrag mit der richtigen ID, ein erfundener Name keinen.
- Der Filter wirkt nur als JSON-Liste im Parameter `input_json`. In den anderen getesteten Schreibweisen ignoriert Steam ihn **ohne Fehler** und liefert alle 17.736 Einträge. Das Plugin vergleicht deshalb den Namen in jeder Antwort noch einmal.
- Steam unterscheidet dabei keine Groß- und Kleinschreibung, tModLoader schon. Übernommen wird der Name aus der Antwort.
- Vor dem Download bekannt sind außerdem Abhängigkeiten (`children`, `modreferences`), Client oder Server (`modside`) und die Fassungen je tModLoader-Version (`versionsummary`).
- Der Schlüssel wird im Header `x-webapi-key` angenommen und muss nicht in der Adresse stehen.

### Egg

Unterstützt wird das [tModLoader-Egg](https://github.com/pelican-eggs/games-standalone/tree/main/terraria/tmodloader) aus `pelican-eggs/games-standalone`, UUID `253b07ab-ce86-412c-a285-39c16ba6c62b`. Das alte Repository `pelican-eggs/eggs` ist archiviert.

- Das aktuelle tModLoader braucht .NET 8. Das Egg bietet dieses Image an.
- `latest` installiert die neueste stabile Version. Steht eine Version nicht unter den ersten Einträgen der GitHub-Liste, installiert das Egg **ohne Fehler die neueste**. Das Plugin verlässt sich deshalb nicht auf die Variable `VERSION`.
- Eine Neuinstallation über das Egg ersetzt tModLoader und `serverconfig.txt`. Für einen Mod-Wechsel ist sie ungeeignet.
- Laut offizieller Doku läuft tModLoader nicht auf ARM. Das Plugin prüft die Architektur des Nodes nicht.

## Umfang

### Version 1

- Seite **Mods** auf Servern mit freigegebenem Egg
- **Hochladen:** `install.txt`, `enabled.json` oder beide. Alles Weitere läuft nach einer Bestätigung automatisch.
- **Suche** im Steam Workshop mit Bild, Kurztext und Sortierung
- **Updates:** anzeigen, einzeln oder alle zusammen einspielen
- Hinzufügen über Link, ID oder Sammlung, auch mehrere auf einmal
- Vorschau mit Titel, Größe, Speicherbedarf und Warnungen
- Aktivieren, deaktivieren, entfernen
- Prüfung von Abhängigkeiten und tModLoader-Version vor dem Aktivieren
- Backup, Startsperre, automatischer Rückweg bei Fehlern
- Hochgeladene `.tmod`-Dateien erscheinen als „Manuell hinzugefügt“ und lassen sich schalten. Hochgeladen wird im Dateimanager des Panels.
- Deutsch und Englisch, normale Tabellen und Dialoge des Panels

### Später

1. tModLoader-Version wechseln
2. Mehrere Mod-Packs je Server, Export von `install.txt` und `enabled.json`
3. Mod-Einstellungen bearbeiten
4. Updates ohne Zutun nach Zeitplan

Nicht geplant: tModLoader für Terraria 1.3, TShock, Welten- und Spielerverwaltung.

## Oberfläche

```text
Mods            [Alle aktualisieren (1)] [Liste hochladen] [Mods hinzufügen]
tModLoader 2026.10.3.1 · 3 Mods · Updates zuletzt geprüft vor 5 Minuten

Name                 Version   Quelle               Status
Calamity Mod         2.x       Workshop             Aktiv · Update       ⋮
Calamity Mod Music   2.x       Workshop             Aktiv                ⋮
MeineMod             0.3       Manuell hinzugefügt  Aus                  ⋮
```

- **Liste hochladen** nimmt `install.txt`, `enabled.json` oder beide an.
- **Mods hinzufügen** nimmt Links, IDs und Sammlungen an. Die Suche hat einen eigenen Reiter **Steam Workshop**.
- Jede Änderung zeigt vorher einen Dialog: was geladen wird, wie viel Platz es braucht, ob ein Backup entsteht und ob der Server danach startet.

Versionen im Beispiel sind erfunden.

### Liste hochladen

| Datei | Inhalt | Steam-Schlüssel |
|---|---|---|
| **`install.txt` (empfohlen)** | Workshop-IDs, eindeutig | nicht nötig |
| `enabled.json` | nur Mod-Namen, das Plugin sucht die IDs | nötig |
| beide | IDs aus der einen, aktive Mods aus der anderen | nicht nötig |

Die `install.txt` erzeugt das Spiel: Workshop → Mod Packs → „Save Enabled as New Mod Pack“ → „Open Mod Pack Folder“. Sie enthält die im Spiel aktiven Workshop-Mods.

1. Das Plugin liest die IDs oder sucht sie zu den Namen.
2. Es ergänzt mit Schlüssel fehlende Abhängigkeiten und lässt reine Client-Mods weg. Der Workshop kennzeichnet sie mit einem Tag.
3. Die Vorschau zeigt, was geladen, eingeschaltet, ausgeschaltet und übersprungen wird.
4. Nach **einer** Bestätigung laufen Stoppen, Backup, Laden, Prüfen, Aktivieren und auf Wunsch der Start von allein. Die `enabled.json` des Servers schreibt das Plugin selbst, die Namen liest es aus den geladenen Mods.

Regeln:

- Die Liste beschreibt, was aktiv sein soll. Bei einer `install.txt` allein sind das alle Mods darin. Vorhandene Mods, die nicht darin stehen, werden deaktiviert, aber nicht gelöscht. Die Vorschau nennt sie.
- Gibt es zu einem Namen mehrere Workshop-Einträge, wird die Mod übersprungen und genannt. Das Plugin rät nicht, weil ein Fremder denselben Namen verwenden könnte. Der Benutzer fügt die richtige per Link hinzu.
- Selbst gebaute Mods fehlen in der `install.txt`. Nur mit `enabled.json` kann das Plugin sie nennen. Nicht gefundene Mods verhindern die übrigen nicht, solange keine andere Mod sie braucht. Sie lassen sich als `.tmod` nach `mods/` hochladen.
- Eine `enabled.json` allein wird ohne Steam-Schlüssel abgelehnt. Die Meldung erklärt, wie man die `install.txt` bekommt.
- Geladen wird immer die aktuelle Fassung der Mod, nicht die eingefrorene eines Mod-Packs.

### Updates

- Die Seite vergleicht das Änderungsdatum jeder Workshop-Mod bei Steam mit dem gespeicherten. Das Ergebnis wird fünf Minuten zwischengespeichert. Ein Schlüssel ist dafür nicht nötig.
- **Alle aktualisieren** lädt nur geänderte Mods und tauscht sie in einem Auftrag. Scheitert eine, bleibt der ganze alte Stand.
- Bringt ein Update eine neue Abhängigkeit mit, kommt sie mit Schlüssel automatisch dazu.

## Technik

### Wie die Mods auf den Server kommen

| Weg | Vorteil | Nachteil |
|---|---|---|
| **A. Eigenes Skript im Installationscontainer (gewählt)** | Egg und Startbefehl bleiben gleich. Installationsimage enthält schon die Bibliotheken für SteamCMD. Fehler fallen vor dem Start auf. | Greift in eine interne Panel-Klasse ein und muss bei Panel-Updates geprüft werden. |
| B. Eigenes Egg mit SteamCMD | Nur dokumentierte Funktionen | Server müssen umgestellt werden. Jeder Mod-Wechsel installiert auch tModLoader neu. |
| C. Download bei jedem Start | Kein Eingriff ins Panel | Ersetzt die Startdatei, verzögert den Start. Das .NET-Image enthält kein SteamCMD. |
| D. Image `steamcmd:dotnet` für den Server | SteamCMD und .NET 8 zusammen | Größeres Image, anderer Startbefehl, Download weiter beim Start |

Bei Weg A fragt Wings das Panel vor einer Installation nach dem Skript. Läuft gerade ein Auftrag des Plugins, antwortet es mit dem eigenen Skript statt dem des Eggs. Das geht über einen Ersatz für [ServerInstallController](https://github.com/pelican/panel/blob/v1.0.1/app/Http/Controllers/Api/Remote/Servers/ServerInstallController.php). In allen anderen Fällen bleibt die Antwort unverändert.

Dabei gilt:

- Das eigene Skript gibt es nur, solange ein Auftrag im Schritt „Laden“ ist und der Server nicht als „wird installiert“ markiert ist. Eine normale Neuinstallation bekommt das Skript des Eggs.
- Vor dem Laden muss eine Anfrage von Wings über das Plugin gelaufen sein. Ist es abgeschaltet, während ein alter Queue-Worker noch läuft, bricht der Auftrag ab. Sonst würde Wings das Skript des Eggs ausführen und tModLoader samt `serverconfig.txt` ersetzen. Genau das ist im Test passiert, bevor es die Prüfung gab.
- Wings nimmt die Anfrage sofort an und holt das Skript erst danach. Endet der Auftrag dazwischen, bekommt es zehn Minuten lang ein leeres Skript statt dem des Eggs.
- Jeder Auftrag hat eine Zufallskennung. Nur ein Bericht mit dieser Kennung zählt, nicht die Fertigmeldung von Wings.
- Auch die Fertigmeldung eigener Aufträge behandelt der Ersatz. Sonst stünde der Server nach einem fehlgeschlagenen Download auf „Neuinstallation fehlgeschlagen“ und wäre im Panel gesperrt. Außerdem bekäme der Besitzer bei jedem Mod-Wechsel eine Nachricht über eine Neuinstallation.
- SteamCMD kommt von Valves Server, wie im offiziellen Dockerfile. Eine Prüfsumme dazu ist nicht bekannt.

### Ablauf einer Änderung

1. **Vorschau:** IDs prüfen, Sammlung auflösen, Namen, Abhängigkeiten und Daten von Steam holen, Platz berechnen. Die Vorschau gilt zehn Minuten.
2. **Sperren:** Rechte erneut prüfen, Auftrag anlegen, laufenden Server nach Bestätigung sauber stoppen, Start sperren.
3. **Backup** des Servers, falls gewählt oder Pflicht.
4. **Laden:** Das Skript lädt neue und geänderte Mods nach `.tmodloader-manager/stage/`. Die laufenden Dateien bleiben unberührt. Zu jeder `.tmod`-Datei legt es eine kleine Datei nur mit Kopf und `Info` ab und vermerkt, ob die Prüfsumme stimmt. Perl dafür ist im Installationsimage vorhanden.
5. **Prüfen:** Das Plugin liest daraus Name, Version, Abhängigkeiten und ob die Mod auf Server oder Client gehört. Ganze Mods holt es nie ins Panel, denn [Wings](https://github.com/pelican/wings/blob/v1.0.0/router/router_server_files.go) liefert Dateien nur vollständig aus, bei Calamity samt Musik 1,1 GB. Dem Rückgabewert von SteamCMD allein vertraut es nicht.
6. **Tauschen:** Alte Ordner nach `.tmodloader-manager/previous/`, neue an ihren Platz, dann `enabled.json` schreiben.
7. **Freigeben:** Bestand speichern, Sperre lösen. Der Server startet, falls im Dialog gewählt. Vorausgewählt ist das, wenn er vorher lief.

Schalten und Entfernen brauchen keinen Download und überspringen Schritt 4.

### Versionen und Abhängigkeiten

- **tModLoader-Version:** Das Skript liest sie aus `tModLoader.dll`, dort steht sie als `1.4.4.9+2026.10.3.1|`. Ein Start vorher ist nicht nötig.
- **Passende Fassung:** Die Mod darf nicht für ein neueres Monatsrelease gebaut sein (Jahr und Monat) und muss zur Terraria-Linie 1.4.4 gehören. Gibt es keine, wird nicht getauscht.
- **Abhängigkeiten:** Mit Schlüssel stehen sie schon in der Vorschau und werden mitgeladen. Dasselbe gilt für die passende Fassung: Unpassende Mods lehnt schon die Vorschau ab. Maßgeblich bleibt die `.tmod`-Datei. Ohne Schlüssel sind sie erst nach dem Download bekannt. Fehlt eine, bricht der Auftrag vor dem Tausch ab und nennt sie, zum Beispiel „Calamity Mod braucht CalamityModMusic“. Der Benutzer fügt sie hinzu. Schon geladene Dateien werden dabei wiederverwendet.
- **Mindestversion:** Geprüft wird wie in tModLoader: Mindestens die verlangte Version und gleiche Hauptversion.
- **Schon installierte Abhängigkeiten** schaltet das Plugin beim Aktivieren und bei Listen mit ein.
- **Reine Client-Mods** lädt der Server nicht. Das Plugin überspringt sie und nennt sie.
- **Deaktivieren und Entfernen** wird abgelehnt, solange eine aktive Mod die betroffene Mod braucht.
- **Updates:** Verglichen wird das Änderungsdatum bei Steam. Nach einem Update brauchen auch die Spieler die passende Fassung.
- **Doppelte Mod** in Workshop und `mods/`: Es zählt die höhere Version, wie in tModLoader.

### Aufbau

Vorbild ist `minecraft-manager`: Seite, Vorschau, Auftrag in der Datenbank, Queue, Wings. Kleine Teile werden kopiert und angepasst, eine gemeinsame Bibliothek lohnt sich für zwei Plugins noch nicht.

| Datei in `src/` | Aufgabe |
|---|---|
| `Workshop.php` | Suche, Namen, Sammlungen und Änderungsdaten von Steam |
| `Lists.php` | Links, `install.txt` und `enabled.json` lesen |
| `Preview.php` | Änderung für den Dialog vorbereiten |
| `Plan.php` | Zielzustand, Abhängigkeiten, Reihenfolge der Verschiebungen |
| `Operations.php` | Rechte, Sperre, Bestand |
| `ApplyPlan.php` | Queue-Auftrag mit Tausch und Rückweg |
| `InstallScript.php`, `install.sh` | Festes Skript, lädt Mods und schreibt den Bericht |
| `InstallController.php`, `LockedConfiguration.php` | Antworten des Panels an Wings: Skript und Startsperre |
| `Report.php` | Bericht des Skripts und Eigenschaften der Mods lesen |
| `Disk.php` | Dateien über Wings |
| `Filament/Server/Pages/Mods.php` | Seite |

Beide Plugins sollen im selben Panel laufen. Dafür gilt:

- Eigene Namen: Tabelle `tmm_operations`, Variablen `TMM_…`, Recht `tmodloader.mods`.
- `minecraft-manager` ersetzt schon die Klasse für die Serverkonfiguration, um Starts zu sperren. Ein zweiter Ersatz würde eine der Sperren **still abschalten**. Dieses Plugin umhüllt daher die vorhandene Klasse, statt sie zu ersetzen. Ein eigener Test sichert das ab.

Einstellungen: `TMM_EGGS` (Standard ist die UUID oben) und `TMM_STEAM_KEY`. Die Queue muss wie beim Vorbild `database` sein.

## Sicherheit

- **Rechte:** Unterbenutzer brauchen `tmodloader.mods` und die Pelican-Rechte zum Lesen, Anlegen, Ändern und Löschen von Dateien sowie zum Sehen und Erstellen von Backups. Für automatisches Stoppen und Starten kommen die passenden Pelican-Rechte dazu. Geprüft wird vor jedem Schritt erneut. Das Recht zur Neuinstallation ist nicht nötig, weil nur das feste Skript läuft.
- **Mods sind fremder Code.** Sie laufen im Spielcontainer. Eine Prüfung auf Schadcode findet nicht statt. Der Dialog sagt das. Von Steam gesperrte Einträge werden abgelehnt.
- **IDs** bestehen nur aus Ziffern, höchstens 20. Alles andere wird verworfen. Das offizielle Skript führt Zeilen aus `install.txt` über `eval` aus, deshalb wird es nicht verwendet.
- **Hochgeladene Listen** sind auf 1 MB und 500 Mods begrenzt. Mod-Namen werden nur als Suchwert verwendet, nie als Pfad oder Befehl.
- Das Skript bekommt die IDs aus der Panel-Datenbank, nie aus einer Datei des Servers. Es läuft als root und fasst nur den eigenen Arbeitsordner an. Ist dieser ein symbolischer Link, bricht es ab.
- **`.tmod`-Dateien** werden mit festen Grenzen für Länge, Anzahl und entpackte Größe gelesen.
- Abfragen gehen nur an `api.steampowered.com`, Vorschaubilder kommen von Steam. Beschreibungen erscheinen als reiner Text.
- Der Steam-Schlüssel bleibt in der Umgebung und erscheint weder in Aufträgen noch in Fehlermeldungen.

## Backup und Rückweg

| Fall | Verhalten |
|---|---|
| Neue einzelne Mod oder hochgeladene Liste ohne vorhandene Welt | Backup vorausgewählt |
| Update, Entfernen, Deaktivieren oder hochgeladene Liste bei vorhandener Welt | Backup Pflicht |
| Download oder Prüfung scheitert | Nichts wurde getauscht. Installationsstatus auf normal lassen, Sperre lösen. Geladene Dateien bleiben für den nächsten Versuch liegen und lassen sich löschen. |
| Tausch scheitert | Alte Ordner und `enabled.json` zurücksetzen |
| Rückweg scheitert oder Worker bricht ab | Server bleibt gesperrt, bis jemand wiederholt oder freigibt |
| Mod macht nach dem Start Probleme | „Letzte Änderung zurücknehmen“, solange der alte Ordner da ist |

- Die Welt besteht aus `.wld` und `.twld`. Beide gehören immer zusammen gesichert.
- „Letzte Änderung zurücknehmen“ ändert nur Mods. Hat der Server die Welt schon mit den neuen Mods gespeichert, hilft nur das Backup. Der Dialog sagt das.
- Vorherige Fassungen bleiben bis zur nächsten Änderung liegen und kosten entsprechend Platz. Bei Calamity samt Musik sind das rund 1,1 GB zusätzlich.
- Der Installationscontainer schreibt direkt in den Serverordner. Das Plugin prüft den freien Platz deshalb vorher selbst.

## Risiken

| Risiko | Umgang |
|---|---|
| SteamCMD schlägt gelegentlich fehl oder Steam ist nicht erreichbar | Einmal wiederholen, dann ohne Änderung abbrechen |
| Panel-Update ändert die interne Klasse | Feste `panel_version`, Test je Panel-Version |
| Egg wird geändert | Startbefehl prüfen. Bei anderem Mod-Ordner oder eigenem `-steamworkshopfolder` ablehnen. |
| Steam ändert die Abfragen ohne Schlüssel | Seite bleibt lesbar, Hinzufügen und Updates pausieren |
| Steam-Schlüssel fehlt, ist ungültig oder das Tageslimit erreicht | Klare Meldung. Links und Updates gehen weiter, Suchergebnisse werden kurz zwischengespeichert. |
| Mod-Update zerstört die Welt | Backup-Pflicht, keine automatischen Updates in Version 1 |
| Große Mods brauchen lange | Fortschritt als Schritt anzeigen, Zeitgrenze großzügig wählen |

## Testplan

### Vorversuch

Am 27.12.2026 in der Test-VM mit eigenen Containern ausgeführt, ohne Panel und Wings. Installiert mit dem unveränderten Skript des Eggs, tModLoader 2026.10.3.1. SteamCMD lief im Image `ghcr.io/pelican-eggs/installers:debian`.

| Nr. | Prüfung | Ergebnis |
|---|---|---|
| 1 | Mods anonym laden | Klappt. Eine echte Liste mit 49 Mods (4,7 GB, größte Mod 697 MB) in 403 Sekunden, bei Stichproben mit rund 110 MB Arbeitsspeicher. |
| 2 | Server findet die Mods | Klappt mit den Startparametern des Eggs. Drei Mods aus `steamapps/workshop` geladen, passende Fassung selbst gewählt, Server nach 49 Sekunden bereit. Ein erfundener Name wurde aus `enabled.json` gestrichen. |
| 3 | Falsche ID | SteamCMD meldet `ERROR! Download item … failed (File Not Found).` und lädt die übrigen Mods weiter. **Der Rückgabewert ist trotzdem 0.** |
| 4 | Dateien prüfen | Bei allen 49 Mods stimmt die Prüfsumme in der `.tmod`. Name, Version, Seite und Abhängigkeiten waren lesbar, keine Abhängigkeit fehlte. |
| 5 | Lage von `Info` | Bis zu 32 MB hinter dem Dateianfang (`FargowiltasSouls`). Ein fester Abschnitt reicht nicht. Das Skript liest das Dateiverzeichnis und kopiert nur `Info`. |
| 6 | Reine Client-Mods | Acht von 49, zusammen rund 720 MB. Das Workshop-Tag und die Angabe in der Datei stimmen überein, sie lassen sich also vor dem Download überspringen. |
| 7 | Suche mit Steam-Schlüssel | Klappt, siehe [Steam-Schlüssel](#steam-schlüssel). |

### Mit Panel und Wings geprüft

Am 27.12.2026 mit einem eigenen Panel 1.0.1 und eigenem Wings 1.0.0 in der Test-VM:

| Prüfung | Ergebnis |
|---|---|
| Echte `install.txt` mit 49 Mods | 41 Server-Mods geladen und aktiv, 8 Client-Mods übersprungen, rund 6 Minuten |
| Hinzufügen mit Abhängigkeit, Einlesen vorhandener Mods, Schalten, Entfernen, Update, Zurücknehmen | Klappt. `serverconfig.txt` bleibt unverändert. |
| Laufender Server | Wird sauber gestoppt, gesichert und wieder gestartet. Ein Start mit drei Mods lief durch. Backup enthält Welt und Mods. |
| Download scheitert | Nichts getauscht, Server normal bedienbar |
| Tausch bricht mittendrin ab | Alles zurückgesetzt |
| Auch der Rückweg scheitert | Server bleibt gesperrt, „Erneut zurücksetzen“ stellt alles wieder her |
| Queue-Worker hart beendet, während geladen wird | Auftrag läuft weiter |
| Wings hart neu gestartet, während geladen wird | Auftrag wird nach einer Minute anhand des vollständigen Berichts fertig |
| Plugin abgeschaltet, alter Worker läuft noch | Auftrag bricht ab, bevor Wings etwas installiert |
| Neuinstallation, während Mods laden | Änderung bricht ohne Tausch ab. Wings lehnt die Neuinstallation ab, das Panel zeigt sie als fehlgeschlagen. Ein zweiter Versuch klappt. |
| Sperre aufheben | Server startet wieder, neue Änderungen gehen |
| Normale Neuinstallation | Bekommt das Skript des Eggs, Mods bleiben erhalten |
| Wings angehalten, während der Auftrag die Installation anfordert | Auftrag scheitert, Wings holt danach nur das leere Skript. tModLoader und eine eigene Zeile in `serverconfig.txt` bleiben. |
| Node antwortet beim Entsperren nicht | Das Entsperren wird wiederholt, der Server startet erst danach |
| SteamCMD überschreitet die Frist | Wird abgebrochen, nichts getauscht, Server normal bedienbar. Die Frist war dafür auf neun Sekunden verkürzt, sonst sind es 2 Stunden 40 Minuten. |
| Symbolischer Link in `stage/` | Wird vor dem Laden entfernt, das Ziel bleibt unverändert |
| Zusammen mit `minecraft-manager` 1.0.1 | Beide geladen, Startsperre wirkt |
| Sammlungen | Drei echte mit 23 bis 115 Einträgen richtig aufgelöst, aber nicht installiert |
| Seite im Browser | Reiter, Suche, Filter, Hinzufügen und Hochladen einer `enabled.json`, hell, dunkel und in Handybreite |

Nicht geprüft:

- Start des Servers mit allen 41 Mods. Die Test-VM hat zu wenig Arbeitsspeicher.
- Verbindung eines Spielers
- Volle Platte und abgeschnittenes Netz während des Ladens
- Seite mit einem Unterbenutzer im Browser. Die Rechteprüfung selbst decken die automatischen Tests ab.
- Wiederherstellen eines Backups

### Automatisch, ohne Netz

`tests/panel.sh` prüft im Panel-Container, mit einem nachgebildeten Wings und Steam im Speicher:

- Links, IDs, `install.txt` mit Windows-Zeilenenden, Einschleusungsversuche
- `enabled.json`: gültig, leer, kaputt, mit BOM, unbekannte Namen, reine Client-Mods
- Bericht und `.tmod`-Eigenschaften: abgeschnitten, manipulierte Längen, zu viele Einträge, mehrere Fassungen
- Abhängigkeiten: fehlend, zu alt, falsche Hauptversion, Kreis
- Rechte eines Unterbenutzers, fremder Server, geänderter Startbefehl
- Ganze Aufträge: Einlesen, Hinzufügen, Schalten, Entfernen, Zurücknehmen, Liste, von Hand ersetzte Mods
- Abbruch beim Tausch, hängender Auftrag, „Erneut zurücksetzen“, „Sperre aufheben“
- Skript für Wings: eigenes, leeres nach vorzeitigem Ende, das des Eggs bei normaler Neuinstallation
- Wiederholtes Entsperren, Start erst nach der Bestätigung
- Seite: nur die beiden Auswege bei gesperrtem Server, auch nach gescheiterter Installation oder mit geändertem Startbefehl; offener Dialog bei ungültiger `enabled.json`
- Verschachtelte Sammlungen, Grenzen für Steam-Anfragen, Steam antwortet nicht, volle Backup-Plätze
- Startsperre zusammen mit einem Plugin, das dieselbe Klasse ersetzt

Nicht automatisch geprüft: Rechteentzug mitten im Auftrag, Abbruch an jedem einzelnen Schritt, ein von Steam abgelehnter Schlüssel.

## Entscheidungen

Am 27.12.2026 vom Auftraggeber bestätigt:

| Nr. | Entscheidung |
|---|---|
| 1 | Mods werden über Weg A geladen, im Installationscontainer |
| 2 | Hochladen einer Liste, bevorzugt `install.txt`, Update-Funktion und Suche gehören in Version 1. Ersetzt die Empfehlung, die Suche zu verschieben. |
| 3 | Eine vorherige Mod-Fassung bleibt aufgehoben |
| 4 | Der Vorversuch läuft auf der Test-VM, neben den Tests der anderen Sitzung |
| 5 | Lizenz GPL-3.0-only |

Für Suche und `enabled.json` allein nötig: ein eigener Steam-Schlüssel des Betreibers. Er kommt direkt in die Umgebung des Panels, nicht in einen Chat. Alles andere geht ohne.

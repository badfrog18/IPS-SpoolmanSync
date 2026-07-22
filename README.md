# IPS-SpoolmanSync

Filamentverbrauch der **Creality K2 / K2 Pro (mit CFS)** direkt nach **[Spoolman](https://github.com/Donkie/Spoolman)** buchen – komplett in **IP-Symcon**, ganz **ohne Home Assistant**.

Das Modul pollt den WebSocket des Druckers (nur lesende `get`-Requests, keine Firmware-Eingriffe), ermittelt den Verbrauchszuwachs pro aktivem CFS-Slot und bucht ihn inkrementell nach Spoolman. Dazu gibt es ein Web-Dashboard mit Druckerstatus, Live-Kamera und Slot-Verwaltung.

![SpoolmanSync Web-Dashboard](docs/screenshot-dashboard.png)

## Funktionen

- **Verbrauchsbuchung**: Liest `usedMaterialLength` (echte Extrusion inkl. Start-Spülung) vom K2-WebSocket (`ws://<drucker>:9999`) und bucht das Delta per `PUT /api/v1/spool/{id}/use` nach Spoolman. Spoolman rechnet mm → Gramm über die Filamentdichte.
- **Slot-Zuordnung**: CFS-Slot ↔ Spoolman-Spule über das Spoolman-Extra-Feld `active_tray` (kompatibel zum Schema von HA-basierten SpoolmanSync-Setups).
- **Nachhol-Logik**: Fehlgeschlagene Buchungen (Spoolman offline, Konflikt) gehen nicht verloren, sondern werden beim nächsten Lauf nachgebucht.
- **Material-Check**: Normalisiert Drucker- und Spoolman-Material auf Basisfamilien (PETG+ ≙ PETG, PLA-CF ≙ PLA, Nylon ≙ PA …). Bei Konflikt: Warnung, und im strengen Modus wird nicht gebucht, bis die Zuordnung stimmt.
- **Testmodus**: Solange der Schalter „Buchung aktiv (LIVE)“ aus ist, wird nur geloggt, was gebucht *würde* – ideal zum gefahrlosen Einrichten.
- **Web-Dashboard** (`/hook/spoolman<InstanzID>`):
  - Druckerstatus (Fortschritt, Layer, Restzeit/ETA, Temperaturen, Fluss/Speed, Live-Verbrauch in Gramm)
  - Live-Kamera per WebRTC direkt vom Drucker (Signaling über IPS als Proxy, Video läuft P2P)
  - Slot-Karten mit Restmengen-Balken und Warnungen (< 150 g gelb, < 50 g rot)
  - Spulen-Zuordnung per Dropdown oder Spool-ID
  - **Spule archivieren** mit einem Klick (inkl. Slot-Freigabe, mit Rückfrage)
  - Buchungs-Log, sanfte AJAX-Aktualisierung ohne Seiten-Reload

## Voraussetzungen

- IP-Symcon ab Version 7.0
- Creality K2 / K2 Pro im lokalen Netz (WebSocket Port 9999 erreichbar)
- Eine laufende [Spoolman](https://github.com/Donkie/Spoolman)-Instanz

## Installation

1. In IP-Symcon: **Kern Instanzen → Modules → Hinzufügen** und diese URL eintragen:

   ```
   https://github.com/badfrog18/IPS-SpoolmanSync
   ```

2. Eine neue Instanz **SpoolmanSync** anlegen (Objektbaum → Instanz hinzufügen → „SpoolmanSync“).
3. In der Instanz-Konfiguration Drucker-IP und Spoolman-URL eintragen.
4. Spulen den Slots zuordnen – am einfachsten über das Web-Dashboard: `http://<IPS-IP>:3777/hook/spoolman<InstanzID>` (die genaue URL steht im Konfigurationsformular).
5. Ein paar Drucke im Testmodus beobachten (Buchungs-Log), dann **„Buchung aktiv (LIVE)“** einschalten.

> ⚠️ **Wichtig:** Falls bereits eine andere Anbindung bucht (z.B. SpoolmanSync über Home Assistant), diese vorher deaktivieren – sonst wird der Verbrauch doppelt abgezogen.

## Wie die Zählung funktioniert

- `usedMaterialLength` des Druckers zählt echte Extrusion inklusive Start-Spülung. Bei einem frischen Druck beginnt die Buchungsbasis daher bei 0, damit auch die Spülung erfasst wird.
- Konservative Ausnahmen (Basis = aktueller Zählerstand, keine Rückwirkung): Erstaktivierung des Moduls sowie Zählerstände über der Schwelle „mitten im Druck aufgesetzt“ (Standard 2000 mm) – so entstehen keine Doppelbuchungen.
- Slot-Wechsel während des Drucks (Mehrfarbdruck) werden erkannt: der offene Betrag wird dem bisherigen Slot gutgeschrieben, danach zählt der neue Slot.

## Einbindung in die Visualisierung

Das Dashboard lässt sich z.B. als HTMLBox-Variable mit einem `<iframe src="/hook/spoolman<InstanzID>">` in die Kachelvisualisierung einbetten.

## Grenzen

- Kein automatisches Umhängen der Zuordnung bei physischem Spulenwechsel ohne RFID – die Zuordnung muss dann im Dashboard aktualisiert werden.
- Rund um Druckstart/-ende kann bis zu ein Poll-Intervall Verbrauch bewusst unerfasst bleiben (Under-count statt Doppelbuchung).
- Das Dashboard ist wie alle IPS-WebHooks standardmäßig unauthentifiziert – bei Bedarf in der WebHook-Control-Instanz ein Passwort setzen.

## Lizenz

MIT – siehe [LICENSE](LICENSE).

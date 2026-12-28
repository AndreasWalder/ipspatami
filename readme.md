# Patami Framework

Das Patami Framework ist eine Open Source-Bibliothek für die Heimautomatisierungs-Software [IP Symcon](https://www.symcon.de/) ab Version 4.2.

[Die Dokumentation des Frameworks findest Du hier](https://docs.braintower.de/display/IPSPATAMI).


## Diese angepasste Version

Dieses Repository ist eine eigenständig gepflegte, abgeleitete Version von
[Patami IPS Framework](https://bitbucket.org/patami/ipspatami), ursprünglich
entwickelt von **Florian Wiethoff (Copyright 2017)**. Anpassungen: Andreas Walder.
Die ursprünglichen Urheberrechts- und Lizenzhinweise bleiben erhalten.
Diese Version enthält Änderungen am Alexa Custom Skill Gateway (u. a. APL und
AudioPlayer). Die Lizenz der GPL-gekennzeichneten Framework-Quellen ist
**GPL-2.0-or-later** (GNU GPL Version 2 oder, nach Wahl, jeder späteren Version).
Der vollständige Lizenztext der Version 2 liegt in [LICENSE](LICENSE).
Die Software wird ohne Gewährleistung bereitgestellt.

### Version 3.5, Build 1 — 27.12.2026

* Weiterleitung der neun definierten AudioPlayer-/PlaybackController-Ereignisse
  ohne aktive Sprachsitzung. Unveränderte Intent- und APL-Routen.
* Audio-Ereignisse werden nur an einen explizit ausgewählten Intent desselben
  WebHooks weitergereicht. Keine automatische Weiterleitung an LaunchIntents.
* Prüfung der Skill-ID und einer nicht leeren, exakt passenden Benutzer-ID aus
  `context.System`. Amazon-Signatur (SHA-256), Zertifizierungsstelle, SAN,
  Zertifikatgültigkeit und Zeitstempel werden vor der Ausführung geprüft.
* Antworten auf Audio-Ereignisse enthalten nur zulässige AudioPlayer-Direktiven
  oder ein leeres Antwortobjekt, keine Sprach-/Sitzungsdaten. Sie überschreiben
  nicht die letzte normale Skill-Antwort.
* Bestehende Modul- und Bibliotheks-GUIDs bleiben unverändert.

### Konfiguration (z. B. IPSAlexaHaussteuerung / Hausmusik)

1. Die bestehende Bibliothek über die Symcon-Modulverwaltung aktualisieren.
2. Die Instanz **Alexa Custom Skill WebHook** des gewünschten Skills öffnen.
3. Unter **Alexa AudioPlayer / PlaybackController** die vorhandene
   **Alexa Custom Skill Intent**-Instanz mit dem Action-Skript wählen, das
   Audio-Ereignisse verarbeitet (z. B. GetHaus), dann übernehmen.
   Ohne Auswahl bleiben Audio-Ereignisse deaktiviert.
4. Eine gültige Skill-ID sowie eine nicht leere Benutzer-ID sind erforderlich.
5. AudioPlayer im Alexa Developer Portal aktivieren (falls noch nicht aktiv).
   Geräte mit Display senden auch PlaybackController-Ereignisse. Native
   AudioPlayer-Wiedergabe beendet die Custom-Skill-Sitzung; die APL-Ansicht
   kann nicht währenddessen garantiert geöffnet bleiben.

Beim Test im WebHook-Debug nach `Audio callback` bzw. `Audio callback rejected`
suchen. Der Reverse Proxy muss die HTTP-Header `Signature-256`,
`SignatureCertChainUrl` sowie den ursprünglichen Body unverändert weitergeben.
Falls OpenSSL keinen vertrauenswürdigen CA-Speicher findet, kann die optionale
CA-Zertifikatdatei auf dem Symcon-Server (PEM mit vertrauenswürdigen CA-Wurzeln)
angegeben werden. Die Prüfung wird bei Fehlern nicht umgangen.

**Sicherheit:** Die Signaturprüfung dieser Änderung gilt nur für die neu
hinzugefügten Audio-Ereignisse. Die vorhandenen älteren Intent-/APL-Routen
verwenden weiter ihre bisherige Prüfung; diese Änderung stellt keine
vollständige Sicherheitsprüfung des Frameworks dar.

Amazon-Dokumentation:
[AudioPlayer](https://developer.amazon.com/en-US/docs/alexa/custom-skills/audioplayer-interface-reference.html),
[PlaybackController](https://developer.amazon.com/en-US/docs/alexa/custom-skills/playback-controller-interface-reference.html),
[HTTPS Request Verification](https://developer.amazon.com/en-US/docs/alexa/custom-skills/host-a-custom-skill-as-a-web-service.html).

### Version 3.6, Build 1 — 27.12.2026

Ergänzungen für bestehende Custom Skills. GUIDs, Verbindungen und bestehende
Intent-Konfigurationen werden nicht geändert. Die bisherigen Routen bleiben
standardmäßig aktiv.

* **Alexa – Diagnose / Intent-Zuordnung:** Liste der Intent-Instanzen dieses
  WebHooks samt Action-Skript-ID, Status und fehlenden Standard-Audio-Intents.
  JSON-Export der letzten 60 Anfragen (Typ, Intent, vorhandener Audio-Token,
  Schnittstellen, Signaturstatus, tatsächlich ausgeführte Route, Direktiventypen,
  Dauer und Fehlerklasse). Keine gesprochenen Texte, Stream-URLs, Token oder
  Amazon-IDs. Bei gleichzeitigem Zugriff kann ein Diagnoseeintrag ausfallen.
* **Audio-Sprach-Fallback** (standardmäßig aus): Nur fehlende, signaturgeprüfte
  Standard-Audio-Steuerbefehle mit Audio-Token und Geräte-ID werden an den
  ausdrücklich ausgewählten Audio-Ereignis-Intent desselben WebHooks weitergeleitet.
  Vorhandene Instanzen und integrierte Handler haben Vorrang. Stop, Cancel und
  Repeat werden nicht umgeleitet. Das Action-Skript muss Tokenbesitz und
  Musiksteuerung selbst prüfen. Es werden keine Intents angelegt und keine
  Sprachmodelle in Amazon geändert.
* **APL-UserEvent-Intent** (standardmäßig 0): Optional einen ausdrücklich
  ausgewählten Intent dieses WebHooks für signierte APL-Touch-Ereignisse nutzen.
  Bei Handlerfehlern nicht erneut ausführen. Die bisherige APL-Fallback-Logik
  bleibt bei 0 unverändert.
* **Signaturprüfung normaler Anfragen:** Kompatibel (0, Standard), Beobachten (1),
  Erzwingen (2). Beobachten protokolliert Fehler, ohne den bisherigen Skill
  zu blockieren. Erzwingen erst aktivieren, wenn die realen Anfragen verifiziert
  werden. Audio-Callbacks und neue explizite Routen benötigen immer eine
  erfolgreiche Signaturprüfung. Ein kurzlebiger öffentlicher Zertifikatcache
  spart Downloads; Signatur, Zertifikatskette und Ablauf werden weiter geprüft.
* **Debugschutz** (Standard an): Der WebHook fasst Roh-Requests/-Responses
  strukturell zusammen und blendet bekannte sensible Debugfelder aus. Eigene
  Action-Skripte, andere Module und ältere Debugpuffer bleiben davon unberührt.
  Raw-Debug nur für gezielte lokale Fehlersuche kurzzeitig aktivieren.
* SDK-Getter für Request-Daten, Kontext, unterstützte Schnittstellen, AudioPlayer,
  APL, Intent-Name und Zeitstempel. Zusätzliche optionale Response-Helfer für
  ExecuteCommands, Play, Stop, ClearQueue; keine Änderung an AddDirective.
* PHP-Skript-Interpolation modernisiert, Ausgabepuffer bei Parse-Fehlern
  geschlossen. Sessionlose signierte System-Fehlermeldungen lösen keine
  Aktionen aus. Bestehende Fehlermeldungen werden im Diagnoseexport erfasst.

**Empfohlener Test:** Aktualisieren, Haussteuerung starten, vorhandene Seiten und
Musik testen. Im WebHook die Diagnose aktualisieren, anschließend beim laufenden
Titel „Alexa, nächstes Lied“ sagen sowie die Weiter-Taste betätigen. Der Export
unterscheidet Voice-Intent, PlaybackController und AudioPlayer. Bei einem
fehlenden Audio-Intent kann der optionale Fallback aktiviert werden. In
Beobachten testen, bevor die Signaturprüfung für alle Anfragen erzwungen wird.
Für ein separates APL-Ziel zunächst 0 belassen.

**Grenzen:** Tests mit PHP 8.3/8.4 und simuliertem Symcon-Runtime-Übergang ersetzen
keinen Test mit echten Echo-Geräten. Das Framework enthält weitere ältere Module
und Legacy-Logik (z. B. globaler Repeat-Puffer und APL-Fallback). Diese werden
bewusst nicht pauschal umgebaut. Native AudioPlayer-Sitzungen können nicht
durch Änderungen an Patami dauerhaft zusammen mit einer Custom-Skill-APL-Ansicht
offen gehalten werden.

### 3.7 — verified Alexa house-widget callback routing

Choose **Alexa – optionale Erweiterungen → Haus-Widget-Ereignis-Intent** on the Alexa Custom Skill WebHook instance. Select the existing GetHaus/custom script intent associated with the same WebHook and the actual IPSAlexaHaussteuerung Action script. 0 disables the route. The gateway validates Skill and User IDs from context, matching copies, fresh signed HTTP body and device ID; package/event allowlists and local script ownership are applied. A widget callback does not need a synthetic session. Lifecycle and INLINE responses are silent; a real STANDARD pair session may respond. Existing voice and audio routes are unchanged and widget commands remain subject to the house module's independent device and action permissions. The gateway diagnosis exposes the widget event and configured intent, not raw request IDs or credentials. Verify configuration on the physical Echo after installing the update.


### 3.7 Build 2 — PHP/Symcon compatibility hotfix

- Alexa WebHook debug defaults to redacted during loading and reflection. The instance-only raw debug preference is read only during live HTTP handling and reset in a finally block. No change to signed widget/audio dispatch, selected intent, or existing approval.
- The eight variable registration helpers and two encoded data helpers are protected, not automatically exported as module-prefix script functions. Their internal calls, name updates and profile/presentation handling are unchanged. External scripts that previously depended on these internal helper names should use the supported Symcon APIs instead.
- Object Group invalid rule value/comparison skips the whole rule and does not fall through. Split RGB SetSwitch/SetColor use boolean/integer public script arguments to match the actual driver calls.
- Added PHP 8.3/8.4 reload-debug, internal helper and lint regressions. Legacy public SDK interfaces outside the reported warnings are unchanged.


### 3.7 Build 3 — exported PHP signatures across all modules

This update removes untyped scalar parameters from public functions of all eight
concrete modules and their shared module classes (excluding Symcon's kernel
hooks). Object Group object IDs, scene names and switch values, Scene Switcher
indices, Alexa intent names/types, and gateway diagnostic parameters are typed.
Debug and DebugEx expose string tag/message types; internal mixed debug values are
serialized before reaching that interface to preserve the original behavior.
The raw-debug setting is read via the standard instance configuration API only
during live HTTP processing. Missing/invalid configuration keeps debug protected.
No changes to sessionless routing, signature verification, widget approval or
action selection. Older PHP code still loaded in the kernel during a module
library update may log its previous line numbers; check only fresh events after
the new build is active. Tests exercise all public signatures, mixed debug,
loading without the instance interface, and the existing audio/widget routes.


### 3.7 Build 4 — object parameter compatibility (passive stage)

Intent property reads take the configured class name instead of a PHP object;
the original class-scoped property key and value are unchanged. Gateway error
recording is internal, not exported to the Symcon function registry. The existing
ACSIntent_Execute(WebHookRequest) route remains intentionally untouched until
the real Symcon runtime is tested. To check whether a scalar, request-local
bridge is feasible without serializing an Alexa request, choose "Objektübergabe
passiv prüfen" under Alexa – Diagnose / Intent-Zuordnung. The probe only calls
a one-time local capability check on the configured intent; it does not dispatch
an intent, read a real Alexa request, or actuate devices. The diagnostic result
shared_runtime means the kernel wrappers share the local PHP registry during
the probe. No credentials or capability tokens are exposed. A future transition
requires separate validation of the live signed Alexa widget and voice paths.


### 3.7 Build 5 — scalar Alexa execution bridge

After a passive probe on the physical Symcon server reported shared_runtime,
the remaining ACSIntent_Execute PHP-object parameter is replaced by a string.
InstanceIntent now creates a cryptographically random, 15-second, one-time
capability in a PHP request-local registry, tied to the exact intent instance,
its parent WebHook ID and the original WebHookRequest. The receiving module
consumes the capability before performing an action. Invalid, foreign, expired,
replayed or unclaimed capabilities fail closed; no automatic retry or alternative
action runs. Entries are cleared even on exceptions. Neither the capability nor
the request data is persisted, serialized, sent to Alexa or added to diagnostics.
All existing request identity, signature, widget provenance, audio response,
session handling and configured intent/action routing remain in place.
Direct calls to ACSIntent_Execute with an object are intentionally no longer
supported; module SDK InstanceIntent is the supported internal execution path.
The prior passive probe remains available. No Amazon model or Echo/widget
reconfiguration is required for the library update. Validate on a live Echo
with a read-only voice query, widget refresh and an existing music control.

### 3.7 Build 6 – erweiterter Jalousien-Widget-Vertrag

Die signierte INLINE-Weiterleitung akzeptiert zusätzlich die Blind-Aktionsindizes 3 (Mitte), 4 (Lüften) und 5 (Stop) für EG/OG/ALL. MODE bleibt auf 0/1 und Licht auf 0/1 begrenzt; alte Keller-Befehle bleiben nur im bisherigen Bereich 0–2 kompatibel. `ACSWebHook_GetWidgetActionContractVersion` signalisiert Vertrag 2. Alle Identitäts-, Signatur-, Zeit- und Handlerprüfungen, die skalare Laufzeitübergabe und die Prüfung des Hashes im Hausmodul bleiben unverändert. Kein neuer Aktorzugriff im Gateway.

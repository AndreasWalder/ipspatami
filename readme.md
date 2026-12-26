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

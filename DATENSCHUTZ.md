# Datenschutz: MichaThemeV5 (Shopware 6)

**Entwurf, bitte anwaltlich prüfen lassen.** Grundlage ist nur der Programmcode. Was auf den Gegenstellen (Servern) passiert, wurde nicht geprüft.

## Kurz gesagt

- Favoriten und Hell/Dunkel-Wahl bleiben im Browser des Besuchers.
- Meldungen der Glocke (zum Beispiel „Bestellstatus geändert“) liegen in deiner Shop-Datenbank.
- Videos von YouTube oder Vimeo werden erst nach einem Klick geladen.
- Automatische Updates sind **ab Werk aus**. Erst wenn du sie einschaltest, meldet sich das Plugin bei theme.michael-gahn.de.

## Welche Daten werden gespeichert?

| Daten | Wo |
|---|---|
| Theme-Einstellungen, gegebenenfalls Lizenzcode | Shopware-Konfiguration |
| Meldungen: Titel, Text, Linkziel, bei Bestellungen die Bestellnummer | Tabelle `mgd_notification` |
| Empfänger: interne Kunden-ID, gelesen am, ausgeblendet am | Tabelle `mgd_notification_recipient` |
| Zufällige Installations-ID, Schlüssel, Zwischenspeicher | Shopware-Konfiguration |
| Bilder für die Liste „Weitere Plugins“ | Ordner `var/mgd-kit` |

Die Glocke ist an, solange du sie nicht ausschaltest. Meldungen bei Produktänderungen sind nur an, wenn du sie einschaltest.

## Was passiert beim Deinstallieren?

- Der Eintrag auf der Plattform wird gelöscht (wenn sie erreichbar ist).
- Ohne „Daten behalten“ entfernt das Theme die Einträge des gemeinsamen Grundbausteins (Installations-ID, Schlüssel, Zwischenspeicher).
- Für die beiden Meldungs-Tabellen wurde **keine Löschung im Code gefunden**. Bitte selbst entfernen, wenn sie weg sollen (vorher sichern).

## Was geht wohin?

Diese Verbindungen startet der Server deines Shops, außer bei den Videos. Die Gegenstelle sieht dabei die IP-Adresse des Servers und eine Programmkennung.

| Zweck und Zeitpunkt | Ziel-Adresse | Gesendete Angaben |
|---|---|---|
| Automatische Updates, nur wenn du sie einschaltest: beim Einschalten, Installieren, Aktivieren, Aktualisieren, dann höchstens 1x am Tag | `https://theme.michael-gahn.de/api/v1/updates/michatheme-v5-shopware.json` | Installations-ID, Shopsystem, Shop-Domain, Theme-Version, später zusätzlich der vergebene Schlüssel |
| Abmelden: Schalter aus oder Deinstallation | `https://theme.michael-gahn.de/api/v1/installs` | Produktname, Installations-ID, Schlüssel |
| Klick auf „Jetzt prüfen“ (geht auch mit ausgeschaltetem Schalter) | `https://theme.michael-gahn.de/plugin-updates/michatheme-v5-shopware.json` | keine Shopdaten |
| Update herunterladen, nur auf Klick | `https://theme.michael-gahn.de/download/paket/…`, ersatzweise `github.com` | keine Shopdaten |
| Liste „Weitere Plugins“ samt Bildern | `https://theme.michael-gahn.de/api/v1/recommendations/shopware6.json` | keine Shopdaten |
| Konto verbinden: Statusabfrage, Verbinden und Trennen | `https://theme.michael-gahn.de/api/connect/…` | Produktname, Installations-ID, Schlüssel. Beim Verbinden ruft die Plattform zur Bestätigung deinen Shop auf. |
| Lizenzprüfung, nur mit eingetragenem Lizenzcode | `https://theme.michael-gahn.de/api/license/verify` | Lizenzcode und Domain des Verkaufskanals |
| Video abspielen, nur nach Klick des Besuchers (vom Browser) | `https://www.youtube-nocookie.com/…` oder `https://player.vimeo.com/…` | IP-Adresse und übliche Browserdaten des Besuchers |

Eine Feedback-Funktion wurde im Code nicht gefunden. Schriften liegen beim Theme, sie werden nicht von fremden Schriftdiensten geladen.

**Abschalten:** In der Verwaltung des Themes den Schalter „Automatische Updates“ ausschalten.

## Cookies und Browser-Speicher

| Eintrag (localStorage) | Inhalt |
|---|---|
| `mt-favs` | gemerkte Produkte |
| `mt-mode` | Hell oder dunkel, nur wenn der Besucher selbst umstellt |
| Einträge der Glocke | Kennungen gelesener oder ausgeblendeter Meldungen |

In der Verwaltung werden zusätzlich Ansichtseinstellungen und eine Farbpalette im Browser gemerkt. Eigene Cookies wurden im Theme-Code nicht gefunden.

## Textbaustein für die Datenschutzerklärung

> **Gemerkte Produkte und Darstellung**
> Verantwortlich ist [Name und Anschrift]. Gemerkte Produkte und Ihre Wahl zwischen heller und dunkler Darstellung werden nur im lokalen Speicher Ihres Browsers abgelegt. Sie können die Einträge in Ihrem Browser löschen.
>
> **Mitteilungen**
> Wenn Sie angemeldet sind, informieren wir Sie über Änderungen an Ihren Bestellungen. Dazu speichern wir Ihre Kunden-ID, die Bestellnummer sowie, wann Sie die Mitteilung gelesen oder ausgeblendet haben. Speicherdauer: [Dauer oder Löschregel].
>
> **Videos**
> Videos von YouTube (Google) oder Vimeo werden erst geladen, wenn Sie auf den Start-Knopf klicken. Dann erhält der Anbieter Ihre IP-Adresse und kann eigene Cookies oder Speichereinträge nutzen. Rechtsgrundlagen: [bitte prüfen lassen].

## Nicht geprüft

- Speicherdauer, Protokolle und Empfänger bei theme.michael-gahn.de, github.com, YouTube und Vimeo.
- Demo-Import, Kind-Themes und eigene Anpassungen.

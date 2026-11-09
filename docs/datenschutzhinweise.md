# Datenschutzhinweise

> **Entwurf – vor Veröffentlichung von der/dem Datenschutzbeauftragten prüfen lassen.**
> Platzhalter stehen in `[eckigen Klammern]`. Die technischen Angaben (Fristen,
> gespeicherte Daten) entsprechen dem Stand des Webservice vom 06.11.2026; ändern
> sich `config/config.php` oder die gespeicherten Attribute, ist dieser Text
> anzupassen.

Stand: [Datum]

Diese Hinweise informieren Sie nach Art. 13 der Datenschutz-Grundverordnung
(DSGVO) darüber, welche personenbezogenen Daten bei der Nutzung von
[Name der Anwendung / des Portals] und des zugrunde liegenden zentralen
Webservice verarbeitet werden.

## 1. Verantwortliche Stelle

[Behörde / Dienststelle]
[Anschrift]
[E-Mail / Telefon]

## 2. Datenschutzbeauftragte/r

[Name oder Funktion]
[Anschrift]
[E-Mail]

## 3. Welche Daten wir verarbeiten

### 3.1 Daten zu Ihrer Person

Bei der Anmeldung übermittelt der zentrale Identitätsdienst
([Name des Identity Providers]) folgende Daten an den Webservice:

| Datum | Zweck |
|---|---|
| Personalnummer | eindeutige Zuordnung Ihres Kontos |
| Anrede | Anzeige und Ansprache in der Anwendung |
| Dienstgrad (Lang- und Kurzform) | Anzeige in der Anwendung |
| Vorname, Nachname | Anzeige in der Anwendung |
| Dienstposten-ID | Ermittlung Ihrer Berechtigungen |
| Teileinheit-ID | Ermittlung Ihrer Berechtigungen |

Aus Dienstposten und Teileinheit ermittelt der Webservice bei **jeder Anfrage**
neu, welche Berechtigungen Sie in der jeweiligen Anwendung haben. Entzogene
Berechtigungen wirken dadurch sofort.

### 3.2 Technische Daten

| Datum | Zweck |
|---|---|
| IP-Adresse | Schutz vor Angriffen (Begrenzung fehlgeschlagener Anmeldeversuche), Sicherheitsprotokollierung |
| Zeitpunkt von Anmeldung, Abmeldung und abgelehnten Zugriffen | Sicherheitsprotokollierung |
| Kennung der genutzten Anwendung (Client-ID) | Zuordnung der Berechtigungen zur Anwendung |

Es findet keine Analyse Ihres Nutzungsverhaltens statt, es werden keine
Tracking-, Analyse- oder Werbedienste eingesetzt.

## 4. Zwecke und Rechtsgrundlage

Die Daten werden ausschließlich verarbeitet, um

- Sie sicher anzumelden (Authentifizierung),
- Ihre Berechtigungen in der Anwendung festzulegen (Autorisierung),
- Sie in der Anwendung korrekt anzuzeigen und anzusprechen und
- den Webservice gegen Missbrauch zu schützen (IT-Sicherheit).

Rechtsgrundlage ist Art. 6 Abs. 1 Buchst. e DSGVO in Verbindung mit
[§ 3 BDSG / einschlägige Landesvorschrift] sowie [§ 26 BDSG /
§ 29 Soldatengesetz / einschlägige beamten- bzw. dienstrechtliche Vorschrift].
Die Protokollierung zur IT-Sicherheit beruht zusätzlich auf
[Art. 32 DSGVO / § 5 BSIG o. Ä.].

Eine Einwilligung ist nicht erforderlich und wird nicht eingeholt.

## 5. Speicherung in Ihrem Browser

Die Anwendung speichert im Browser nur, was für die von Ihnen gewünschte
Anmeldung technisch unbedingt erforderlich ist (§ 25 Abs. 2 Nr. 2 TDDDG):

| Was | Wo | Wie lange |
|---|---|---|
| Zugangs- und Erneuerungs-Token (zufällige Zeichenfolgen ohne lesbare persönliche Daten) | Sitzungsspeicher (`sessionStorage`) des Browser-Tabs | bis zum Schließen des Tabs oder zur Abmeldung |
| Sitzungs-Cookie `BAPERSBWSESSID` (nur während der Anmeldung beim Identitätsdienst) | Cookie, nur über HTTPS, für Skripte nicht lesbar | bis zum Schließen des Browsers, höchstens 8 Stunden |
| Ihre Berechtigungen für die Anzeige | Arbeitsspeicher der geöffneten Seite | bis zum Neuladen oder Schließen der Seite |

Ein Cookie-Banner ist daher nicht erforderlich.

## 6. Speicherdauer auf dem Server

| Daten | Speicherort | Löschung |
|---|---|---|
| Anmeldesitzung (mit den Daten aus 3.1) | Sitzungsspeicher des Servers | nach 30 Minuten ohne Aktivität, spätestens 8 Stunden nach der Anmeldung, sofort bei Abmeldung |
| Zugangs-Token (mit den Daten aus 3.1; das Token selbst nur als Hashwert) | Datenbank des Webservice | ungültig nach 15 Minuten |
| Erneuerungs-Token (mit den Daten aus 3.1; das Token selbst nur als Hashwert) | Datenbank des Webservice | ungültig spätestens 14 Tage nach der Anmeldung, sofort bei Abmeldung |
| Zähler fehlgeschlagener Anmeldeversuche (Kennung, IP-Adresse) | Datenbank des Webservice | nach 15 Minuten (Anmeldung) bzw. 5 Minuten (Token-Abruf) |
| Sicherheitsprotokolle | Protokolldateien auf dem Server | nach 14 Tagen |

[Abgelaufene Token-Einträge werden [täglich / durch Aufgabe X] aus der
Datenbank gelöscht.]

Die Daten aus 3.1 werden im Webservice nicht dauerhaft gespeichert. Sie werden
bei jeder Anmeldung neu vom Identitätsdienst übernommen. Die maßgebliche
Speicherung erfolgt im [Personalverwaltungssystem / Identitätsdienst], für das
eigene Datenschutzhinweise gelten.

## 7. Empfänger

Die Daten werden nur innerhalb von [Behörde / Dienststelle] verarbeitet.
Zugriff haben

- die Anwendungen von [Behörde], bei denen Sie sich anmelden, jeweils nur mit
  den für diese Anwendung freigegebenen Berechtigungen, und
- das für den Betrieb zuständige Personal ([IT-Betrieb / Dienstleister]) im
  Rahmen seiner Aufgaben[, ggf. als Auftragsverarbeiter nach Art. 28 DSGVO].

Eine Übermittlung an Dritte oder in Staaten außerhalb der EU findet nicht
statt. Eine automatisierte Entscheidungsfindung einschließlich Profiling
(Art. 22 DSGVO) findet nicht statt.

## 8. Ihre Rechte

Sie haben das Recht auf

- Auskunft über Ihre gespeicherten Daten (Art. 15 DSGVO),
- Berichtigung unrichtiger Daten (Art. 16 DSGVO). Da die Daten aus dem
  [Personalverwaltungssystem] stammen, erfolgt eine Berichtigung dort,
- Löschung (Art. 17 DSGVO) und Einschränkung der Verarbeitung (Art. 18 DSGVO),
  soweit die gesetzlichen Voraussetzungen vorliegen,
- Widerspruch gegen die Verarbeitung aus Gründen, die sich aus Ihrer besonderen
  Situation ergeben (Art. 21 DSGVO).

Wenden Sie sich dazu an die unter 1. oder 2. genannte Stelle.

Sie haben außerdem das Recht, sich bei einer Datenschutz-Aufsichtsbehörde zu
beschweren (Art. 77 DSGVO). Zuständig ist
[die/der Bundesbeauftragte für den Datenschutz und die Informationsfreiheit
(BfDI), Graurheindorfer Straße 153, 53117 Bonn / die zuständige
Landesbeauftragte].

## 9. Pflicht zur Bereitstellung

Ohne die Daten aus 3.1 ist eine Anmeldung und damit die Nutzung der Anwendung
nicht möglich.

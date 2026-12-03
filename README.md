# KompressorMonitor – Symcon-Modul für Druckluftstationen

Dashboard im Stil des Maschinenmonitors (Poppins, RGB 84/87/90 auf RGB 240/240/240, weiße Karten,
FullHD 1920×1080 ohne Scrollen, Hochformat-Ansicht für Tablet/Smartphone) für eine Station mit
mehreren Kompressoren hinter einem **KAESER SIGMA AIR MANAGER 4.0** (Prozessabbild ≥ sam_2.3.0, „Advanced“).

```
KompressorMonitor/                 ← Bibliothek (library.json)
├─ KompressorMonitor/              ← Modul (module.json, form.json, module.php)
└─ Vorlage/
   ├─ SAM4_ModBusGeraet_Energie.json ← Vorlage „ModBus Gerät“: Leistung · Liefermenge · VET (empfohlen)
   ├─ SAM4_ModBusGeraet_Werk.json    ← Vorlage „ModBus Gerät“: Netzdruck · Drehzahl · VET (SAM-Werkseinstellung)
   ├─ SAM4_Monitor_verknuepfen.php   ← trägt die Variablen des ModBus Geräts im KompressorMonitor ein
   └─ SAM4_Registerliste.csv         ← alle Register und Bits aus dem Prozessabbild (Excel, „;“)
```

## 1. Installation

1. Ordner `KompressorMonitor` in das Modulverzeichnis von Symcon kopieren
   (Windows `C:\ProgramData\Symcon\modules\`, Linux `/var/lib/symcon/modules/`) und den
   Symcon-Dienst neu starten – oder den Ordner in ein eigenes Git-Repository legen und dessen URL
   in der Modulverwaltung („Modules“) eintragen.
2. Instanz hinzufügen → **KompressorMonitor**.
3. Poppins wie beim Maschinenmonitor unter `webfront/user/fonts/` ablegen
   (`Poppins-Regular/-Medium/-SemiBold/-Bold`, .ttf/.woff/.woff2). Fehlt die Schrift, meldet
   das Dashboard das unter „Daten“.
4. Variable **„Kompressoren – Übersicht“** (~HTMLBox) in die Kachel-Visu legen.

## 2. Modbus-Vorlage (Instanz „ModBus Gerät“, Symcon ≥ 7.0)

1. Am SAM 4.0 Modbus TCP aktivieren und das Prozessabbild **„Advanced“** wählen.
2. Am SAM-Display je Kompressor die drei Analogwerte festlegen und die passende Vorlage wählen:
   - `SAM4_ModBusGeraet_Energie.json` – **Leistungsaufnahme · Liefermenge · VET** (empfohlen)
   - `SAM4_ModBusGeraet_Werk.json` – Netzdruck · Drehzahl · VET (Werkseinstellung SAM)
   Abweichende Belegung einzelner Kompressoren: nach dem Import in der Adresstabelle Name,
   Faktor und Profil der betroffenen Zeile anpassen (Faktoren siehe Registerliste).
3. In Symcon anlegen: **Client Socket** (IP des SAM, Port 502) → **ModBus Gateway**
   (Modus Modbus TCP, Geräte-ID = Unit-ID des SAM) → **ModBus Gerät**.
4. Im ModBus Gerät unten **„Vorlage importieren“** → JSON wählen → übernehmen.
5. In der Adresstabelle die vorhandenen Kompressoren/Trockner **aktiv** setzen (Vorgabe: K1–K4).
   Je Kompressor: Statuswort (bei Paaren gemeinsam), drei Analogwerte und die virtuellen
   Adressen `Zustand`, `Warnung`, `Wartung`.
6. Kontrolle: `PA-Nummer` = 0 bzw. „Prozessabbild OK“ = true, Netzdruck plausibel,
   Gesamtarbeit/-volumen wie am SAM-Display (sonst Byte-Reihenfolge der Instanz prüfen).
7. `SAM4_Monitor_verknuepfen.php` als Skript anlegen, Instanz-IDs eintragen, ausführen →
   der KompressorMonitor ist fertig konfiguriert.

Die Vorlage liest zwei Datenblöcke per Funktion 04 (ID 0–63 und 64–106, alle 5 s) statt
einzelner Register. Ohne Kompressoren > K8 bzw. Trockner > D8 kann der zweite Block entfallen.
Treten Lesefehler auf, im ModBus Gerät den Abfragetyp auf „Einzeladressen“ stellen.
Es wird **nur gelesen** (Schreibfunktion 0). Fernsteuerung (Tabelle 2) ist nicht enthalten.

Virtuelle Adressen (aus den Statusworten berechnet): Betriebsart Station, Fernbetrieb,
Zeitsteuerung, Sammelstörung, Sammelwartung, Prozessabbild OK, je Kompressor Zustand
(AUS / Bereit / Leerlauf / Last / Störung / Komm.-Störung), Warnung, Wartung fällig, je Trockner Zustand.

### Wichtige Adressen (FC04, Protokolladresse = ID)

| ID | Inhalt | Typ | Faktor |
|---|---|---|---|
| 0, 7, 14, 21, 64, 71, 78, 85 | Statuswort K1/K2 … K15/K16 (ungerade = High-Byte) | WORD | – |
| Status + 1…3 / + 4…6 | 3 Analogwerte ungerader / gerader Kompressor | INT16 | je Auswahl |
| 46 | Netzdruck | INT16 mbar | 0,001 → bar |
| 47 | PA-Nummer (muss 0 sein) | INT16 | – |
| 48 / 50 | Liefervolumenstrom / el. Leistung Station | INT32 | 0,001 |
| 52 / 54 | Gesamtliefervolumen m³ / Gesamtarbeit kWh | UINT32 | 1 |
| 56 / 57 | spez. Leistung aktuell / seit Reset | INT16 | 0,001 kW/(m³/min) |
| 58 | Kommunikationsstörung K1…K16 (K1 = Bit 8, K9 = Bit 0) | WORD | – |
| 59 | Stationsstatus (Bit 9 AUS, 10 Hand, 11 Auto, 13 Fern, 5 Störung, 6 Wartung) | WORD | – |
| 42–45, 97–100 | Trockner D1/D2 … D15/D16 | WORD | – |

Statusbyte Kompressor: Bit 0 EIN · 1 EIN+Fern · 2 Motor läuft · 3 Last · 4 Leerlauf ·
5 Störung · 6 Warnung · 7 Wartung. IDs ≥ 64 gibt es nur bei Modbus TCP.
Holding-Register (FC03) liegen 256 höher (ID 46 → 302 → 40303).

## 3. Strom je Kompressor

Je Kompressor in dieser Reihenfolge:

1. **Eigener Energiezähler** (kWh, fortlaufend) – genaueste Variante, Rücksprünge und unplausible
   Sprünge werden erkannt und verworfen.
2. **Leistung kW** (z. B. SAM-Analogwert „Leistungsaufnahme“) – Trapezintegration im Takt.

Die Energie wird dem Zustand zugeordnet, in dem der Kompressor war (Last / Leerlauf / Bereit …).
So entsteht die **Leerlaufenergie**: Strom, für den keine Druckluft geliefert wurde.
Stationsenergie wahlweise als Σ Kompressoren oder aus der SAM-Gesamtarbeit (ID 54).

## 4. Dashboard

Das Layout nutzt die volle Breite der Kachel (Schriftgrößen skalieren mit der Höhe), rechts steht eine
Meldungsspalte. Im Hochformat stapeln sich die Bereiche.

| Bereich | Inhalt |
|---|---|
| Station live | Netzdruck (Ø/min/max Schicht), Liefermenge, Leistung, spez. Leistung, Zustände, Trockner |
| Aktuelle Schicht / Monat | kWh, **kWh/m³**, Ø Leistung, Leerlaufenergie, Lastanteil, Ø Liefermenge, Monatsprognose |
| Grundlast / Leckage | Ø Liefermenge bei Produktionsstillstand (mit Produktionssignal), sonst kleinstes 15-min-Mittel der letzten 24 h |
| Kompressoren live | kW, % Nennleistung, Zeitanteile der Schicht als Balken, Starts, VET, Drehzahl, Warnung/Wartung |
| Meldungen | aktive Störungen/Warnungen/Hinweise mit Dauer, letzte Ereignisse |
| Strom einzeln | je Kompressor Schicht + Monat: kWh, Last-/Leerlaufstunden, Lastanteil, Leer-E, Starts, kWh/m³, Anteil |
| 7 Tage je Schicht | Station kWh und kWh/m³ je Früh/Spät/Nacht |
| Monatsübersicht | kWh, m³, kWh/m³, Leer-E, Datenqualität |

### Details per Klick (Karten mit ⤢)

Popups funktionieren ohne JavaScript (Checkbox/Label), also in Kachel-Visu und WebFront.
Hinweis: Wird das HTML neu geschrieben (Standard alle 60 s), schließt ein offenes Popup.

| Klick auf | Popup |
|---|---|
| Station · live, Pill „Daten“ | alle SAM-Datenpunkte der Vorlage (ID 46–59), Stationsstatusbits, Kommunikationsbits K1–K16, Statusbits aller Kompressoren, Trockner-Bits, Diagnose aller Variablen (Wert, Alter, Status) |
| Verlauf Station | 1 h / 8 h / 24 h: Leistung mit gestapelter Leistung je Kompressor, Liefermenge, Netzdruck, spez. Leistung, Kompressoren in Last, Min/Ø/Max; Maus über das Leistungsdiagramm = alle Werte |
| Kompressor-Kachel | Statusbits, Messwerte, Leistung + Zustandsband 24 h, Kennzahlen Schicht/Monat (inkl. Stunden je Zustand, Lastspiele), Meldungen des Kompressors |
| Meldungen, Pill „Störungen“ | aktive Meldungen und Protokoll (kommt/geht, Dauer, letzte 300 Einträge) |
| EnPI-Bericht: Streudiagramm, CUSUM | große Diagramme mit Achsen und Tageswerten beim Überfahren |
| EnPI-Bericht: „ⓘ Erklärung“ | leicht verständliche Erklärung: eigener Stand mit Fortschritt und nächstem Schritt, Rechenbeispiel mit der eigenen EnB, Begriffe, Lesehilfe für die Diagramme, was als Verbesserung zählt |

### Meldungen

| Art | Quelle |
|---|---|
| Störung | Sammelstörung Station/Kompressor/Trockner, Kommunikationsstörung (ID 58 bzw. Leittechnik), Taupunkt hoch, **PA-Nummer ≠ 0**, Messwerte veraltet |
| Warnung | Sammelwarnung, Wartung fällig, Handbetrieb, unplausible Werte, fehlende/ungültige Variablen |
| Hinweis | Kompressor aus bzw. nicht im Fernbetrieb, Station AUS, Trockner nicht betriebsbereit, Statuswort nicht zugeordnet |

Störungen „kommt/geht“ werden zusätzlich ins Symcon-Meldungsprotokoll geschrieben.
Variablen für Benachrichtigungen: „Störung aktiv“ (~Alert), „Anzahl Störungen“, „Anzahl Warnungen“, „Aktive Meldungen“.

### Datenprüfung

- **PA-Nummer ≠ 0** (ID 47): Der SAM sendet das Prozessabbild eines einzelnen Kompressors/Trockners.
  Alle SAM-Werte werden dann verworfen (keine Energie-/Volumenbilanz mit falschen Daten).
  Abhilfe: Vorgabe PA-Nummer (Holding-Register 40010, ID 9) auf 0 – diese Vorgabe kommt von der
  Leitwarte bzw. einem anderen Modbus-Master.
- **0x7FFF / 0x8000** („kein Messwert“, z. B. 32.767 rpm oder 3.276,7 m³/min) und Werte außerhalb
  plausibler Grenzen werden verworfen und als Warnung gemeldet.
- Zählersprünge (z. B. nach Rückkehr gültiger Daten) werden verworfen und markiert.

## 5. Symcon-Variablen (für Archiv und Grafiken)

Meldungen: Störung aktiv, Anzahl Störungen, Anzahl Warnungen, Aktive Meldungen (Text).
Station: Energie/Liefermenge/spez. Energie/Ø-Druck Schicht, Energie/Liefermenge/spez.
Energie/Leerlaufanteil/Prognose Monat, Grundlast.
Je Kompressor: Zustand (Profil KMON.State), Leistung, Energie Schicht, Energie Monat,
Lastanteil Schicht, Leerlaufenergie Monat, Motorstarts Schicht.

Öffentliche Funktionen: `KMON_Update($id)`, `KMON_Render($id)`, `KMON_ResetData($id)`.

Hinweis: Archivschlüssel ist der Kompressorname – Umbenennen startet einen neuen Verlauf.

## 6. EnPI nach ISO 50001 / ISO 50006

### Was das Modul macht

| Schritt | Umsetzung |
|---|---|
| EnPI-Grenze | Druckluftstation (Kompressoren; mit SAM-Gesamtarbeit inkl. Trockner/Steuerung) |
| Bezugszeitraum | Produktionstag = Früh + Spät + Nacht (Nacht = Datum Schichtbeginn); Monate aus Tagen |
| Relevante Variablen | Liefermenge V (m³/Tag), optional Umgebungstemperatur T, Netzdruck p |
| EnPI | spez. Energie kWh/m³ (Verhältnis) und EnPI-Index = E_ist ÷ E_erwartet (Modell) |
| EnB | Zeitraum wählbar, Modell Verhältnis oder lineare Regression `E = a + b·V (+ c·T) (+ d·p)` |
| Gütekriterien | n ≥ 30 (Regression), R², CV(RMSE), \|t\| ≥ 2 je Variable, Steigung > 0 – sonst kein Festschreiben |
| Normalisierung | E_erwartet = EnB-Modell mit den Variablen des Berichtstags |
| Verbesserung | Index < 1, Einsparung = E_erwartet − E_ist, CUSUM ab Ende EnB-Zeitraum |
| Datenqualität | Tag gültig nur mit 3 Schichten, Abdeckung ≥ 95 %, ohne Zählersprung; Tage außerhalb des Modellbereichs markiert |
| Statische Faktoren | Prüfung Ø Netzdruck, Kompressorbestand, Messquelle, Schichtbeginn → Hinweis „EnB-Anpassung prüfen“ |
| Nachweis | CSV-Tagesjournal (mit EnB-ID je Tag), Ereignisprotokoll (EnB, Konfigurationsänderungen, Import/Export), Archivsteuerung |

Dateien unter `<Symcon>/enpi/`: `KMON_<ID>_EnPI_Tage.csv`, `KMON_<ID>_EnPI_Protokoll.csv`, Exporte.
Variablen `EnPI_*` werden **einmal je Produktionstag** gesetzt (Zeitstempel = Tagesabschluss ca. 06:00
des Folgetags) und automatisch geloggt. Maßgeblich mit Datum ist das CSV-Journal.

Hinweis: Der EnPI-Monat besteht aus Produktionstagen (01. 06:00 bis 01. des Folgemonats 06:00), der
Monat im Haupt-Dashboard aus Kalenderzeit – die Werte weichen daher leicht ab.

### Vorgehen (normkonform)

1. **Festlegen und dokumentieren** (Energieteam): Druckluft als SEU, EnPI-Grenze, Bezugsgröße,
   relevante Variablen und statische Faktoren (Netzdruck-Sollwert, Kompressorbestand, Schichtmodell),
   Methode und Gütekriterien – vor der Auswertung.
2. **Messung absichern**: Energie über eigene Zähler (geeicht/kalibriert, Genauigkeit bekannt).
   Die SAM-Liefermenge kann berechnet sein – für einen belastbaren Nachweis einen
   Volumenstrom-/Volumenzähler einbinden (Feld „Volumenzähler“ bzw. „Volumenstrom gemessen“).
3. **Daten sammeln**: Das Modul baut das Tagesjournal ab Inbetriebnahme auf; ältere Daten
   (z. B. Vorjahr aus SAM oder Symcon-Archiv) per „Tageswerte importieren“ nachtragen.
4. **EnB bilden**: repräsentativer Zeitraum, idealerweise 12 Monate (Saison). „EnB berechnen“ →
   Ergebnis prüfen (Grundlast-Hinweis, Signifikanz, R², CV) → „EnB festschreiben“.
   Nicht signifikante Variablen weglassen. Bei nennenswerter Grundlast Regression statt kWh/m³.
5. **Bewerten**: Index, Einsparung und CUSUM im EnPI-Bericht; Monatswerte für das Management-Review.
6. **EnB anpassen nur mit Begründung**: wenn die EnPIs die Leistung nicht mehr abbilden, statische
   Faktoren sich wesentlich ändern oder nach vorab festgelegter Methode. Maßnahmen (z. B.
   Druckabsenkung, Leckagebeseitigung) sind **keine** Anpassungsgründe – sie sind die Verbesserung.
   Jede neue EnB erhält eine ID und wird protokolliert.

Die Schwellen R² ≥ 0,75 und CV(RMSE) ≤ 20 % sind Praxiswerte, keine Normvorgaben – im
Formular einstellbar (Änderungen werden protokolliert).

Bezug: ISO 50001:2018 (6.3–6.6, 9.1, 7.5), ISO 50006:2023 / DIN EN ISO 50006:2025,
ergänzend ISO 50015 (Messung und Verifizierung) und ISO 11011 (Bewertung Druckluftsysteme).

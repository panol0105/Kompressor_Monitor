# KompressorMonitor – Symcon-Modul für Druckluftstationen

Dashboard im Stil des Maschinenmonitors (Poppins, RGB 84/87/90 auf RGB 240/240/240, weiße Karten,
FullHD 1920×1080 ohne Scrollen, Hochformat-Ansicht für Tablet/Smartphone) für eine Station mit
mehreren Kompressoren hinter einem **KAESER SIGMA AIR MANAGER 4.0** (Prozessabbild ≥ sam_2.3.0, „Advanced“).

```
KompressorMonitor/                 ← Bibliothek (library.json)
├─ KompressorMonitor/              ← Modul (module.json, form.json, module.php)
└─ Vorlage/
   ├─ SAM4_Modbus_Vorlage.php      ← legt Modbus TCP in Symcon an und befüllt das Modul
   └─ SAM4_Registerliste.csv       ← alle Register aus dem Prozessabbild (Excel, „;“)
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

## 2. Modbus-Vorlage

1. Am SAM 4.0 Modbus TCP aktivieren und das Prozessabbild **„Advanced“** wählen.
2. Am SAM-Display je Kompressor die **drei Analogwerte** festlegen. Für das Energiemonitoring
   empfohlen: **Leistungsaufnahme · Liefermenge · VET** (Werk: Netzdruck · Drehzahl · VET).
   Der Netzdruck kommt ohnehin stationsweit über ID 46.
3. `SAM4_Modbus_Vorlage.php` als Skript in Symcon anlegen, Konfiguration oben anpassen
   (IP, Unit-ID, Anzahl Kompressoren/Trockner, Slot-Belegung **identisch zum SAM-Display**,
   optional externe Energiezähler und die Instanz-ID des KompressorMonitors).
4. Mit `$dryRun = true` ausführen → Registerliste prüfen. Dann `$dryRun = false`.
5. Kontrolle nach ca. 10 s:
   - PA-Nummer = 0 (sonst sendet der SAM das Abbild eines einzelnen Geräts).
   - Netzdruck plausibel, Gesamtarbeit/-volumen wie am SAM-Display.
     Riesige Zählerwerte → `SwapWords` im Gateway umschalten.

Die Vorlage legt an: Client Socket → ModBus Gateway (TCP) → ein ModBus Device je Wert.
Statusworte werden als 16-Bit-Wort gelesen und im Modul dekodiert. Es wird **nur gelesen**;
die Variablen erhalten keine Schaltaktion. Fernsteuerung (Tabelle 2, Überwachungszähler) ist
bewusst nicht enthalten.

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

## 4. Kennzahlen im Dashboard

| Bereich | Inhalt |
|---|---|
| Station live | Netzdruck (Ø/min/max Schicht), Liefermenge, Leistung, spez. Leistung, Zustände, Trockner |
| Aktuelle Schicht / Monat | kWh, **kWh/m³**, Kosten, Leerlaufenergie, Lastanteil, Ø Liefermenge, Monatsprognose |
| Grundlast / Leckage | Ø Liefermenge bei Produktionsstillstand (mit Produktionssignal), sonst kleinstes 15-min-Mittel der letzten 24 h |
| Kompressoren live | kW, % Nennleistung, Zeitanteile der Schicht als Balken, Starts, VET, Drehzahl, Warnung/Wartung |
| Strom einzeln | je Kompressor Schicht + Monat: kWh, Last-/Leerlaufstunden, Lastanteil, Leer-E, Starts, kWh/m³, Anteil, € |
| 7 Tage je Schicht | Station kWh und kWh/m³ je Früh/Spät/Nacht |
| Monatsübersicht | kWh, m³, kWh/m³, Leer-E, €, Datenqualität |

Farben kWh/m³ (Richtwerte für ~7 bar): ≤ 0,110 grün · ≤ 0,140 gelb · darüber rot.
Leerlaufenergie: ≤ 10 % grün · ≤ 20 % gelb · darüber rot.

Datenqualität: Teilmessung, Messlücke, Zählerrücksprung, PA-Nummer ≠ 0, Kommunikationsstörung,
**veraltete Messwerte** (Modbus steht), Abweichung Σ Kompressoren ↔ SAM-Leistung > 20 %.

## 5. Symcon-Variablen (für Archiv und Grafiken)

Station: Energie/Liefermenge/spez. Energie/Kosten/Ø-Druck Schicht, Energie/Liefermenge/spez.
Energie/Kosten/Leerlaufanteil/Prognose Monat, Grundlast.
Je Kompressor: Zustand (Profil KMON.State), Leistung, Energie Schicht, Energie Monat,
Lastanteil Schicht, Leerlaufenergie Monat, Motorstarts Schicht.

Öffentliche Funktionen: `KMON_Update($id)`, `KMON_Render($id)`, `KMON_ResetData($id)`.

Hinweis: Archivschlüssel ist der Kompressorname – Umbenennen startet einen neuen Verlauf.

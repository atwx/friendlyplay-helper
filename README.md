# friendlyplay-helper

Einfache Anbindung von Silverstripe 6 an [friendlyplay](https://friendlyplay.atw.cx/wiki):
Ergebnisse in Leaderboards eintragen, Ranglisten abrufen, Spieler verwalten, Signale auslösen,
Achievements freischalten und Spielrunden führen.

```php
FriendlyPlay::singleton()->Leaderboards->add('highscore', 1250, 'player-42');
```

Das Modul spricht als Spiel-Server mit friendlyplay und signiert jede Anfrage selbst. Der
geheime Zugangscode bleibt auf dem Server und gelangt nie in den Browser.

## Einbauen in 5 Schritten

### 1. Zugang in friendlyplay anlegen

In friendlyplay das Spiel öffnen → **API-Zugang** → neuen Zugang anlegen und die nötigen Rechte
anhaken (zum Eintragen von Ergebnissen mindestens „Leaderboard-Ergebnisse eintragen“, zum
Anzeigen von Ranglisten und Achievements „lesen“, für `Players` „Spieler verwalten“, für
`Achievements->unlock()`/`revoke()` „Achievements freischalten und entziehen“, für `Rounds` zum
Starten, Ändern und Fortschritt speichern „Spielrunden starten und ändern, Fortschritt speichern“).

Notiere dir **Zugangs-ID** (`gk_…`) und **Zugangscode** (`gs_…`). Den Code zeigt friendlyplay
**nur einmal** an.

> Tipp: Für Entwicklung und Live getrennte Zugänge anlegen.

### 2. Modul installieren

Das Repository ist privat. Composer braucht deshalb einen SSH-Schlüssel, der bei GitHub
hinterlegt ist. Unter DDEV vorher einmal `ddev auth ssh` ausführen.

```sh
composer config repositories.friendlyplay-helper vcs git@github.com:atwx/friendlyplay-helper.git
composer require atwx/friendlyplay-helper:6.x-dev
```

### 3. Zugangsdaten in die `.env`

```sh
FRIENDLYPLAY_ACCESS="gk_…"   # Zugangs-ID
FRIENDLYPLAY_CODE="gs_…"     # Zugangscode – geheim, nie committen!
```

Optional: `FRIENDLYPLAY_URL`, falls nicht `https://friendlyplay.atw.cx` verwendet wird.

### 4. Leaderboards, Signale und Achievements in friendlyplay anlegen

Leaderboards, Signale und Achievements legst du in der friendlyplay-Oberfläche an, nicht im Code. Im Code
sprichst du sie über ihren **Key** an (z. B. `highscore`). Einstellungen beim Leaderboard:

- **Werte**: Zahl oder Zeit (Zeit wird in Millisekunden übertragen)
- **Reihenfolge**: mehr oder weniger ist besser
- **Ergebnisse je Spieler**: alle, nur das beste oder nur das schlechteste
- **Rangliste je Spielrunde**: jede Runde hat ihre eigene Rangliste (siehe [Spielrunden](#spielrunden))

### 5. Verbindung prüfen

```php
use Atwx\FriendlyPlay\FriendlyPlay;

print_r(FriendlyPlay::singleton()->game());
```

Wenn alles stimmt, kommen Titel, Leaderboards, Signale und die Rechte (`scopes`) des Zugangs zurück.
Kommt `false`, zeigt `FriendlyPlay::singleton()->lastError()->getMessage()` den Grund.
Bei Status 401 stimmen ID oder Code nicht.

## Daten an friendlyplay senden

```php
use Atwx\FriendlyPlay\FriendlyPlay;

$fp = FriendlyPlay::singleton();
```

**Spieler anlegen.** Die Kennung legst du selbst fest, z. B. aus der ID deines eigenen DataObjects:

```php
$fp->Players->add('player-42', 'Mia');      // anlegen
$fp->Players->ensure('player-42', 'Mia');   // anlegen, falls es ihn noch nicht gibt; Name abgleichen
$fp->Players->rename('player-42', 'Mia M.');
$fp->Players->delete('player-42');          // löscht auch seine Ergebnisse
```

**Zusatzfelder für Spieler.** Legst du in friendlyplay beim Spiel Zusatzfelder für Spieler fest
(Spielmenü **Spieler** → **Zusatzfelder**, z. B. „Team“ als Text, „Level“ als Ganzzahl), setzt du
sie über ihren Key:

```php
$fp->Players->add('player-42', 'Mia', fields: ['team' => 'Rot', 'level' => 1]);
$fp->Players->saveFields('player-42', ['level' => 2]);       // nur level ändert sich
$fp->Players->saveFields('player-42', ['team' => null]);     // null leert ein Feld
$fp->Players->fields('player-42');                           // ['level' => 2] oder null
```

Nicht genannte Felder bleiben, wie sie sind. Ein unbekannter Key oder ein Wert mit falschem Typ
lehnt die ganze Anfrage ab (`false`, `lastError()->isInvalid()`). Welche Felder es gibt, steht in
`$fp->game()['playerFields']` (je `key`, `title`, `type`).

**Ergebnis eintragen:**

```php
$fp->Leaderboards->add('highscore', 1250, 'player-42');      // für einen Spieler
$fp->Leaderboards->add('highscore', 980, name: 'Gast');      // ohne Spieler, nur mit Namen
$fp->Leaderboards->add('bestzeit', 83456, 'player-42');      // Zeit in Millisekunden (oder '1:23.456')
```

Die Antwort enthält `kept`. Der Wert ist `false`, wenn das Leaderboard nur das beste Ergebnis je
Spieler behält und das neue Ergebnis nicht besser war.

**Signal auslösen:**

```php
$fp->Signals->trigger('station-erreicht', ['station' => 3], 'player-42');
```

**Achievements:** Achievements mit Bedingungen (z. B. „10× `station-erreicht`“) schaltet
friendlyplay beim Auslösen der Signale selbst frei. Was dabei neu freigeschaltet wurde, steht in
der Antwort, etwa um es direkt im Spiel anzuzeigen:

```php
$signal = $fp->Signals->trigger('station-erreicht', ['station' => 10], 'player-42');
foreach ($signal['unlockedAchievements'] ?? [] as $achievement) {
    // $achievement['title'], ['icon'], ['unlockedDescription'], ['level'] …
}
```

Achievements ohne Bedingungen (oder als Belohnung außer der Reihe) schaltet das Spiel selbst frei:

```php
$fp->Achievements->unlock('geheimer-raum', 'player-42');   // nichts passiert, wenn er es schon hat
$fp->Achievements->revoke('geheimer-raum', 'player-42');   // wieder entziehen
```

**Spielrunde:** Ergebnisse und Signale können zu einer Runde gehören, siehe
[Spielrunden](#spielrunden):

```php
$fp->Leaderboards->add('punkte', 12, 'player-42', round: 'match-8812');
$fp->Signals->trigger('tor', ['minute' => 17], 'player-42', round: 'match-8812');
```

**Viele Einträge auf einmal** (Fehler einzelner Einträge stehen im Ergebnis, statt eine
Exception auszulösen):

```php
use Atwx\FriendlyPlay\BatchItem;

$results = $fp->batch([
    BatchItem::score('highscore', 1250, 'player-42'),
    BatchItem::signal('runde-beendet', ['runde' => 3], 'player-42'),
    BatchItem::score('punkte', 12, 'player-42', round: 'match-8812'),
]);
```

## Daten von friendlyplay abrufen

```php
$fp->Leaderboards->ranking('highscore', 10);  // Top 10: items[] mit rank, name, value, display
$fp->Leaderboards->ranking('punkte', 10, round: 'match-8812');  // nur die Ergebnisse dieser Runde
$fp->Leaderboards->get('highscore');          // Einstellungen + entryCount
$fp->Leaderboards->all();

$fp->Players->get('player-42');               // Spieler oder null, mit fields (Zusatzfelder)
$fp->Players->all('mia');                     // alle, optional gefiltert

$fp->Signals->all();                          // Signale mit ihren Feldern

$fp->Achievements->all();                         // alle Achievements, auch versteckte
$fp->Achievements->forPlayer('player-42');        // alle mit Fortschritt: unlocked, unlockedAt, progress
$fp->Achievements->unlocked('player-42');         // nur die freigeschalteten
$fp->Achievements->get('entdecker', 'player-42'); // eins mit Fortschritt
$fp->Achievements->has('entdecker', 'player-42'); // true / false
$fp->game();                                  // alles zum Spiel auf einmal
```

Alle Rückgaben sind einfache Arrays (das JSON von friendlyplay).

Ein Achievement enthält `key`, `title`, `lockedDescription`, `unlockedDescription`, `hidden`,
`category`, `level`, `icon` (URL, 512×512), `conditions` und `language` (siehe [Sprachen](#sprachen)).
Mit Spieler kommen `unlocked`, `unlockedAt` und `progress` dazu,
z. B. `[['signal' => 'station-erreicht', 'count' => 7, 'required' => 10]]`.
Versteckte Achievements (`hidden`) solltest du erst nach dem Freischalten anzeigen.

## Spielrunden

Eine Spielrunde ist eine Runde, ein Match oder ein Durchgang deines Spiels. Sie hat beliebig viele
Spieler, je Spieler einen **Fortschritt** und für die ganze Runde **Einstellungen**. Beides ist
beliebiges JSON (bis 64 KB), dessen Format dein Spiel bestimmt; im Code einfach Arrays.
Runden sprichst du über ihren **Key** an, z. B. deine Match-ID.

```php
// Starten – Key, Spieler und Einstellungen sind optional (ohne Key erzeugt friendlyplay einen: r-…)
$round = $fp->Rounds->start('match-8812', ['player-42', 'player-7'], ['map' => 'harbour'], 'Finale');

$fp->Rounds->join('match-8812', 'player-9');                         // weiterer Spieler
$fp->Rounds->join('match-8812', 'player-9', ['level' => 1]);         // … gleich mit Fortschritt
$fp->Rounds->saveProgress('match-8812', 'player-42', ['level' => 3, 'coins' => 120]);
$fp->Rounds->progress('match-8812', 'player-42');                    // ['level' => 3, 'coins' => 120]
$fp->Rounds->leave('match-8812', 'player-9');                        // Fortschritt verschwindet

$fp->Rounds->saveSettings('match-8812', ['map' => 'desert']);
$fp->Rounds->saveFields('match-8812', ['karte' => 'Wüste']);         // Zusatzfelder, siehe unten
$fp->Rounds->update('match-8812', ['title' => 'Finale (Rückspiel)']);
$fp->Rounds->finish('match-8812');                                   // beendet, endedAt wird gesetzt
$fp->Rounds->delete('match-8812');   // Signale und Ergebnisse bleiben, nur ohne Runde
```

Abrufen:

```php
$fp->Rounds->get('match-8812');            // Runde oder null
$fp->Rounds->all();                        // alle, die neuesten zuerst
$fp->Rounds->all('player-42');             // nur die eines Spielers
$fp->Rounds->running('player-42');         // nur laufende (all(status: Rounds::FINISHED) für beendete)
$fp->Rounds->participant('match-8812', 'player-42');  // Teilnahme oder null
```

Eine Runde enthält `key`, `title`, `status` (`running`/`finished`), `startedAt`, `endedAt`,
`settings`, `fields`, `signalCount` und `players`. Jede Teilnahme in `players` hat `identifier`,
`displayName`, `progress` und `joinedAt`.

Wie Spieler können auch Runden **Zusatzfelder** haben (Spielmenü **Spielrunden** →
**Zusatzfelder**, Liste in `$fp->game()['roundFields']`). Beim Starten gibst du sie mit
`fields:` mit (`$fp->Rounds->start('match-8812', fields: ['karte' => 'Hafen'])`), danach mit
`saveFields()` – nicht genannte bleiben, `null` leert eines.

Signale und Ergebnisse ordnest du mit `round:` einer Runde zu (bei `Signals->trigger()`,
`Leaderboards->add()`, `BatchItem::signal()` und `BatchItem::score()`). Nimmt der Spieler noch
nicht teil, kommt er dabei automatisch dazu. Hat ein Leaderboard die Einstellung **Rangliste je
Spielrunde** (`perRound`), braucht jedes Ergebnis eine Runde, und „nur das beste Ergebnis je
Spieler“ gilt je Runde.

## Sprachen

Hat das Spiel in friendlyplay mehrere Sprachen (Spielmenü → **Sprachen**), kommen Titel,
Beschreibungen und Kategorie der Achievements in der gewünschten Sprache zurück. Das gilt auch
für `unlockedAchievements` bei `Signals->trigger()` und `batch()`:

```php
$fp->setLanguage('en');                     // ab jetzt für alle Anfragen
$fp->setLanguage(['fr', 'en']);             // der Reihe nach probieren
$fp->setLanguage(null);                     // zurück zur Konfiguration

$fp->withLanguage('en', fn() => $fp->Achievements->forPlayer('player-42'));  // nur für diesen Aufruf
```

Oder fest per YAML, wahlweise passend zur aktuellen Silverstripe-Locale (`de_DE` → `de`):

```yaml
Atwx\FriendlyPlay\FriendlyPlay:
  language: 'en'
  # oder:
  use_locale: true
```

Ist keine Sprache gesetzt, das Spiel hat sie nicht oder eine Übersetzung fehlt, liefert
friendlyplay die erste Sprache des Spiels. In welcher Sprache die Texte sind, steht im Feld
`language` des Achievements.

## Hat es geklappt?

Die Methoden werfen keine Exceptions. Das eigene Spiel läuft also weiter, auch wenn friendlyplay
einmal nicht erreichbar ist. Am Rückgabewert siehst du direkt, ob die Anfrage durchging:

| Rückgabe | Bedeutung |
|---|---|
| Array mit Daten | erfolgreich |
| `false` | Fehler (bei `delete()`: `true` / `false`) |
| `null` | nur bei `get()`, `participant()`, `Players->fields()`: gibt es nicht |
| `[]` | bei `all()`, `running()`, `forPlayer()`, `unlocked()`: leer **oder** Fehler, siehe `lastError()` |

```php
if ($fp->Leaderboards->add('highscore', $score, 'player-' . $player->ID)) {
    // eingetragen
} else {
    $error = $fp->lastError();
    $error->getMessage();     // Fehlertext von friendlyplay
    $error->getStatus();      // HTTP-Status; 0 = nicht erreichbar
    $error->isInvalid();      // 422: ungültiger Wert, unbekannter Key, Kennung schon vergeben
    $error->isForbidden();    // 403: dem Zugang fehlt das Recht
    $error->getRetryAfter();  // 429: Sekunden bis zum nächsten Versuch
}
```

Jeder Fehler wird zusätzlich ins Silverstripe-Log geschrieben (Level `warning`).

Lieber mit Exceptions arbeiten? Dann einschalten, und alle Fehler werden als
`FriendlyPlayException` geworfen:

```yaml
Atwx\FriendlyPlay\FriendlyPlay:
  throw_exceptions: true
```

Fehlende Zugangsdaten in der `.env` sind ebenfalls ein Fehler (`false`). Mit
`FriendlyPlay::isConfigured()` kannst du vorher prüfen, ob sie gesetzt sind.

## Für Fortgeschrittene

- **Sitzungen für den Browser:** `$fp->Sessions->start('player-42', $hash)` liefert ein Token,
  30 Minuten gültig. Damit kann der Browser im Namen des Spielers selbst Ergebnisse eintragen.
- **Low-Level:** `$fp->getClient()->request('GET', '/leaderboards')` erlaubt beliebige
  signierte Aufrufe der Spiel-API.
- **Konfiguration per YAML:** `Atwx\FriendlyPlay\FriendlyPlay.base_url`, `.timeout` (Sekunden),
  `.throw_exceptions`, `.language` und `.use_locale`.
- Der Low-Level-Client wirft immer `FriendlyPlayException`.
- API-Referenz: [friendlyplay-Wiki → Für Entwickler](https://friendlyplay.atw.cx/wiki/entwickler)

## Tests

```sh
vendor/bin/phpunit
```

## Lizenz

BSD-3-Clause, siehe [LICENSE](LICENSE).

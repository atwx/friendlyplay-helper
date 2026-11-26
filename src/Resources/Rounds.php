<?php

namespace Atwx\FriendlyPlay\Resources;

use Atwx\FriendlyPlay\Client;

/**
 * Spielrunden (Runden, Matches, Durchgänge): $fp->Rounds->start('match-8812', ['user-42', 'user-7']).
 *
 * Eine Spielrunde ist ein Array mit key, title, status (running|finished),
 * startedAt, endedAt, settings (JSON des Spiels), fields (Zusatzfelder,
 * ['karte' => 'Hafen', …]; festgelegt beim Spiel, siehe
 * $fp->game()['roundFields']), players (list von
 * Teilnahmen) und signalCount. Eine Teilnahme ist ein Array mit identifier,
 * displayName, progress (JSON des Spiels) und joinedAt.
 *
 * Signale und Ergebnisse ordnest du einer Runde zu, indem du beim Auslösen
 * bzw. Eintragen round: 'match-8812' mitgibst; der Spieler nimmt dann
 * automatisch an der Runde teil.
 *
 * Lesen braucht das Recht „lesen“, alles Ändernde das Recht
 * „Spielrunden starten und ändern, Fortschritt speichern“.
 * Bei Fehlern kommt false (Listen: []) zurück, Details liefert $fp->lastError().
 */
class Rounds extends Resource
{
    public const RUNNING = 'running';
    public const FINISHED = 'finished';

    /**
     * Alle Runden, die neuesten zuerst. [] bei Fehler.
     *
     * @param string|null $player nur Runden dieses Spielers (Kennung)
     * @param string|null $status nur laufende (Rounds::RUNNING) oder beendete (Rounds::FINISHED)
     * @return list<array<mixed>>
     */
    public function all(?string $player = null, ?string $status = null): array
    {
        return $this->fetchAll('/rounds', array_filter(
            ['player' => $player, 'status' => $status],
            fn($v) => $v !== null
        ));
    }

    /**
     * Die laufenden Runden, optional nur die eines Spielers. [] bei Fehler.
     *
     * @return list<array<mixed>>
     */
    public function running(?string $player = null): array
    {
        return $this->all($player, self::RUNNING);
    }

    /**
     * @return array<mixed>|null|false die Runde, null wenn es keine mit diesem Key gibt, false bei Fehler
     */
    public function get(string $key): array|null|false
    {
        return $this->fetchOrNull($this->path($key));
    }

    public function exists(string $key): bool
    {
        return (bool) $this->get($key);
    }

    /**
     * Startet eine Runde. Ohne $key erzeugt friendlyplay einen (r-…).
     * Gibt es den Key schon, kommt false (lastError()->isInvalid()).
     *
     * @param string|null $key eigener Key, z.B. die Match-ID (Buchstaben, Ziffern, -, _, :)
     * @param list<string> $players Kennungen der teilnehmenden Spieler
     * @param mixed $settings Einstellungen der Runde (beliebiges JSON, z.B. ['map' => 'harbour'])
     * @param string|null $title Name der Runde
     * @param array<string, mixed> $fields Zusatzfelder der Runde, z.B. ['karte' => 'Hafen']
     * @return array<mixed>|false die neue Runde
     */
    public function start(
        ?string $key = null,
        array $players = [],
        mixed $settings = null,
        ?string $title = null,
        array $fields = []
    ): array|false {
        return $this->send('POST', '/rounds', array_filter([
            'key' => $key,
            'title' => $title,
            'settings' => $settings,
            'fields' => $fields ? (object) $fields : null,
            'players' => $players ? array_values($players) : null,
        ], fn($v) => $v !== null));
    }

    /**
     * Ändert eine Runde. Mögliche Schlüssel: title, status (running|finished),
     * settings (ersetzt die Einstellungen; null entfernt sie), fields
     * (Zusatzfelder, siehe saveFields()).
     *
     * @param array<string, mixed> $changes
     * @return array<mixed>|false die geänderte Runde
     */
    public function update(string $key, array $changes): array|false
    {
        return $this->send('PATCH', $this->path($key), $changes);
    }

    /**
     * Beendet die Runde (endedAt wird gesetzt).
     *
     * @return array<mixed>|false
     */
    public function finish(string $key): array|false
    {
        return $this->update($key, ['status' => self::FINISHED]);
    }

    /**
     * Ersetzt die Einstellungen der Runde (null entfernt sie).
     *
     * @return array<mixed>|false
     */
    public function saveSettings(string $key, mixed $settings): array|false
    {
        return $this->update($key, ['settings' => $settings]);
    }

    /**
     * Setzt Zusatzfelder der Runde. Nicht genannte Felder bleiben, wie sie
     * sind; null (oder "") leert eines. Ein unbekannter Key oder falscher Typ
     * lehnt alles ab (false, lastError()->isInvalid()).
     *
     * @param array<string, mixed> $fields z.B. ['karte' => 'Wüste']
     * @return array<mixed>|false die geänderte Runde
     */
    public function saveFields(string $key, array $fields): array|false
    {
        return $this->update($key, ['fields' => (object) $fields]);
    }

    /**
     * Löscht die Runde mit Fortschritt und Einstellungen. Ihre Signale und
     * Ergebnisse bleiben erhalten, nur ohne Runde.
     */
    public function delete(string $key): bool
    {
        return $this->send('DELETE', $this->path($key)) !== false;
    }

    /**
     * Ein Spieler nimmt an der Runde teil, optional gleich mit Fortschritt.
     *
     * @return array<mixed>|false die Teilnahme
     */
    public function join(string $key, string $player, mixed $progress = null): array|false
    {
        $body = ['player' => $player];
        if ($progress !== null) {
            $body['progress'] = $progress;
        }

        return $this->send('POST', $this->path($key) . '/players', $body);
    }

    /** Der Spieler verlässt die Runde, sein Fortschritt verschwindet. */
    public function leave(string $key, string $player): bool
    {
        return $this->send('DELETE', $this->playerPath($key, $player)) !== false;
    }

    /**
     * Die Teilnahme des Spielers (identifier, displayName, progress, joinedAt).
     *
     * @return array<mixed>|null|false null, wenn er nicht teilnimmt (oder es die Runde nicht gibt),
     *         false bei Fehler
     */
    public function participant(string $key, string $player): array|null|false
    {
        return $this->fetchOrNull($this->playerPath($key, $player));
    }

    /**
     * Nur der Fortschritt des Spielers in der Runde, so wie das Spiel ihn
     * gespeichert hat. null, wenn keiner gespeichert ist, er nicht teilnimmt
     * oder bei Fehler (siehe lastError()).
     */
    public function progress(string $key, string $player): mixed
    {
        $participant = $this->participant($key, $player);

        return $participant ? ($participant['progress'] ?? null) : null;
    }

    /**
     * Ersetzt den Fortschritt des Spielers in der Runde (beliebiges JSON;
     * null entfernt ihn). Nimmt er nicht teil, kommt false (lastError()->isNotFound()).
     *
     * @return array<mixed>|false die Teilnahme
     */
    public function saveProgress(string $key, string $player, mixed $progress): array|false
    {
        return $this->send('PATCH', $this->playerPath($key, $player), ['progress' => $progress]);
    }

    private function path(string $key): string
    {
        return '/rounds/' . Client::segment($key);
    }

    private function playerPath(string $key, string $player): string
    {
        return $this->path($key) . '/players/' . Client::segment($player);
    }
}

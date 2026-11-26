<?php

namespace Atwx\FriendlyPlay\Resources;

use Atwx\FriendlyPlay\Client;

/**
 * Leaderboards des Spiels: $fp->Leaderboards->add('highscore', 1250, 'user-42').
 *
 * Ein Leaderboard ist ein Array mit key, title, type (number|time),
 * better (higher|lower), keep (all|best|worst), perRound (eigene Rangliste je
 * Spielrunde) und entryCount. Angelegt
 * werden Leaderboards in friendlyplay selbst, hier nur Einträge.
 * Bei Fehlern kommt false zurück, Details liefert $fp->lastError().
 */
class Leaderboards extends Resource
{
    /** @return list<array<mixed>> [] bei Fehler */
    public function all(): array
    {
        return $this->fetchAll('/leaderboards');
    }

    /**
     * @return array<mixed>|null|false das Leaderboard, null wenn es keins mit
     *         diesem Key gibt, false bei Fehler
     */
    public function get(string $key): array|null|false
    {
        $all = $this->all();
        if (!$all && $this->friendlyPlay->lastError()) {
            return false;
        }
        foreach ($all as $leaderboard) {
            if (($leaderboard['key'] ?? null) === $key) {
                return $leaderboard;
            }
        }

        return null;
    }

    /**
     * Rangliste, Bester zuerst.
     *
     * @param string|null $round Key einer Spielrunde: nur ihre Ergebnisse, mit dem Platz darin
     * @return array{items: list<array<mixed>>, total: int, limit: int, offset: int}|false
     *         Einträge mit id, rank, name, player, value, display, round, created
     */
    public function ranking(string $key, int $limit = 10, int $offset = 0, ?string $round = null): array|false
    {
        $query = ['limit' => $limit, 'offset' => $offset];
        if ($round !== null) {
            $query['round'] = $round;
        }

        return $this->send('GET', $this->path($key), null, $query);
    }

    /**
     * Trägt ein Ergebnis ein – entweder für einen Spieler ($player = Kennung)
     * oder nur mit einem Namen ($name).
     *
     * $value: Zahl; bei Zeit-Leaderboards Millisekunden oder Text wie "1:23.456".
     * $round: Key der Spielrunde, in der das Ergebnis erzielt wurde (Pflicht bei
     * Leaderboards mit Rangliste je Spielrunde); der Spieler nimmt dann an ihr teil.
     *
     * @return array{kept: bool, entry: array<mixed>}|false kept = false, wenn das Leaderboard
     *         nur den besten Wert je Spieler behält und dieser es nicht war
     */
    public function add(
        string $key,
        int|float|string $value,
        ?string $player = null,
        ?string $name = null,
        ?string $round = null
    ): array|false {
        $body = ['value' => $value] + self::who($player, $name);
        if ($round !== null) {
            $body['round'] = $round;
        }

        return $this->send('POST', $this->path($key), $body);
    }

    private function path(string $key): string
    {
        return '/leaderboards/' . Client::segment($key) . '/entries';
    }
}

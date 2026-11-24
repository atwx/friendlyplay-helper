<?php

namespace Atwx\FriendlyPlay\Resources;

use Atwx\FriendlyPlay\Client;

/**
 * Achievements des Spiels: $fp->Achievements->unlock('geheimer-raum', 'user-42').
 *
 * Achievements werden in friendlyplay angelegt (Titel, Icon, Bedingungen).
 * Achievements mit Bedingungen schaltet friendlyplay beim Auslösen von Signalen
 * selbst frei; die Antwort von $fp->Signals->trigger() enthält dann
 * unlockedAchievements. Achievements ohne Bedingungen schaltet das Spiel mit
 * unlock() frei.
 *
 * Ein Achievement ist ein Array mit key, title, lockedDescription,
 * unlockedDescription, hidden, category, level, icon (URL, 512×512) und
 * conditions (list von {signal, count}) sowie language (Sprache der Texte,
 * null wenn das Spiel keine Sprachen hat). Für einen Spieler kommen unlocked,
 * unlockedAt und progress (list von {signal, count, required}) dazu.
 *
 * Titel, Beschreibungen und Kategorie kommen in der Sprache von
 * $fp->setLanguage('en') (sonst der ersten Sprache des Spiels).
 *
 * Lesen braucht das Recht „lesen“, unlock()/revoke() das Recht
 * „Achievements freischalten und entziehen“.
 * Bei Fehlern kommt false (Listen: []) zurück, Details liefert $fp->lastError().
 */
class Achievements extends Resource
{
    /**
     * Alle Achievements des Spiels, auch versteckte. [] bei Fehler.
     *
     * @return list<array<mixed>>
     */
    public function all(): array
    {
        return $this->fetchAll('/achievements', $this->lang());
    }

    /**
     * Alle Achievements mit Fortschritt des Spielers. [] bei Fehler
     * (z.B. unbekannter Spieler, siehe lastError()).
     *
     * @return list<array<mixed>>
     */
    public function forPlayer(string $player): array
    {
        $result = $this->send('GET', $this->playerPath($player), null, $this->lang());

        return $result ? ($result['items'] ?? []) : [];
    }

    /**
     * Nur die freigeschalteten Achievements des Spielers. [] bei Fehler.
     *
     * @return list<array<mixed>>
     */
    public function unlocked(string $player): array
    {
        return array_values(array_filter(
            $this->forPlayer($player),
            fn(array $achievement) => !empty($achievement['unlocked'])
        ));
    }

    /**
     * Ein Achievement mit Fortschritt des Spielers.
     *
     * @return array<mixed>|false false bei Fehler (unbekannter Key: lastError()->isInvalid(),
     *         unbekannter Spieler: lastError()->isNotFound())
     */
    public function get(string $key, string $player): array|false
    {
        return $this->send('GET', $this->playerPath($player, $key), null, $this->lang());
    }

    /** Hat der Spieler das Achievement freigeschaltet? false auch bei Fehler. */
    public function has(string $key, string $player): bool
    {
        $achievement = $this->get($key, $player);

        return $achievement !== false && !empty($achievement['unlocked']);
    }

    /**
     * Schaltet ein Achievement für den Spieler frei, auch wenn die Bedingungen
     * nicht erfüllt sind. Hat er es schon, passiert nichts.
     *
     * @return array<mixed>|false das Achievement mit Fortschritt (unlocked, unlockedAt)
     */
    public function unlock(string $key, string $player): array|false
    {
        return $this->send('PUT', $this->playerPath($player, $key), null, $this->lang());
    }

    /**
     * Entzieht dem Spieler ein Achievement. Hat es Bedingungen, wird es beim
     * nächsten passenden Signal wieder freigeschaltet, sofern sie erfüllt sind.
     *
     * @return array<mixed>|false das Achievement mit Fortschritt
     */
    public function revoke(string $key, string $player): array|false
    {
        return $this->send('DELETE', $this->playerPath($player, $key), null, $this->lang());
    }

    private function playerPath(string $player, ?string $key = null): string
    {
        $path = '/players/' . Client::segment($player) . '/achievements';

        return $key !== null ? $path . '/' . Client::segment($key) : $path;
    }
}

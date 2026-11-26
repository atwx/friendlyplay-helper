<?php

namespace Atwx\FriendlyPlay\Resources;

use Atwx\FriendlyPlay\Client;

/**
 * Spieler des Spiels: $fp->Players->add('user-42', 'Mia').
 *
 * Ein Spieler ist ein Array mit identifier, name, displayName, settings,
 * fields (Zusatzfelder, ['team' => 'Rot', …]) und – nur mit dem Recht
 * „Spieler verwalten“ – hash. Ändern/Anlegen/Löschen braucht dieses Recht.
 *
 * Zusatzfelder legst du in friendlyplay beim Spiel fest (Spieler → Zusatzfelder);
 * $fp->game()['playerFields'] listet sie mit key, title und type.
 * Bei Fehlern kommt false zurück, Details liefert $fp->lastError().
 */
class Players extends Resource
{
    /**
     * Alle Spieler, optional gefiltert (Teil von Kennung oder Name). [] bei Fehler.
     *
     * @return list<array<mixed>>
     */
    public function all(?string $search = null): array
    {
        return $this->fetchAll('/players', $search !== null ? ['q' => $search] : []);
    }

    /**
     * @return array<mixed>|null|false der Spieler, null wenn es ihn nicht gibt, false bei Fehler
     */
    public function get(string $identifier): array|null|false
    {
        return $this->fetchOrNull($this->path($identifier));
    }

    public function exists(string $identifier): bool
    {
        return (bool) $this->get($identifier);
    }

    /**
     * Legt einen Spieler an. Ohne $hash erzeugt friendlyplay einen.
     * Gibt es die Kennung schon oder passt ein Zusatzfeld nicht, kommt false
     * (lastError()->isInvalid()).
     *
     * @param array<string, mixed> $fields Zusatzfelder, z.B. ['team' => 'Rot', 'level' => 3]
     * @return array<mixed>|false der Spieler inkl. hash
     */
    public function add(
        string $identifier,
        ?string $name = null,
        ?string $hash = null,
        array $fields = []
    ): array|false {
        return $this->send('POST', '/players', array_filter([
            'identifier' => $identifier,
            'name' => $name,
            'hash' => $hash,
            'fields' => $fields ? (object) $fields : null,
        ], fn($v) => $v !== null));
    }

    /**
     * Ändert einen Spieler. Mögliche Schlüssel: identifier, name ("" entfernt
     * den Namen), hash, newHash (true = neuen Hash erzeugen), settings,
     * fields (Zusatzfelder, siehe saveFields()).
     *
     * @param array<string, mixed> $changes
     * @return array<mixed>|false der geänderte Spieler inkl. hash
     */
    public function update(string $identifier, array $changes): array|false
    {
        return $this->send('PATCH', $this->path($identifier), $changes);
    }

    /**
     * Ändert den Anzeigenamen (null entfernt ihn).
     *
     * @return array<mixed>|false
     */
    public function rename(string $identifier, ?string $name): array|false
    {
        return $this->update($identifier, ['name' => $name ?? '']);
    }

    /**
     * Setzt Zusatzfelder des Spielers. Nicht genannte Felder bleiben, wie sie
     * sind; null (oder "") leert eines. Ein unbekannter Key oder falscher Typ
     * lehnt alles ab (false, lastError()->isInvalid()).
     *
     * @param array<string, mixed> $fields z.B. ['team' => 'Blau', 'level' => null]
     * @return array<mixed>|false der geänderte Spieler
     */
    public function saveFields(string $identifier, array $fields): array|false
    {
        return $this->update($identifier, ['fields' => (object) $fields]);
    }

    /**
     * Die Zusatzfelder des Spielers (key => Wert, nur die mit Wert).
     * null, wenn es ihn nicht gibt oder bei Fehler (siehe lastError()).
     *
     * @return array<string, mixed>|null
     */
    public function fields(string $identifier): ?array
    {
        $player = $this->get($identifier);

        return $player ? ($player['fields'] ?? []) : null;
    }

    /**
     * Lässt friendlyplay einen neuen Hash erzeugen. Sitzungen mit dem alten
     * Hash laufen spätestens nach 30 Minuten ab.
     *
     * @return array<mixed>|false der Spieler mit neuem hash
     */
    public function newHash(string $identifier): array|false
    {
        return $this->update($identifier, ['newHash' => true]);
    }

    /** Löscht einen Spieler samt seiner Ergebnisse. */
    public function delete(string $identifier): bool
    {
        return $this->send('DELETE', $this->path($identifier)) !== false;
    }

    /**
     * Holt den Spieler oder legt ihn an. Ein abweichender Name wird aktualisiert.
     *
     * @return array<mixed>|false
     */
    public function ensure(string $identifier, ?string $name = null): array|false
    {
        $player = $this->get($identifier);
        if ($player === false) {
            return false;
        }
        if ($player === null) {
            return $this->add($identifier, $name);
        }
        if ($name !== null && ($player['name'] ?? null) !== $name) {
            return $this->rename($identifier, $name);
        }

        return $player;
    }

    private function path(string $identifier): string
    {
        return '/players/' . Client::segment($identifier);
    }
}

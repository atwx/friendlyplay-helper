<?php

namespace Atwx\FriendlyPlay;

use Atwx\FriendlyPlay\Resources\Resource;
use DateTimeInterface;

/**
 * Baut Einträge für FriendlyPlay::batch().
 *
 *     $fp->batch([
 *         BatchItem::score('highscore', 1250, 'user-42'),
 *         BatchItem::signal('runde-beendet', ['runde' => 3], 'user-42'),
 *     ]);
 */
class BatchItem
{
    /**
     * @return array<string, mixed>
     */
    public static function score(
        string $leaderboard,
        int|float|string $value,
        ?string $player = null,
        ?string $name = null,
        ?string $round = null
    ): array {
        $item = ['leaderboard' => $leaderboard, 'value' => $value] + Resource::who($player, $name);
        if ($round !== null) {
            $item['round'] = $round;
        }

        return $item;
    }

    /**
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    public static function signal(
        string $key,
        array $fields = [],
        ?string $player = null,
        ?DateTimeInterface $at = null,
        ?string $round = null
    ): array {
        $item = ['signal' => $key, 'fields' => (object) $fields];
        if ($player !== null) {
            $item['player'] = $player;
        }
        if ($at !== null) {
            $item['at'] = $at->format(DATE_ATOM);
        }
        if ($round !== null) {
            $item['round'] = $round;
        }

        return $item;
    }
}

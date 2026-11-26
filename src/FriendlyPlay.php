<?php

namespace Atwx\FriendlyPlay;

use Atwx\FriendlyPlay\Resources\Achievements;
use Atwx\FriendlyPlay\Resources\Leaderboards;
use Atwx\FriendlyPlay\Resources\Players;
use Atwx\FriendlyPlay\Resources\Rounds;
use Atwx\FriendlyPlay\Resources\Sessions;
use Atwx\FriendlyPlay\Resources\Signals;
use Psr\Log\LoggerInterface;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Environment;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\i18n\i18n;

/**
 * Vereinfachte Schnittstelle zu friendlyplay für Silverstripe.
 *
 *     $fp = FriendlyPlay::singleton();
 *     $fp->Players->add('user-42', 'Mia');
 *     $fp->Players->get('user-42');
 *     $fp->Leaderboards->add('highscore', 1250, 'user-42');
 *     $fp->Leaderboards->ranking('highscore', 10);
 *     $fp->Signals->trigger('station-erreicht', ['station' => 3], 'user-42');
 *     $fp->Achievements->unlock('geheimer-raum', 'user-42');
 *     $fp->Rounds->start('match-8812', ['user-42', 'user-7']);
 *
 * Zugangsdaten kommen aus der Umgebung: FRIENDLYPLAY_ACCESS (gk_…),
 * FRIENDLYPLAY_CODE (gs_…) und optional FRIENDLYPLAY_URL.
 *
 * Sprache der Achievement-Texte: setLanguage('en') bzw. language/use_locale
 * in der Konfiguration (siehe getLanguage()).
 *
 * Fehler werfen standardmäßig keine Exception: die Methoden geben false
 * (Listen: []) zurück, lastError() liefert den Grund, und der Fehler wird
 * geloggt. Mit throw_exceptions: true wird stattdessen geworfen.
 */
class FriendlyPlay
{
    use Injectable;
    use Configurable;

    /** Adresse des friendlyplay-Servers, falls FRIENDLYPLAY_URL nicht gesetzt ist. */
    private static string $base_url = 'https://friendlyplay.atw.cx';

    /** Timeout je Anfrage in Sekunden. */
    private static float $timeout = 5;

    /**
     * false (Standard): Fehler werden abgefangen und geloggt, die Methoden
     * geben false bzw. [] zurück, Details liefert lastError().
     * true: Fehler werden als FriendlyPlayException geworfen.
     */
    private static bool $throw_exceptions = false;

    /**
     * Sprache für übersetzbare Texte (Achievements), z.B. 'en' oder 'fr, en'.
     * null: die erste Sprache des Spiels (bzw. die aktuelle Locale, siehe use_locale).
     */
    private static ?string $language = null;

    /**
     * true: ohne gesetzte Sprache die aktuelle Silverstripe-Locale verwenden
     * (i18n::get_locale(), z.B. de_DE). friendlyplay findet dazu die passende
     * Sprache (de-DE → de) und nimmt sonst die erste Sprache des Spiels.
     */
    private static bool $use_locale = false;

    /** @var array<string, string> */
    private static array $dependencies = [
        'logger' => '%$' . LoggerInterface::class,
    ];

    public readonly Players $Players;
    public readonly Leaderboards $Leaderboards;
    public readonly Signals $Signals;
    public readonly Sessions $Sessions;
    public readonly Achievements $Achievements;
    public readonly Rounds $Rounds;

    /** Wird per Injector gesetzt (siehe $dependencies). */
    public ?LoggerInterface $logger = null;

    private ?Client $client;

    private ?FriendlyPlayException $lastError = null;

    private ?bool $throwExceptions = null;

    private ?string $currentLanguage = null;

    public function __construct(?Client $client = null)
    {
        $this->client = $client;
        $this->Players = new Players($this);
        $this->Leaderboards = new Leaderboards($this);
        $this->Signals = new Signals($this);
        $this->Sessions = new Sessions($this);
        $this->Achievements = new Achievements($this);
        $this->Rounds = new Rounds($this);
    }

    /** Sind Zugangs-ID und Zugangscode gesetzt? */
    public static function isConfigured(): bool
    {
        return (bool) Environment::getEnv('FRIENDLYPLAY_ACCESS') && (bool) Environment::getEnv('FRIENDLYPLAY_CODE');
    }

    /** Der signierende Low-Level-Client, z.B. für request($method, $path, $body, $query). */
    public function getClient(): Client
    {
        if ($this->client === null) {
            $access = (string) Environment::getEnv('FRIENDLYPLAY_ACCESS');
            if ($access === '') {
                throw new FriendlyPlayException('Keine Zugangs-ID (FRIENDLYPLAY_ACCESS) konfiguriert.');
            }
            $this->client = new Client(
                (string) (Environment::getEnv('FRIENDLYPLAY_URL') ?: static::config()->get('base_url')),
                $access,
                Environment::getEnv('FRIENDLYPLAY_CODE') ?: null,
                null,
                (float) static::config()->get('timeout')
            );
        }

        return $this->client;
    }

    /**
     * Fehler der letzten Anfrage (null = erfolgreich). getMessage() enthält
     * den Fehlertext von friendlyplay, getStatus() den HTTP-Status.
     */
    public function lastError(): ?FriendlyPlayException
    {
        return $this->lastError;
    }

    /** Überschreibt throw_exceptions für diese Instanz. */
    public function setThrowExceptions(bool $throw): static
    {
        $this->throwExceptions = $throw;
        return $this;
    }

    /**
     * Sprache für übersetzbare Texte in den Antworten (Titel, Beschreibungen
     * und Kategorie von Achievements). Codes wie 'en', 'en-US' oder 'de_DE';
     * mehrere ['fr', 'en'] werden der Reihe nach probiert. Fehlt eine Sprache
     * oder Übersetzung, liefert friendlyplay die erste Sprache des Spiels.
     * null setzt auf die Konfiguration zurück.
     *
     * @param string|list<string>|null $language
     */
    public function setLanguage(string|array|null $language): static
    {
        $this->currentLanguage = self::normalizeLanguage($language);
        return $this;
    }

    /**
     * Die Sprache, die mitgeschickt wird (?lang=…), oder null für die erste
     * Sprache des Spiels. Reihenfolge: setLanguage(), Konfiguration language,
     * bei use_locale die aktuelle Locale.
     */
    public function getLanguage(): ?string
    {
        if ($this->currentLanguage !== null) {
            return $this->currentLanguage;
        }
        try {
            $config = static::config();
            $configured = self::normalizeLanguage($config->get('language'));
            if ($configured === null && $config->get('use_locale')) {
                $configured = self::normalizeLanguage(i18n::get_locale());
            }
        } catch (\BadMethodCallException) {
            // Ohne geladene Silverstripe-Konfiguration (z.B. in Unit-Tests): keine Sprache
            $configured = null;
        }

        return $configured;
    }

    /**
     * Führt $callback mit einer anderen Sprache aus und stellt danach die
     * vorherige wieder her.
     *
     *     $fp->withLanguage('en', fn() => $fp->Achievements->forPlayer('user-42'));
     *
     * @template T
     * @param string|list<string> $language
     * @param callable(): T $callback
     * @return T
     */
    public function withLanguage(string|array $language, callable $callback): mixed
    {
        $previous = $this->currentLanguage;
        $this->setLanguage($language);
        try {
            return $callback();
        } finally {
            $this->currentLanguage = $previous;
        }
    }

    /**
     * Query-Parameter für Anfragen mit übersetzbaren Texten.
     *
     * @return array<string, string>
     */
    public function languageQuery(): array
    {
        $language = $this->getLanguage();

        return $language !== null ? ['lang' => $language] : [];
    }

    /**
     * @param string|list<string>|null $language
     */
    private static function normalizeLanguage(string|array|null $language): ?string
    {
        $codes = array_filter(array_map(
            fn($code) => str_replace('_', '-', trim((string) $code)),
            is_array($language) ? $language : explode(',', (string) $language)
        ), fn($code) => $code !== '');

        return $codes ? implode(', ', $codes) : null;
    }

    /**
     * Führt eine Anfrage aus und fängt Fehler ab: merkt sich den Fehler,
     * loggt ihn und gibt $fallback zurück (oder wirft, wenn throw_exceptions).
     *
     * @template T
     * @param callable(): T $request
     * @return T|mixed
     */
    public function attempt(callable $request, mixed $fallback = false): mixed
    {
        $this->lastError = null;
        try {
            return $request();
        } catch (FriendlyPlayException $e) {
            $this->lastError = $e;
            if ($this->throwExceptions ?? (bool) static::config()->get('throw_exceptions')) {
                throw $e;
            }
            $this->logger?->warning('friendlyplay: ' . $e->getMessage(), [
                'status' => $e->getStatus(),
                'exception' => $e,
            ]);

            return $fallback;
        }
    }

    /**
     * Das Spiel mit seinen Leaderboards, Signalen, Achievements, Sprachen und
     * Zusatzfeldern (playerFields, roundFields: je list von key, title, type); false bei Fehler.
     *
     * @return array{game: array<mixed>, leaderboards: list<array<mixed>>, signals: list<array<mixed>>,
     *               playerFields: list<array<mixed>>, roundFields: list<array<mixed>>,
     *               scopes: list<string>}|false
     */
    public function game(): array|false
    {
        return $this->attempt(fn() => $this->getClient()->request('GET', '/game', null, $this->languageQuery()));
    }

    /**
     * Mehrere Ergebnisse/Signale in einer Anfrage – am einfachsten mit
     * BatchItem::score() / BatchItem::signal() zusammenstellen. Mehr als 100
     * Einträge werden automatisch auf mehrere Anfragen verteilt.
     *
     * Fehler einzelner Einträge stehen im Ergebnis (ok: false, error) – in
     * derselben Reihenfolge wie $items. false, wenn die Anfrage scheitert.
     *
     * @param list<array<string, mixed>> $items
     * @return list<array<mixed>>|false
     */
    public function batch(array $items): array|false
    {
        return $this->attempt(function () use ($items) {
            $results = [];
            foreach (array_chunk($items, 100) as $chunk) {
                $response = $this->getClient()->request(
                    'POST',
                    '/batch',
                    ['items' => $chunk],
                    $this->languageQuery()
                );
                array_push($results, ...($response['results'] ?? []));
            }

            return $results;
        });
    }
}

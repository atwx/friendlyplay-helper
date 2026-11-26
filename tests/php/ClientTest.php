<?php

namespace Atwx\FriendlyPlay\Tests;

use Atwx\FriendlyPlay\BatchItem;
use Atwx\FriendlyPlay\Client;
use Atwx\FriendlyPlay\FriendlyPlay;
use Atwx\FriendlyPlay\FriendlyPlayException;
use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

class ClientTest extends TestCase
{
    /** @var list<array{request: RequestInterface}> */
    private array $history = [];

    private function client(Response ...$responses): Client
    {
        $this->history = [];
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));

        return new Client('https://fp.example', 'gk_test', 'gs_secret', new HttpClient(['handler' => $stack]));
    }

    private function json(int $status, array $data, array $headers = []): Response
    {
        return new Response($status, $headers + ['Content-Type' => 'application/json'], json_encode($data));
    }

    public function testSignatureMatchesCanonicalString(): void
    {
        $body = '{"player":"user-42","value":1250}';
        $canonical = "POST\n/api/game/v1/leaderboards/highscore/entries\n1763474400\nabcdefabcdefabcd\n"
            . hash('sha256', $body);

        $this->assertSame(
            hash_hmac('sha256', $canonical, 'gs_secret'),
            Client::sign(
                'gs_secret',
                'post',
                '/api/game/v1/leaderboards/highscore/entries',
                1763474400,
                'abcdefabcdefabcd',
                $body
            )
        );
    }

    public function testSignedRequestSendsHeadersAndSignedBody(): void
    {
        $client = $this->client($this->json(201, ['kept' => true, 'entry' => ['rank' => 1]]));
        $result = $client->request(
            'POST',
            '/leaderboards/highscore/entries',
            ['player' => 'user-42', 'value' => 1250],
            ['x' => 1]
        );

        $this->assertTrue($result['kept']);
        $request = $this->history[0]['request'];
        $this->assertSame('/api/game/v1/leaderboards/highscore/entries', $request->getUri()->getPath());
        $this->assertSame('x=1', $request->getUri()->getQuery());
        $this->assertSame('gk_test', $request->getHeaderLine('X-FP-Access'));
        $this->assertSame(32, strlen($request->getHeaderLine('X-FP-Nonce')));

        $body = (string) $request->getBody();
        $this->assertSame('{"player":"user-42","value":1250}', $body);
        $this->assertSame(
            Client::sign(
                'gs_secret',
                'POST',
                '/api/game/v1/leaderboards/highscore/entries',
                (int) $request->getHeaderLine('X-FP-Timestamp'),
                $request->getHeaderLine('X-FP-Nonce'),
                $body
            ),
            $request->getHeaderLine('X-FP-Signature')
        );
    }

    public function testGetRequestSignsEmptyBody(): void
    {
        $client = $this->client($this->json(200, ['game' => []]));
        $client->request('GET', '/game');

        $request = $this->history[0]['request'];
        $this->assertSame('', (string) $request->getBody());
        $this->assertSame(
            Client::sign(
                'gs_secret',
                'GET',
                '/api/game/v1/game',
                (int) $request->getHeaderLine('X-FP-Timestamp'),
                $request->getHeaderLine('X-FP-Nonce'),
                ''
            ),
            $request->getHeaderLine('X-FP-Signature')
        );
    }

    public function testErrorsBecomeExceptions(): void
    {
        $client = $this->client($this->json(429, ['error' => 'Too many requests'], ['Retry-After' => '3']));

        try {
            $client->request('GET', '/game');
            $this->fail('Exception erwartet');
        } catch (FriendlyPlayException $e) {
            $this->assertTrue($e->isRateLimited());
            $this->assertSame(3, $e->getRetryAfter());
            $this->assertSame('Too many requests', $e->getMessage());
        }
    }

    public function testSessionIsUnsignedAndCarriesAccess(): void
    {
        $client = $this->client($this->json(200, ['token' => 'fps_x']));
        $client->startSession(['player' => 'user-42', 'playerHash' => 'h']);

        $request = $this->history[0]['request'];
        $this->assertSame('', $request->getHeaderLine('X-FP-Signature'));
        $this->assertSame('{"access":"gk_test","player":"user-42","playerHash":"h"}', (string) $request->getBody());
    }

    public function testFacadeReturnsNullForUnknownPlayerAndEncodesPath(): void
    {
        $fp = new FriendlyPlay($this->client($this->json(404, ['error' => 'Unknown player'])));

        $this->assertNull($fp->Players->get('a b/c'));
        $this->assertSame('/api/game/v1/players/a%20b%2Fc', $this->history[0]['request']->getUri()->getPath());
    }

    public function testSignalSendsEmptyFieldsAsObject(): void
    {
        $fp = new FriendlyPlay($this->client($this->json(201, ['id' => 1])));
        $fp->Signals->trigger('start', [], 'user-42');

        $this->assertSame('{"fields":{},"player":"user-42"}', (string) $this->history[0]['request']->getBody());
    }

    public function testLeaderboardAddSendsValueAndPlayer(): void
    {
        $fp = new FriendlyPlay($this->client($this->json(201, ['kept' => true, 'entry' => []])));
        $result = $fp->Leaderboards->add('highscore', 1250, 'user-42');

        $this->assertTrue($result['kept']);
        $request = $this->history[0]['request'];
        $this->assertSame('/api/game/v1/leaderboards/highscore/entries', $request->getUri()->getPath());
        $this->assertSame('{"value":1250,"player":"user-42"}', (string) $request->getBody());
    }

    public function testLeaderboardAddNeedsExactlyPlayerOrName(): void
    {
        $fp = new FriendlyPlay($this->client());
        $this->expectException(\InvalidArgumentException::class);
        $fp->Leaderboards->add('highscore', 1250);
    }

    public function testPlayersAddOmitsEmptyFields(): void
    {
        $fp = new FriendlyPlay($this->client($this->json(201, ['identifier' => 'user-42', 'hash' => 'h'])));
        $fp->Players->add('user-42', 'Mia');

        $request = $this->history[0]['request'];
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('{"identifier":"user-42","name":"Mia"}', (string) $request->getBody());
    }

    public function testPlayerFieldsAreSentAsObject(): void
    {
        $fp = new FriendlyPlay($this->client(
            $this->json(201, ['identifier' => 'user-42', 'fields' => ['team' => 'Rot']]),
            $this->json(200, ['identifier' => 'user-42', 'fields' => ['team' => 'Blau']]),
            $this->json(200, ['identifier' => 'user-42', 'fields' => ['team' => 'Blau']]),
            $this->json(404, ['error' => 'Unknown player'])
        ));

        $fp->Players->add('user-42', fields: ['team' => 'Rot', 'level' => 3]);
        $fp->Players->saveFields('user-42', ['team' => 'Blau', 'level' => null]);
        $this->assertSame(['team' => 'Blau'], $fp->Players->fields('user-42'));
        $this->assertNull($fp->Players->fields('user-43'));

        $this->assertSame(
            '{"identifier":"user-42","fields":{"team":"Rot","level":3}}',
            (string) $this->history[0]['request']->getBody()
        );
        $request = $this->history[1]['request'];
        $this->assertSame('PATCH', $request->getMethod());
        $this->assertSame('/api/game/v1/players/user-42', $request->getUri()->getPath());
        $this->assertSame('{"fields":{"team":"Blau","level":null}}', (string) $request->getBody());
    }

    public function testFailedRequestReturnsFalseAndKeepsError(): void
    {
        $fp = (new FriendlyPlay($this->client(
            $this->json(422, ['error' => 'Das Spiel hat schon einen Spieler mit dieser Kennung']),
            $this->json(201, ['identifier' => 'user-43'])
        )))->setThrowExceptions(false);

        $this->assertFalse($fp->Players->add('user-42'));
        $this->assertTrue($fp->lastError()->isInvalid());
        $this->assertSame('Das Spiel hat schon einen Spieler mit dieser Kennung', $fp->lastError()->getMessage());

        // Erfolgreiche Anfrage setzt den Fehler zurück
        $this->assertNotFalse($fp->Players->add('user-43'));
        $this->assertNull($fp->lastError());
    }

    public function testFailedListReturnsEmptyArray(): void
    {
        $fp = (new FriendlyPlay($this->client($this->json(403, ['error' => 'Forbidden']))))
            ->setThrowExceptions(false);

        $this->assertSame([], $fp->Leaderboards->all());
        $this->assertTrue($fp->lastError()->isForbidden());
    }

    public function testDeleteReturnsBool(): void
    {
        $fp = (new FriendlyPlay($this->client(
            $this->json(200, ['deleted' => true]),
            $this->json(500, [])
        )))->setThrowExceptions(false);

        $this->assertTrue($fp->Players->delete('user-42'));
        $this->assertFalse($fp->Players->delete('user-42'));
    }

    public function testThrowExceptionsCanBeEnabled(): void
    {
        $fp = (new FriendlyPlay($this->client($this->json(422, ['error' => 'Ungültig']))))
            ->setThrowExceptions(true);

        $this->expectException(FriendlyPlayException::class);
        $fp->Leaderboards->add('highscore', 'abc', 'user-42');
    }

    public function testUnknownPlayerIsNullEvenWhenThrowing(): void
    {
        $fp = (new FriendlyPlay($this->client($this->json(404, ['error' => 'Unknown player']))))
            ->setThrowExceptions(true);

        $this->assertNull($fp->Players->get('user-42'));
    }

    public function testAchievementUnlockAndRevokeUsePlayerPath(): void
    {
        $fp = new FriendlyPlay($this->client(
            $this->json(201, ['key' => 'geheimer-raum', 'unlocked' => true]),
            $this->json(200, ['key' => 'geheimer-raum', 'unlocked' => false])
        ));

        $this->assertTrue($fp->Achievements->unlock('geheimer-raum', 'user 42')['unlocked']);
        $this->assertFalse($fp->Achievements->revoke('geheimer-raum', 'user 42')['unlocked']);

        $unlock = $this->history[0]['request'];
        $this->assertSame('PUT', $unlock->getMethod());
        $this->assertSame(
            '/api/game/v1/players/user%2042/achievements/geheimer-raum',
            $unlock->getUri()->getPath()
        );
        $this->assertSame('', (string) $unlock->getBody());
        $this->assertSame('DELETE', $this->history[1]['request']->getMethod());
    }

    public function testAchievementsForPlayerAndUnlockedFilter(): void
    {
        $items = ['items' => [
            ['key' => 'entdecker', 'unlocked' => false],
            ['key' => 'erste-schritte', 'unlocked' => true],
        ]];
        $fp = new FriendlyPlay($this->client($this->json(200, $items), $this->json(200, $items)));

        $this->assertCount(2, $fp->Achievements->forPlayer('user-42'));
        $this->assertSame(
            '/api/game/v1/players/user-42/achievements',
            $this->history[0]['request']->getUri()->getPath()
        );
        $this->assertSame(['erste-schritte'], array_column($fp->Achievements->unlocked('user-42'), 'key'));
    }

    public function testAchievementHasIsFalseOnError(): void
    {
        $fp = (new FriendlyPlay($this->client(
            $this->json(200, ['key' => 'entdecker', 'unlocked' => true]),
            $this->json(404, ['error' => 'Unknown player'])
        )))->setThrowExceptions(false);

        $this->assertTrue($fp->Achievements->has('entdecker', 'user-42'));
        $this->assertFalse($fp->Achievements->has('entdecker', 'user-43'));
        $this->assertTrue($fp->lastError()->isNotFound());
    }

    public function testNoLanguageSendsNoLangParameter(): void
    {
        $fp = new FriendlyPlay($this->client($this->json(200, ['items' => []])));
        $fp->Achievements->forPlayer('user-42');

        $this->assertSame('', $this->history[0]['request']->getUri()->getQuery());
    }

    public function testLanguageIsSentWithAchievementsSignalsGameAndBatch(): void
    {
        $fp = (new FriendlyPlay($this->client(
            $this->json(200, ['items' => []]),
            $this->json(201, ['id' => 1, 'unlockedAchievements' => []]),
            $this->json(200, ['game' => []]),
            $this->json(200, ['results' => []]),
            $this->json(201, ['kept' => true])
        )))->setLanguage('de_DE');

        $fp->Achievements->forPlayer('user-42');
        $fp->Signals->trigger('start', [], 'user-42');
        $fp->game();
        $fp->batch([['signal' => 'start']]);
        $fp->Leaderboards->add('highscore', 1, 'user-42');

        foreach ([0, 1, 2, 3] as $i) {
            $this->assertSame('lang=de-DE', $this->history[$i]['request']->getUri()->getQuery());
        }
        $this->assertSame('', $this->history[4]['request']->getUri()->getQuery());
    }

    public function testLanguageListAndWithLanguageRestores(): void
    {
        $fp = new FriendlyPlay($this->client(
            $this->json(200, ['items' => []]),
            $this->json(200, ['items' => []])
        ));
        $fp->setLanguage('en');

        $fp->withLanguage(['fr', 'en'], fn() => $fp->Achievements->forPlayer('user-42'));
        $this->assertSame('en', $fp->getLanguage());
        $fp->Achievements->forPlayer('user-42');

        $this->assertSame('lang=fr%2C%20en', $this->history[0]['request']->getUri()->getQuery());
        $this->assertSame('lang=en', $this->history[1]['request']->getUri()->getQuery());
    }

    public function testListsArePaged(): void
    {
        $fp = new FriendlyPlay($this->client(
            $this->json(200, ['items' => [['identifier' => 'a']], 'total' => 2, 'limit' => 500, 'offset' => 0]),
            $this->json(200, ['items' => [['identifier' => 'b']], 'total' => 2, 'limit' => 500, 'offset' => 1])
        ));

        $this->assertSame(['a', 'b'], array_column($fp->Players->all(), 'identifier'));
        $this->assertSame('limit=500&offset=1', $this->history[1]['request']->getUri()->getQuery());
    }

    public function testRoundStartSendsOnlyGivenFields(): void
    {
        $fp = new FriendlyPlay($this->client(
            $this->json(201, ['key' => 'match-8812', 'status' => 'running']),
            $this->json(201, ['key' => 'r-abc'])
        ));

        $round = $fp->Rounds->start('match-8812', ['user-42', 'user-7'], ['map' => 'harbour']);
        $this->assertSame('running', $round['status']);
        $fp->Rounds->start();

        $request = $this->history[0]['request'];
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('/api/game/v1/rounds', $request->getUri()->getPath());
        $this->assertSame(
            '{"key":"match-8812","settings":{"map":"harbour"},"players":["user-42","user-7"]}',
            (string) $request->getBody()
        );
        $this->assertSame('[]', (string) $this->history[1]['request']->getBody());
    }

    public function testRoundFieldsOnStartAndSave(): void
    {
        $fp = new FriendlyPlay($this->client(
            $this->json(201, ['key' => 'm1']),
            $this->json(200, ['key' => 'm1'])
        ));

        $fp->Rounds->start('m1', fields: ['karte' => 'Hafen']);
        $fp->Rounds->saveFields('m1', ['karte' => 'Wüste']);

        $this->assertSame('{"key":"m1","fields":{"karte":"Hafen"}}', (string) $this->history[0]['request']->getBody());
        $request = $this->history[1]['request'];
        $this->assertSame('PATCH', $request->getMethod());
        $this->assertSame('/api/game/v1/rounds/m1', $request->getUri()->getPath());
        $this->assertSame('{"fields":{"karte":"Wüste"}}', (string) $request->getBody());
    }

    public function testRoundListFiltersAndFinish(): void
    {
        $fp = new FriendlyPlay($this->client(
            $this->json(200, ['items' => [['key' => 'm1']], 'total' => 1, 'limit' => 500, 'offset' => 0]),
            $this->json(200, ['key' => 'm1', 'status' => 'finished'])
        ));

        $this->assertSame(['m1'], array_column($fp->Rounds->running('user-42'), 'key'));
        $this->assertSame(
            'player=user-42&status=running&limit=500&offset=0',
            $this->history[0]['request']->getUri()->getQuery()
        );

        $fp->Rounds->finish('m1');
        $request = $this->history[1]['request'];
        $this->assertSame('PATCH', $request->getMethod());
        $this->assertSame('/api/game/v1/rounds/m1', $request->getUri()->getPath());
        $this->assertSame('{"status":"finished"}', (string) $request->getBody());
    }

    public function testRoundGetAndParticipantAreNullWhenUnknown(): void
    {
        $fp = (new FriendlyPlay($this->client(
            $this->json(404, ['error' => 'Unknown round']),
            $this->json(404, ['error' => 'Not in round'])
        )))->setThrowExceptions(true);

        $this->assertNull($fp->Rounds->get('m1'));
        $this->assertNull($fp->Rounds->progress('m1', 'user 42'));
        $this->assertSame(
            '/api/game/v1/rounds/m1/players/user%2042',
            $this->history[1]['request']->getUri()->getPath()
        );
    }

    public function testRoundJoinLeaveAndProgress(): void
    {
        $fp = new FriendlyPlay($this->client(
            $this->json(201, ['identifier' => 'user-42', 'progress' => null]),
            $this->json(200, ['identifier' => 'user-42', 'progress' => ['level' => 3]]),
            $this->json(200, ['identifier' => 'user-42', 'progress' => ['level' => 3]]),
            $this->json(200, ['identifier' => 'user-42', 'progress' => null]),
            $this->json(200, ['deleted' => true])
        ));

        $fp->Rounds->join('m1', 'user-42');
        $fp->Rounds->saveProgress('m1', 'user-42', ['level' => 3]);
        $this->assertSame(['level' => 3], $fp->Rounds->progress('m1', 'user-42'));
        $fp->Rounds->saveProgress('m1', 'user-42', null);
        $this->assertTrue($fp->Rounds->leave('m1', 'user-42'));

        $this->assertSame('/api/game/v1/rounds/m1/players', $this->history[0]['request']->getUri()->getPath());
        $this->assertSame('{"player":"user-42"}', (string) $this->history[0]['request']->getBody());
        $this->assertSame('PATCH', $this->history[1]['request']->getMethod());
        $this->assertSame('{"progress":{"level":3}}', (string) $this->history[1]['request']->getBody());
        $this->assertSame('{"progress":null}', (string) $this->history[3]['request']->getBody());
        $this->assertSame('DELETE', $this->history[4]['request']->getMethod());
    }

    public function testRoundIsSentWithSignalsEntriesRankingAndBatch(): void
    {
        $fp = new FriendlyPlay($this->client(
            $this->json(201, ['id' => 1]),
            $this->json(201, ['kept' => true]),
            $this->json(200, ['items' => []])
        ));

        $fp->Signals->trigger('start', [], 'user-42', round: 'm1');
        $fp->Leaderboards->add('punkte', 12, 'user-42', round: 'm1');
        $fp->Leaderboards->ranking('punkte', round: 'm1');

        $bodies = array_map(fn($h) => (string) $h['request']->getBody(), $this->history);
        $this->assertSame('{"fields":{},"player":"user-42","round":"m1"}', $bodies[0]);
        $this->assertSame('{"value":12,"player":"user-42","round":"m1"}', $bodies[1]);
        $this->assertSame('limit=10&offset=0&round=m1', $this->history[2]['request']->getUri()->getQuery());

        $this->assertSame('m1', BatchItem::score('punkte', 12, 'user-42', round: 'm1')['round']);
        $this->assertSame('m1', BatchItem::signal('start', [], 'user-42', round: 'm1')['round']);
        $this->assertArrayNotHasKey('round', BatchItem::signal('start'));
    }
}

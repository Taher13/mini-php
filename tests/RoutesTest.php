<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Black-box HTTP tests against a running MINI instance (see docker-compose.yml).
 * Every response is also checked for PHP diagnostics, which config.php prints in "development".
 */
final class RoutesTest extends TestCase
{
    private const PHP_DIAGNOSTIC = '/(Fatal error|Parse error|Warning|Notice|Deprecated)<\/b>:|Uncaught /';

    private static ?PDO $pdo = null;

    private static function db(): PDO
    {
        if (self::$pdo === null) {
            self::$pdo = new PDO(
                getenv('DB_DSN') ?: 'mysql:host=127.0.0.1;dbname=mini;charset=utf8',
                getenv('DB_USER') ?: 'root',
                getenv('DB_PASS') ?: 'your_password',
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
            );
        }
        return self::$pdo;
    }

    /** @return array{status: int, location: ?string, body: string} */
    private function request(string $method, string $path, array $post = []): array
    {
        $location = null;
        $ch = curl_init(rtrim(getenv('APP_URL') ?: 'http://127.0.0.1', '/') . '/' . ltrim($path, '/'));
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HEADERFUNCTION => function ($ch, $header) use (&$location) {
                if (stripos($header, 'location:') === 0) {
                    $location = trim(substr($header, 9));
                }
                return strlen($header);
            },
        ]);
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
        }
        $body = curl_exec($ch);
        $this->assertNotFalse($body, "$method /$path failed: " . curl_error($ch));
        $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        $this->assertDoesNotMatchRegularExpression(self::PHP_DIAGNOSTIC, $body, "PHP diagnostic in $method /$path:\n" . strip_tags($body));
        return ['status' => $status, 'location' => $location, 'body' => $body];
    }

    private function assertRedirect(string $target, string $method, string $path, array $post = []): void
    {
        $res = $this->request($method, $path, $post);
        $this->assertSame(302, $res['status'], "$method /$path should redirect");
        $this->assertStringEndsWith('/' . $target, (string) $res['location']);
    }

    private function songCount(): int
    {
        return (int) self::db()->query('SELECT COUNT(id) FROM song')->fetchColumn();
    }

    private function insertSong(string $artist, string $track, ?string $link): int
    {
        self::db()->prepare('INSERT INTO song (artist, track, link) VALUES (?, ?, ?)')->execute([$artist, $track, $link]);
        return (int) self::db()->lastInsertId();
    }

    private function findSong(int $id): array|false
    {
        $q = self::db()->prepare('SELECT artist, track, link FROM song WHERE id = ?');
        $q->execute([$id]);
        return $q->fetch(PDO::FETCH_ASSOC);
    }

    public static function pages(): array
    {
        return [
            'home'            => ['', 'application/view/home/index.php'],
            'home/index'      => ['home/index', 'application/view/home/index.php'],
            'home/exampleone' => ['home/exampleone', 'application/view/home/example_one.php'],
            'home/exampletwo' => ['home/exampletwo', 'application/view/home/example_two.php'],
            'problem'         => ['problem', 'This is the Error-page'],
        ];
    }

    #[DataProvider('pages')]
    public function testStaticPageRenders(string $path, string $expected): void
    {
        $res = $this->request('GET', $path);
        $this->assertSame(200, $res['status']);
        $this->assertStringContainsString($expected, $res['body']);
    }

    public static function songsIndexPaths(): array
    {
        return ['songs' => ['songs'], 'songs/index' => ['songs/index']];
    }

    #[DataProvider('songsIndexPaths')]
    public function testSongsIndexListsEverySong(string $path): void
    {
        $res = $this->request('GET', $path);
        $this->assertSame(200, $res['status']);
        $this->assertSame($this->songCount(), substr_count($res['body'], 'songs/editsong/'));
    }

    public function testAjaxStatsReturnsSongCount(): void
    {
        $res = $this->request('GET', 'songs/ajaxGetStats');
        $this->assertSame(200, $res['status']);
        $this->assertSame((string) $this->songCount(), trim($res['body']));
    }

    public function testUnknownControllerRedirectsToProblem(): void
    {
        $this->assertRedirect('problem', 'GET', 'nosuchcontroller');
    }

    public function testUnknownActionRedirectsToProblem(): void
    {
        $this->assertRedirect('problem', 'GET', 'home/nosuchaction');
    }

    public function testDeleteWithoutSongIdRedirectsToSongs(): void
    {
        $before = $this->songCount();
        $this->assertRedirect('songs/index', 'GET', 'songs/deletesong');
        $this->assertSame($before, $this->songCount());
    }

    public function testEditWithoutSongIdRedirectsToSongs(): void
    {
        $this->assertRedirect('songs/index', 'GET', 'songs/editsong');
    }

    public function testAddEditUpdateDeleteSong(): void
    {
        $artist = 'phpunit-' . bin2hex(random_bytes(4));
        $this->assertRedirect('songs/index', 'POST', 'songs/addsong', [
            'submit_add_song' => '1', 'artist' => $artist, 'track' => 'Track <&>', 'link' => 'http://example.com/a',
        ]);
        $q = self::db()->prepare('SELECT id FROM song WHERE artist = ?');
        $q->execute([$artist]);
        $id = (int) $q->fetchColumn();
        $this->assertGreaterThan(0, $id, 'song was not inserted');

        $edit = $this->request('GET', "songs/editsong/$id");
        $this->assertSame(200, $edit['status']);
        $this->assertStringContainsString('value="Track &lt;&amp;&gt;"', $edit['body']);

        $this->assertRedirect('songs/index', 'POST', 'songs/updatesong', [
            'submit_update_song' => '1', 'artist' => $artist, 'track' => 'Updated', 'link' => 'http://example.com/b', 'song_id' => (string) $id,
        ]);
        $this->assertSame(['artist' => $artist, 'track' => 'Updated', 'link' => 'http://example.com/b'], $this->findSong($id));

        $this->assertRedirect('songs/index', 'GET', "songs/deletesong/$id");
        $this->assertFalse($this->findSong($id));
    }

    public function testSongWithNullLinkCanBeListedAndEdited(): void
    {
        $id = $this->insertSong('phpunit-null-link', 'No link', null);
        try {
            $this->assertSame(200, $this->request('GET', 'songs')['status']);
            $edit = $this->request('GET', "songs/editsong/$id");
            $this->assertSame(200, $edit['status']);
            $this->assertStringContainsString('name="link" value=""', $edit['body']);
        } finally {
            self::db()->prepare('DELETE FROM song WHERE id = ?')->execute([$id]);
        }
    }
}

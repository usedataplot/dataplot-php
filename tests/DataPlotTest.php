<?php

declare(strict_types=1);

namespace DataPlot\Tests;

use DataPlot\Client;
use DataPlot\DataPlot;
use DataPlot\Version;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

enum Role: string
{
    case Owner = 'owner';
}

final class DataPlotTest extends TestCase
{
    private static string $folder;

    private static string $host;

    /** @var resource */
    private static $server;

    /** @var list<string> */
    private array $logged = [];

    public static function setUpBeforeClass(): void
    {
        self::$folder = sys_get_temp_dir() . '/dataplot-' . bin2hex(random_bytes(6));
        mkdir(self::$folder);
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        self::$host = "http://{$address}";
        $null = ['file', '/dev/null', 'w'];
        self::$server = proc_open(
            [PHP_BINARY, '-S', $address, __DIR__ . '/server.php'],
            [1 => $null, 2 => $null],
            $pipes,
            null,
            ['FAKE_SERVER' => self::$folder] + getenv(),
        );
        for ($i = 0; $i < 500 && !@stream_socket_client("tcp://{$address}"); $i++) {
            usleep(10_000);
        }
    }

    public static function tearDownAfterClass(): void
    {
        proc_terminate(self::$server, 9);
        proc_close(self::$server);
        array_map(unlink(...), glob(self::$folder . '/*') ?: []);
        rmdir(self::$folder);
    }

    /** @param list<int> $answers */
    private function start(array $answers = [], mixed ...$options): Client
    {
        file_put_contents(self::$folder . '/answers', json_encode($answers));
        file_put_contents(self::$folder . '/requests', '');
        $this->logged = [];
        $options += ['logger' => function (string $line): void {
            $this->logged[] = $line;
        }];
        return new Client('dp_test', self::$host . '/', ...$options);
    }

    private static function requests(): array
    {
        $lines = file(self::$folder . '/requests', FILE_SKIP_EMPTY_LINES) ?: [];
        return array_map(static fn (string $line) => json_decode($line, true), $lines);
    }

    private static function events(): array
    {
        return array_merge(...array_column(self::requests(), 'events'));
    }

    private static function names(): array
    {
        return array_column(self::events(), 'event');
    }

    private static function sizes(): array
    {
        return array_map(count(...), array_column(self::requests(), 'events'));
    }

    public static function scenarios(): iterable
    {
        $file = file_get_contents(__DIR__ . '/protocol/fixtures/sdk.json');
        foreach (json_decode((string) $file, true)['scenarios'] as $scenario) {
            // Whether to record somebody is for your own code to know: a server has no device to ask.
            if (!in_array('optOut', array_column($scenario['calls'], 'method'), true)) {
                yield $scenario['name'] => [$scenario];
            }
        }
    }

    /** What every SDK sends. See the `$comment` in the fixture. */
    #[DataProvider('scenarios')]
    public function testConformance(array $scenario): void
    {
        $client = $this->start();
        $person = $client->person();
        foreach ($scenario['calls'] as $call) {
            $person->{$call['method']}(...$call['args']);
            // An array is a copy in PHP, so changing it afterwards has nothing to change.
        }
        $client->flush();
        self::assertSame(array_column($scenario['expect'], 'event'), self::names());
        $ids = [];
        foreach (self::events() as $index => $event) {
            $this->check($event, $scenario['expect'][$index], $ids);
            self::assertMatchesRegularExpression('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/', $event['event_id']);
            foreach (['timestamp', 'sent_at'] as $field) {
                self::assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3}Z$/', $event[$field]);
            }
            self::assertSame('dataplot-php', $event['context']['library']);
            self::assertSame(Version::NUMBER, $event['context']['library_version']);
        }
        self::assertCount(count(self::events()), array_unique(array_column(self::events(), 'event_id')));
    }

    private function check(mixed $actual, mixed $expected, array &$ids): void
    {
        if ($expected === '$absent') {
            self::assertNull($actual);
        } elseif (is_string($expected) && str_starts_with($expected, '$anonymous_id')) {
            self::assertIsString($actual);
            if (!isset($ids[$expected])) {
                self::assertNotContains($actual, $ids);
            }
            self::assertSame($ids[$expected] ??= $actual, $actual);
        } elseif (is_array($expected)) {
            foreach ($expected as $name => $value) {
                $this->check($actual[$name] ?? null, $value, $ids);
            }
        } else {
            self::assertSame($expected, $actual);
        }
    }

    public function testKeepsPeopleApart(): void
    {
        $client = $this->start(context: ['app_version' => '1.2.0']);
        $ada = $client->person('ada', ip: '203.0.113.7', userAgent: 'Firefox');
        $ada->group('acme');
        $client->person('bob')->track('b');
        $ada->track(name: 'Invoice paid!', properties: ['amount' => 49]);
        $client->flush();
        [, $second, $third] = self::events();
        self::assertSame('bob', $second['user_id']);
        self::assertArrayNotHasKey('anonymous_id', $second);
        self::assertArrayNotHasKey('group_id', $second['context']);
        self::assertSame('invoice_paid', $third['event']);
        self::assertSame(['amount' => 49], $third['properties']);
        self::assertEquals([
            'group_id' => 'acme', 'event_name' => 'Invoice paid!', 'ip' => '203.0.113.7',
            'user_agent' => 'Firefox', 'app_version' => '1.2.0', 'platform' => 'server',
            'library' => 'dataplot-php', 'library_version' => Version::NUMBER,
        ], $third['context']);
    }

    public function testBlockedPropertiesDoNotLeave(): void
    {
        $client = $this->start(blocked: ['Email']);
        $contacts = [['email' => 'b', 'role' => Role::Owner]];
        $client->person('ada')->identify('ada', ['email' => 'a', 'contacts' => $contacts]);
        $client->flush();
        self::assertSame(['contacts' => [['role' => 'owner']]], self::events()[0]['properties']);
    }

    public function testNeverThrows(): void
    {
        $client = $this->start();
        $person = $client->person('ada');
        $loop = [];
        $loop['loop'] = &$loop;
        $person->track('odd', [
            'time' => new \DateTime('2026-01-02 04:00', new \DateTimeZone('+01:00')),
            'nan' => NAN, 'bytes' => "\xFF", 'thing' => fopen('php://memory', 'r'), 'list' => [1, 'a'],
        ]);
        $person->track('empty', []);
        $person->track('loop', $loop);
        $person->track('large', ['text' => str_repeat('x', 40_000)]);
        $person->track('');
        $person->track();
        $person->identify('');
        $client->configure(flushAt: 'many', unknown: 1);
        $client->flush();
        self::assertSame(['odd', 'empty'], self::names());
        self::assertSame(
            ['time' => '2026-01-02T03:00:00.000Z', 'nan' => null, 'bytes' => "\u{FFFD}", 'list' => [1, 'a']],
            self::events()[0]['properties'],
        );
        // An empty array has to arrive as an object.
        self::assertStringContainsString('"properties":[]', (string) file_get_contents(self::$folder . '/requests'));
    }

    public function testSendsByItself(): void
    {
        $client = $this->start(flushAt: 2, flushInterval: 0.05);
        $client->person('ada')->track('a');
        self::assertCount(0, self::events());
        $client->person('ada')->track('b');
        self::assertCount(2, self::events());
        $client->configure(flushAt: 100);
        $client->person('ada')->track('c');
        usleep(60_000);
        $client->person('ada')->track('d');
        self::assertCount(4, self::events());
    }

    public static function retries(): array
    {
        return [[500], [408], [429]];
    }

    #[DataProvider('retries')]
    public function testRetriesWithTheSameId(int $status): void
    {
        $client = $this->start([$status]);
        $client->person('ada')->track('a');
        $client->flush();
        self::assertCount(2, self::events());
        self::assertSame(self::events()[0]['event_id'], self::events()[1]['event_id']);
    }

    public function testKeepsWhatCouldNotBeSentWithoutTryingAllTheTime(): void
    {
        $client = $this->start([500, 500, 500], flushAt: 1);
        $client->person('ada')->track('a');
        $client->person('ada')->track('b');
        self::assertCount(3, self::requests());
        $client->flush();
        self::assertSame(['a', 'a', 'a', 'a', 'b'], self::names());
    }

    public static function answers(): array
    {
        return [[413, [3, 2, 1]], [401, [3]], [402, [3]], [400, [3]], [302, [3]]];
    }

    #[DataProvider('answers')]
    public function testAnswers(int $status, array $sizes): void
    {
        $client = $this->start([$status]);
        for ($i = 0; $i < 3; $i++) {
            $client->person('ada')->track('a');
        }
        $client->flush();
        if ($status === 402) {
            $client->person('ada')->track('waits');
        }
        $client->flush();
        self::assertSame($sizes, self::sizes());
        if ($status === 401) {
            self::assertStringContainsString('refused', $this->logged[0]);
            $client->configure(apiKey: 'dp_new');
            $client->flush();
            self::assertSame(['Bearer dp_test', 'Bearer dp_new'], array_column(self::requests(), 'key'));
        }
    }

    public function testKeepsTheNewestInBatches(): void
    {
        $client = $this->start(maxQueueSize: 600);
        // Nothing can be sent while these are added.
        $client->configure(host: 'http://127.0.0.1:1');
        for ($i = 0; $i < 601; $i++) {
            $client->person('ada')->track("e{$i}");
        }
        $client->configure(host: self::$host);
        $client->flush();
        self::assertSame([500, 100], self::sizes());
        self::assertSame('e1', self::names()[0]);
    }

    public function testNothingAfterShutdown(): void
    {
        $client = $this->start();
        $client->person('ada')->track('a');
        $client->shutdown();
        $client->person('ada')->track('late');
        $client->flush();
        self::assertSame(['a'], self::names());
    }

    public function testTheSharedClientSendsWhenTheScriptIsDone(): void
    {
        $this->start();
        $autoload = dirname(__DIR__) . '/vendor/autoload.php';
        $host = self::$host;
        $script = "require '{$autoload}'; DataPlot\\DataPlot::initialize('dp_x', '{$host}', flushAt: 50);"
            . "DataPlot\\DataPlot::person('ada')->track('last'); throw new Exception('the app broke');";
        exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($script) . ' 2>&1', $output, $code);
        self::assertSame(255, $code);
        self::assertSame(['last'], self::names());
    }

    public function testBeforeInitialize(): void
    {
        $log = self::$folder . '/log';
        $before = ini_set('error_log', $log);
        DataPlot::person('ada')->track('a');
        ini_set('error_log', (string) $before);
        self::assertStringContainsString('call DataPlot::initialize before person', (string) file_get_contents($log));
    }
}

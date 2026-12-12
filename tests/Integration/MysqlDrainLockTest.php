<?php

declare(strict_types=1);

namespace IndianOpinion\PostEmbeddings\Tests\Integration;

use IndianOpinion\PostEmbeddings\Index\DrainLock;
use IndianOpinion\PostEmbeddings\Tests\Support\FixedClock;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

// phpcs:disable PSR1.Methods.CamelCapsMethodName.NotCamelCaps, PSR2.Methods.MethodDeclaration.Underscore

/**
 * The drain lock against a real MySQL or MariaDB, with two connections
 * standing in for two PHP processes. The racing steps are interleaved by
 * hand: a hook runs the other process's whole acquire between one process's
 * read and its write, which is the window the options API left open.
 * Runs under the same environment variables as MysqlStoreTest; skipped
 * otherwise.
 */
#[Group('mysql')]
final class MysqlDrainLockTest extends TestCase
{
    /** @var list<\mysqli> */
    private array $links = [];
    /** @var list<\wpdb> */
    private array $dbs = [];
    /** @var (callable(string): void)|null */
    private $beforeWrite = null;

    protected function setUp(): void
    {
        $socket = getenv('POST_EMBEDDINGS_TEST_DB_SOCKET') ?: null;
        $host = getenv('POST_EMBEDDINGS_TEST_DB_HOST') ?: null;
        if ($socket === null && $host === null) {
            self::markTestSkipped('No test database configured.');
        }
        require_once dirname(__DIR__) . '/stubs/MysqliWpdb.php';
        \mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        $name = getenv('POST_EMBEDDINGS_TEST_DB_NAME') ?: 'post_embeddings_test';
        for ($i = 0; $i < 2; $i++) {
            $link = new \mysqli(
                $host ?? 'localhost',
                getenv('POST_EMBEDDINGS_TEST_DB_USER') ?: 'root',
                getenv('POST_EMBEDDINGS_TEST_DB_PASSWORD') ?: '',
                '',
                (int) (getenv('POST_EMBEDDINGS_TEST_DB_PORT') ?: 3306),
                $socket
            );
            $link->query('CREATE DATABASE IF NOT EXISTS `' . $name . '`');
            $link->select_db($name);
            $link->set_charset('utf8mb4');
            $this->links[] = $link;
            $this->dbs[] = $this->hooked(new \MysqliWpdb($link));
        }
        $this->dbs[0]->query('DROP TABLE IF EXISTS pe_test_lock_options');
        $this->dbs[0]->query(
            'CREATE TABLE pe_test_lock_options (option_id bigint unsigned NOT NULL AUTO_INCREMENT, '
            . "option_name varchar(191) NOT NULL DEFAULT '', option_value longtext NOT NULL, "
            . "autoload varchar(20) NOT NULL DEFAULT 'yes', PRIMARY KEY (option_id), UNIQUE KEY option_name (option_name))"
        );
        \WpStub::reset();
    }

    protected function tearDown(): void
    {
        $this->beforeWrite = null;
        if ($this->dbs !== []) {
            $this->dbs[0]->query('DROP TABLE IF EXISTS pe_test_lock_options');
        }
        foreach ($this->links as $link) {
            $link->close();
        }
    }

    /** A wpdb that runs $this->beforeWrite once before each write statement. */
    private function hooked(\MysqliWpdb $inner): \wpdb
    {
        $test = $this;

        return new class ($inner, $test) extends \wpdb {
            public function __construct(private \MysqliWpdb $inner, private MysqlDrainLockTest $test)
            {
                $this->options = 'pe_test_lock_options';
            }

            public function _real_escape(string $s): string
            {
                return $this->inner->_real_escape($s);
            }

            public function query(string $sql): int|bool
            {
                if (preg_match('/^\s*(INSERT|UPDATE|DELETE)/i', $sql) === 1) {
                    $this->test->fireBeforeWrite($sql);
                }

                return $this->inner->query($sql);
            }

            public function get_var(string $sql): mixed
            {
                return $this->inner->get_var($sql);
            }
        };
    }

    public function fireBeforeWrite(string $sql): void
    {
        $hook = $this->beforeWrite;
        $this->beforeWrite = null;
        if ($hook !== null) {
            $hook($sql);
        }
    }

    private function seed(string $token, int $expires): void
    {
        $this->dbs[0]->query((string) $this->dbs[0]->prepare(
            "INSERT INTO pe_test_lock_options (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
            DrainLock::OPTION,
            serialize(['token' => $token, 'expires' => $expires])
        ));
    }

    /** @return array<string, mixed>|null */
    private function stored(): ?array
    {
        $raw = $this->dbs[0]->get_var((string) $this->dbs[0]->prepare(
            'SELECT option_value FROM pe_test_lock_options WHERE option_name = %s',
            DrainLock::OPTION
        ));
        $v = is_string($raw) ? unserialize($raw, ['allowed_classes' => false]) : null;

        return is_array($v) ? $v : null;
    }

    public function testAFreshLockHasExactlyOneHolderWhenTheOtherInsertsFirst(): void
    {
        $clock = new FixedClock(1767225600);
        $a = new DrainLock($clock, $this->dbs[0]);
        $b = new DrainLock($clock, $this->dbs[1]);
        $bWon = null;
        // Both processes found no lock row; B inserts just before A does.
        $this->beforeWrite = function () use ($b, &$bWon): void {
            $bWon = $b->acquire();
        };
        $aWon = $a->acquire();
        self::assertTrue($bWon);
        self::assertFalse($aWon, 'the second insert must not also win');
        self::assertSame('no', $this->dbs[0]->get_var("SELECT autoload FROM pe_test_lock_options"));
    }

    public function testAnExpiredLockIsTakenOverByExactlyOneOfTwoRacers(): void
    {
        $clock = new FixedClock(1767225600);
        $this->seed('expired-old', $clock->now() - 10);
        $a = new DrainLock($clock, $this->dbs[0]);
        $b = new DrainLock($clock, $this->dbs[1]);
        $bWon = null;
        // A's first write is its INSERT IGNORE, which finds the row. A then
        // reads the expired row; before A's UPDATE, B reads it too and takes
        // it over.
        $this->beforeWrite = function () use ($b, &$bWon): void {
            $this->beforeWrite = function () use ($b, &$bWon): void {
                $bWon = $b->acquire();
            };
        };
        $aWon = $a->acquire();
        self::assertTrue($bWon, 'B took over the expired lock');
        self::assertFalse($aWon, 'A read the same expired row but must not also win');

        $held = $this->stored();
        self::assertNotNull($held);
        self::assertNotSame('expired-old', $held['token']);
    }

    public function testALiveLockIsRefusedAndRefreshAndReleaseOnlyTouchTheHoldersRow(): void
    {
        $clock = new FixedClock(1767225600);
        $a = new DrainLock($clock, $this->dbs[0]);
        $b = new DrainLock($clock, $this->dbs[1]);
        self::assertTrue($a->acquire());
        self::assertFalse($b->acquire(), 'a live lock is not taken');
        self::assertTrue($a->refresh(), 'same second: value unchanged, still ours');
        $clock->advance(30);
        self::assertTrue($a->refresh());
        self::assertSame($clock->now() + DrainLock::TTL, $this->stored()['expires'] ?? null);

        $clock->advance(DrainLock::TTL + 1);
        self::assertTrue($b->acquire(), 'expired, so B takes it over');
        self::assertFalse($a->refresh(), 'A lost it and is told so');
        $a->release();
        self::assertNotNull($this->stored(), "A's release leaves B's lock alone");
        $b->release();
        self::assertNull($this->stored());
        self::assertTrue($a->acquire(), 'free again');
    }
}

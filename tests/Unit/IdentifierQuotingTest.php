<?php

declare(strict_types=1);

namespace IndianOpinion\PostEmbeddings\Tests\Unit;

use IndianOpinion\PostEmbeddings\Store\IndexRow;
use IndianOpinion\PostEmbeddings\Store\Schema;
use IndianOpinion\PostEmbeddings\Store\WpdbIndexStore;
use IndianOpinion\PostEmbeddings\Tests\Support\TestCase;
use IndianOpinion\PostEmbeddings\Vector\VectorMath;

/**
 * Issue #7: `vector` is a reserved word from MariaDB 11.7, so every SQL
 * statement the plugin sends must quote it. The real-server proof is in
 * tests/Integration; this test pins it without a database.
 */
final class IdentifierQuotingTest extends TestCase
{
    /** Column names that are reserved words on a supported server. */
    private const RESERVED = ['vector'];

    public function testCreateTableQuotesEveryColumnName(): void
    {
        $sql = (new Schema(new \wpdb()))->createSql();
        foreach (array_keys(Schema::COLUMNS) as $column) {
            self::assertMatchesRegularExpression('/^  `' . $column . '` /m', $sql, $column . ' is not quoted');
        }
        self::assertSame([], self::bareReserved($sql));
    }

    public function testEveryStoreStatementQuotesReservedColumnNames(): void
    {
        $db = new \wpdb();
        $store = new WpdbIndexStore($db);
        $store->ready();
        $store->get(1, 'k:m:4');
        $store->getMany([1, 2], 'k:m:4');
        $store->save(new IndexRow(1, 'k:m:4', IndexRow::OK, str_repeat('a', 64), 4, VectorMath::pack([0.5, 0.5, 0.5, 0.5]), 3, 0, null, null, 1, 2));
        $store->save(new IndexRow(2, 'k:m:4', IndexRow::PENDING, '', 0, null, null, 0, null, null, null, 2));
        $store->duePending('k:m:4', 1767225600, 10);
        $store->page('k:m:4', 0, 10);
        $store->page('k:m:4', 0, 10, IndexRow::OK);
        $store->counts();
        $store->retryErrors('k:m:4');
        $store->deletePost(1);
        $store->pruneModel('k:m:4');

        self::assertGreaterThanOrEqual(12, count($db->queries));
        foreach ($db->queries as $sql) {
            self::assertSame([], self::bareReserved($sql), 'Unquoted reserved word in: ' . $sql);
        }
    }

    /**
     * Reserved column names left in a statement once string literals and
     * backtick-quoted identifiers are removed.
     *
     * @return list<string>
     */
    private static function bareReserved(string $sql): array
    {
        $code = (string) preg_replace(["/'(?:[^'\\\\]|\\\\.)*'/s", '/`(?:[^`]|``)*`/'], ' ', $sql);
        $found = [];
        foreach (self::RESERVED as $word) {
            if (preg_match('/(?<![\w$])' . $word . '(?![\w$])/i', $code) === 1) {
                $found[] = $word;
            }
        }

        return $found;
    }
}

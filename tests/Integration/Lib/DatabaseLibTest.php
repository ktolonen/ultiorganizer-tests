<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use UltiorganizerHarness\Support\LegacyApp;

final class DatabaseLibTest extends TestCase
{
    // Fixture: location 400 ('Harness Field Complex'), player 800 ('Ari Ace', team=300).
    // Tests exercise DB utility functions in lib/database.php directly.

    private ?int $insertedUrlId = null;

    private static function flushQueryCaches(): void
    {
        foreach (['db_query_value', 'db_query_array', 'db_query_row', 'db_query_rowcount'] as $ns) {
            if (function_exists('CacheForgetPersistent')) {
                CacheForgetPersistent($ns);
            }
            if (function_exists('CacheForgetNamespace')) {
                CacheForgetNamespace($ns);
            }
        }
    }

    protected function setUp(): void
    {
        LegacyApp::resetRequestState();
        // database_with_common loads database.php + common.functions.php (needed for DBSetRow).
        LegacyApp::loadLibFilesUsingProfile([], 'database_with_common');
        // Load extra libs to enable the caching path in DBQueryCacheable.
        LegacyApp::requireTopLevelLib('configuration.functions.php');
        LegacyApp::requireTopLevelLib('persistent-cache.functions.php');

        if (!isset($_SESSION)) {
            $_SESSION = [];
        }
        $_SESSION['uid'] = 'testuser';
        $_SESSION['userproperties']['userrole']['superadmin'] = true;
        $_SESSION['userproperties']['locale'] = 'en_US';

        global $serverConf;
        if (!isset($serverConf)) {
            $serverConf = [];
        }
        $serverConf['PersistentCacheEnabled'] = 'false';
    }

    protected function tearDown(): void
    {
        // A failing transaction test must not leave its depth behind for the next one.
        if (function_exists('DBTransactionRollbackAll')) {
            DBTransactionRollbackAll();
        }
        if ($this->insertedUrlId !== null) {
            DBQuery(sprintf("DELETE FROM uo_urls WHERE url_id=%d", $this->insertedUrlId));
            $this->insertedUrlId = null;
        }
        // The admission tests below leave probe rows and warm cache entries behind
        // even when an assertion fails part-way, so clear both unconditionally.
        DBQuery("DELETE FROM uo_urls WHERE owner LIKE 'cprobe_%'");
        global $serverConf;
        $serverConf['PersistentCacheEnabled'] = 'false';
        unset($serverConf['PersistentCacheTtlSeconds']);
        self::flushQueryCaches();
        unset($_SESSION['userproperties'], $_SESSION['uid']);
        // DisablePersistentCacheForRequest() sets a $GLOBALS flag for the rest of
        // the (whole PHPUnit) process; unset it so it doesn't leak into other tests.
        unset($GLOBALS['uo_persistent_cache_bypass']);
        LegacyApp::closeDatabaseConnection();
    }

    // --- DBQueryTo* empty-result cache admission ---
    //
    // DBQueryToValue/Array/Row pass CacheRememberFor a $shouldStore callback so an
    // empty result is never persisted; without it, a read that finds nothing keeps
    // serving nothing for the whole TTL after the row it looks for is inserted.
    // PersistentCacheFunctionsLibTest covers the callback mechanism by calling
    // CacheRememberFor directly, which cannot notice a wrapper that stops passing
    // one -- these tests go through the wrappers against a real database instead.
    //
    // DBQueryRowCount is deliberately absent: it passes no admission callback,
    // because 0 is a legitimate count rather than a missing result.

    /**
     * Turn the query cache on for one test. DBQueryCacheable() also requires a GET
     * request and an unset bypass flag, and the namespaces are flushed so an entry
     * cached by an earlier test cannot stand in for the read under test.
     */
    private function enableQueryCache(): void
    {
        global $serverConf;
        $serverConf['PersistentCacheEnabled'] = 'true';
        // GetPersistentCacheTtlSeconds() defaults to 5s, close enough to a slow
        // test's runtime to make the stale-read anchor flaky. Pin it well above.
        $serverConf['PersistentCacheTtlSeconds'] = 300;
        $_SERVER['REQUEST_METHOD'] = 'GET';
        unset($GLOBALS['uo_persistent_cache_bypass']);
        self::flushQueryCaches();
    }

    private function insertCacheProbe(string $owner, string $name): void
    {
        DBQuery(sprintf(
            "INSERT INTO uo_urls (owner, owner_id, type, url, name) VALUES ('%s', 800, 'website', 'https://example.com', '%s')",
            DBEscapeString($owner),
            DBEscapeString($name),
        ));
    }

    public function testDBQueryToValueReResolvesAnEmptyResultButCachesAFoundOne(): void
    {
        $this->enableQueryCache();
        $query = "SELECT name FROM uo_urls WHERE owner='cprobe_value'";

        $this->assertNull(DBQueryToValue($query));

        $this->insertCacheProbe('cprobe_value', 'probe-one');

        // Same query, no flush: the empty read must not have been stored.
        $this->assertSame('probe-one', DBQueryToValue($query));

        // Anchor: caching really is active here, so the line above is the admission
        // callback at work and not the cache being switched off. The query now has
        // a stored non-empty entry, which keeps being served after the row changes.
        DBQuery("UPDATE uo_urls SET name='probe-two' WHERE owner='cprobe_value'");
        $this->assertSame('probe-one', DBQueryToValue($query));
        // ...and the row really did change, so the stale read above is the cache
        // rather than an UPDATE that silently failed.
        $this->assertSame('probe-two', DBQueryToValueUncached($query));
    }

    public function testDBQueryToArrayReResolvesAnEmptyResultButCachesAFoundOne(): void
    {
        $this->enableQueryCache();
        $query = "SELECT name FROM uo_urls WHERE owner='cprobe_array'";

        $this->assertSame([], DBQueryToArray($query));

        $this->insertCacheProbe('cprobe_array', 'probe-one');

        $this->assertSame([['name' => 'probe-one']], DBQueryToArray($query));

        DBQuery("UPDATE uo_urls SET name='probe-two' WHERE owner='cprobe_array'");
        $this->assertSame([['name' => 'probe-one']], DBQueryToArray($query));
        $this->assertSame([['name' => 'probe-two']], DBQueryToArrayUncached($query));
    }

    public function testDBQueryToRowReResolvesAnEmptyResultButCachesAFoundOne(): void
    {
        $this->enableQueryCache();
        $query = "SELECT name FROM uo_urls WHERE owner='cprobe_row'";

        $this->assertNull(DBQueryToRow($query));

        $this->insertCacheProbe('cprobe_row', 'probe-one');

        $this->assertSame(['name' => 'probe-one'], DBQueryToRow($query));

        DBQuery("UPDATE uo_urls SET name='probe-two' WHERE owner='cprobe_row'");
        $this->assertSame(['name' => 'probe-one'], DBQueryToRow($query));
        $this->assertSame(['name' => 'probe-two'], DBQueryToRowUncached($query));
    }

    // --- DBEscapeString ---

    public function testDBEscapeStringReturnsUnchangedSafeString(): void
    {
        $this->assertSame('hello', DBEscapeString('hello'));
    }

    public function testDBEscapeStringEscapesSingleQuote(): void
    {
        $escaped = DBEscapeString("it's");
        $this->assertStringContainsString("\'", $escaped);
    }

    public function testDBEscapeStringHandlesNull(): void
    {
        $this->assertSame('', DBEscapeString(null));
    }

    public function testDBEscapeStringHandlesInteger(): void
    {
        $this->assertSame('42', DBEscapeString(42));
    }

    // --- DBUserErrorMessage / DBError ---

    public function testDBUserErrorMessageReturnsString(): void
    {
        // Fixed constant message, not derived from any error state.
        $this->assertSame(
            'Service is temporarily unavailable. Please try again shortly. If the problem persists, please contact the event organizer.',
            DBUserErrorMessage(),
        );
    }

    public function testDBErrorReturnsEmptyStringWhenNoError(): void
    {
        DBQuery('SELECT 1');
        $this->assertSame('', DBError());
    }

    // --- DBShouldThrowExceptions / DBSetExceptionMode ---

    public function testDBShouldThrowExceptionsReturnsBool(): void
    {
        // Reads $GLOBALS['db_throw_exceptions'], unset by default (false) before any test
        // in this class calls DBSetExceptionMode().
        $this->assertFalse(DBShouldThrowExceptions());
    }

    public function testDBSetExceptionModeTogglesState(): void
    {
        $original = DBShouldThrowExceptions();
        DBSetExceptionMode(!$original);
        $this->assertSame(!$original, DBShouldThrowExceptions());
        DBSetExceptionMode($original);
        $this->assertSame($original, DBShouldThrowExceptions());
    }

    // --- DBQueryCacheable ---

    public function testDBQueryCacheableReturnsFalseWhenCacheDisabled(): void
    {
        $this->assertFalse(DBQueryCacheable('SELECT 1'));
    }

    // --- DBQuery ---

    public function testDBQueryReturnsResultForSelect(): void
    {
        $result = DBQuery('SELECT 1 AS val');
        $this->assertNotFalse($result);
    }

    // --- DBExecute ---

    public function testDBExecuteReturnsResultForSelect(): void
    {
        $result = DBExecute('SELECT 1 AS val');
        $this->assertNotFalse($result);
    }

    // --- DBReplaySqlLines ---

    public function testDBReplaySqlLinesSkipsCommentsAndEmptyLines(): void
    {
        DBReplaySqlLines(['-- comment', '', 'SELECT 1;']);
        $this->assertTrue(true);
    }

    // --- DBQueryToValue / DBQueryToValueUncached ---

    public function testDBQueryToValueReturnsSingleValue(): void
    {
        $val = DBQueryToValue("SELECT 42 AS n");
        $this->assertSame('42', $val);
    }

    public function testDBQueryToValueReturnsNullForNoRows(): void
    {
        $val = DBQueryToValue("SELECT firstname FROM uo_player WHERE player_id=999999");
        $this->assertNull($val);
    }

    public function testDBQueryToValueUncachedReturnsSingleValue(): void
    {
        $val = DBQueryToValueUncached("SELECT 'hello' AS s");
        $this->assertSame('hello', $val);
    }

    // --- DBQueryToArray / DBQueryToArrayUncached ---

    public function testDBQueryToArrayReturnsArray(): void
    {
        $result = DBQueryToArray("SELECT player_id FROM uo_player WHERE player_id=800");
        $this->assertIsArray($result);
        $this->assertCount(1, $result);
        $this->assertSame('800', $result[0]['player_id']);
    }

    public function testDBQueryToArrayWithDocastingConvertsIntegers(): void
    {
        $result = DBQueryToArray("SELECT player_id FROM uo_player WHERE player_id=800", true);
        $this->assertIsArray($result);
        $this->assertSame(800, $result[0]['player_id']);
    }

    public function testDBQueryToArrayReturnsEmptyForNoRows(): void
    {
        $result = DBQueryToArray("SELECT player_id FROM uo_player WHERE player_id=999999");
        $this->assertIsArray($result);
        $this->assertEmpty($result);
    }

    public function testDBQueryToArrayUncachedReturnsArray(): void
    {
        $result = DBQueryToArrayUncached("SELECT player_id FROM uo_player WHERE player_id=800");
        $this->assertIsArray($result);
        $this->assertNotEmpty($result);
    }

    // --- DBQueryToRow / DBQueryToRowUncached ---

    public function testDBQueryToRowReturnsSingleRow(): void
    {
        $row = DBQueryToRow("SELECT firstname, lastname FROM uo_player WHERE player_id=800");
        $this->assertIsArray($row);
        $this->assertSame('Ari', $row['firstname']);
        $this->assertSame('Ace', $row['lastname']);
    }

    public function testDBQueryToRowReturnsNullForNoRows(): void
    {
        $row = DBQueryToRow("SELECT firstname FROM uo_player WHERE player_id=999999");
        $this->assertNull($row);
    }

    public function testDBQueryToRowWithDocastingConvertsTypes(): void
    {
        $row = DBQueryToRow("SELECT player_id FROM uo_player WHERE player_id=800", true);
        $this->assertIsArray($row);
        $this->assertSame(800, $row['player_id']);
    }

    public function testDBQueryToRowUncachedReturnsSingleRow(): void
    {
        $row = DBQueryToRowUncached("SELECT firstname FROM uo_player WHERE player_id=800");
        $this->assertIsArray($row);
        $this->assertSame('Ari', $row['firstname']);
    }

    // --- DBQueryRowCount / DBQueryRowCountUncached ---

    public function testDBQueryRowCountReturnsCountForFixturePlayers(): void
    {
        $count = (int) DBQueryRowCount("SELECT 1 FROM uo_player WHERE player_id=800");
        $this->assertSame(1, $count);
    }

    public function testDBQueryRowCountReturnsZeroForNoMatch(): void
    {
        $count = (int) DBQueryRowCount("SELECT 1 FROM uo_player WHERE player_id=999999");
        $this->assertSame(0, $count);
    }

    public function testDBQueryRowCountUncachedReturnsCount(): void
    {
        $count = (int) DBQueryRowCountUncached("SELECT 1 FROM uo_player WHERE player_id=800");
        $this->assertSame(1, $count);
    }

    // --- DBQueryInsert ---

    public function testDBQueryInsertReturnsNewId(): void
    {
        $id = (int) DBQueryInsert(
            "INSERT INTO uo_urls (owner, owner_id, type, url, name) VALUES ('player', 800, 'website', 'https://example.com', 'DbLibTest')"
        );
        $this->assertGreaterThan(0, $id);
        $this->insertedUrlId = $id;
    }

    // --- DBResourceToArray ---

    public function testDBResourceToArrayReturnsArray(): void
    {
        $result = DBQuery("SELECT player_id FROM uo_player WHERE player_id=800");
        $rows = DBResourceToArray($result);
        $this->assertIsArray($rows);
        $this->assertCount(1, $rows);
        $this->assertSame('800', $rows[0]['player_id']);
    }

    // --- DBFetchAssoc ---

    public function testDBFetchAssocReturnsSingleRow(): void
    {
        $result = DBQuery("SELECT firstname, lastname FROM uo_player WHERE player_id=800");
        $row = DBFetchAssoc($result);
        $this->assertIsArray($row);
        $this->assertSame('Ari', $row['firstname']);
    }

    public function testDBFetchAssocWithDocastingReturnsTypedRow(): void
    {
        $result = DBQuery("SELECT player_id FROM uo_player WHERE player_id=800");
        $row = DBFetchAssoc($result, true);
        $this->assertIsArray($row);
        $this->assertSame(800, $row['player_id']);
    }

    // --- DBFetchAllAssoc ---

    public function testDBFetchAllAssocReturnsAllRows(): void
    {
        $result = DBQuery("SELECT player_id FROM uo_player WHERE player_id IN(800, 801) ORDER BY player_id");
        $rows = DBFetchAllAssoc($result);
        $this->assertIsArray($rows);
        $this->assertGreaterThanOrEqual(1, count($rows));
    }

    // --- DBCastArray ---

    public function testDBCastArrayConvertsIntColumn(): void
    {
        $result = DBQuery("SELECT player_id FROM uo_player WHERE player_id=800");
        $row = mysqli_fetch_assoc($result);
        $casted = DBCastArray($result, $row);
        $this->assertSame(800, $casted['player_id']);
    }

    public function testDBCastArrayPreservesNull(): void
    {
        $result = DBQuery("SELECT profile_id FROM uo_player WHERE player_id=800");
        $row = mysqli_fetch_assoc($result);
        $casted = DBCastArray($result, $row);
        $this->assertNull($casted['profile_id']);
    }

    // --- DBSetRow ---

    public function testDBSetRowUpdatesAndRestoresLocationName(): void
    {
        $original = DBQueryToValue("SELECT name FROM uo_location WHERE id=400");
        DBSetRow('uo_location', ['name' => 'Updated Name'], 'id=400');
        $updated = DBQueryToValue("SELECT name FROM uo_location WHERE id=400");
        $this->assertSame('Updated Name', $updated);
        DBSetRow('uo_location', ['name' => $original], 'id=400');
    }

    // --- Prepared statements ---

    public function testDBPrepareExecuteAndFetchRow(): void
    {
        $stmt = DBPrepare("SELECT firstname FROM uo_player WHERE player_id=?");
        $this->assertNotFalse($stmt);
        $id = 800;
        DBStmtBindParam($stmt, 'i', $id);
        DBStmtExecute($stmt);
        $result = DBStmtGetResult($stmt);
        $row = mysqli_fetch_assoc($result);
        $this->assertSame('Ari', $row['firstname']);
        $this->assertSame('', DBStmtError($stmt));
        DBStmtClose($stmt);
    }

    // --- getDBVersion ---

    public function testGetDBVersionReturnsPositiveInteger(): void
    {
        $version = getDBVersion();
        $this->assertIsInt($version);
        $this->assertGreaterThan(0, $version);
    }

    // --- DB info functions ---

    public function testDBStatReturnsString(): void
    {
        // Counters (uptime, questions, etc.) change every run — assert the mysqli_stat format
        // instead of an exact value.
        $stat = DBStat();
        $this->assertStringStartsWith('Uptime: ', $stat);
        $this->assertStringContainsString('Threads: ', $stat);
        $this->assertStringContainsString('Questions: ', $stat);
    }

    public function testDBClientInfoReturnsString(): void
    {
        // mysqlnd version string; assert the driver name rather than the exact PHP patch version.
        $this->assertStringStartsWith('mysqlnd ', DBClientInfo());
    }

    public function testDBHostInfoReturnsString(): void
    {
        // Harness always connects to the docker-compose 'mariadb' service over TCP.
        $this->assertSame('mariadb via TCP/IP', DBHostInfo());
    }

    public function testDBServerInfoReturnsString(): void
    {
        // MariaDB 12.3.x per docker-compose.yml's pinned image tag; assert the major.minor
        // series and vendor rather than the exact patch/build suffix.
        $this->assertMatchesRegularExpression('/^12\.3\.\d+-MariaDB/', DBServerInfo());
    }

    // --- DBProtocolInfo ---

    public function testDBProtocolInfoReturnsInteger(): void
    {
        // The MySQL wire protocol version has been a stable constant (10) since MySQL 4.1.
        $this->assertSame(10, DBProtocolInfo());
    }

    // --- DBNumRows ---

    public function testDBNumRowsWithArrayReturnsCount(): void
    {
        $this->assertSame(2, DBNumRows(['a', 'b']));
    }

    public function testDBNumRowsWithEmptyArrayReturnsZero(): void
    {
        $this->assertSame(0, DBNumRows([]));
    }

    public function testDBNumRowsWithMysqliResultReturnsCount(): void
    {
        $result = DBQuery("SELECT player_id FROM uo_player WHERE player_id=800");
        $this->assertSame(1, DBNumRows($result));
    }

    // --- DBFieldName ---

    public function testDBFieldNameReturnsColumnName(): void
    {
        $result = DBQuery("SELECT firstname FROM uo_player WHERE player_id=800");
        $this->assertSame('firstname', DBFieldName($result, 0));
    }

    // --- DBQueryToValueUncached with docasting ---

    public function testDBQueryToValueUncachedWithDocastingReturnsInt(): void
    {
        $val = DBQueryToValueUncached("SELECT player_id FROM uo_player WHERE player_id=800", true);
        $this->assertSame(800, $val);
    }

    // --- DBResourceToArray with array input ---

    public function testDBResourceToArrayWithEmptyArrayReturnsEmpty(): void
    {
        $this->assertSame([], DBResourceToArray([]));
    }

    public function testDBResourceToArrayWithArrayOfRowsReturnsRows(): void
    {
        $input = [['firstname' => 'Ari'], ['firstname' => 'Ace']];
        $result = DBResourceToArray($input);
        $this->assertSame($input, $result);
    }

    public function testDBResourceToArrayWithDocastingOnResult(): void
    {
        $result = DBQuery("SELECT player_id FROM uo_player WHERE player_id=800");
        $rows = DBResourceToArray($result, true);
        $this->assertSame(800, $rows[0]['player_id']);
    }

    // --- DBFetchAssoc with array input ---

    public function testDBFetchAssocWithArrayOfRowsReturnsFirstRow(): void
    {
        $rows = [['firstname' => 'Ari'], ['firstname' => 'Ace']];
        $row = DBFetchAssoc($rows);
        $this->assertSame(['firstname' => 'Ari'], $row);
    }

    public function testDBFetchAssocWithEmptyArrayReturnsNull(): void
    {
        $empty = [];
        $this->assertNull(DBFetchAssoc($empty));
    }

    public function testDBFetchAssocWithSingleArrayRowReturnsThatRow(): void
    {
        // When the array itself is a single row (not array of arrays), return it.
        $singleRow = ['firstname' => 'Ari'];
        $row = DBFetchAssoc($singleRow);
        $this->assertSame(['firstname' => 'Ari'], $row);
    }

    // --- DBFetchAllAssoc with array and docasting ---

    public function testDBFetchAllAssocWithArrayOfRowsReturnsAll(): void
    {
        $input = [['firstname' => 'Ari'], ['firstname' => 'Ace']];
        $this->assertSame($input, DBFetchAllAssoc($input));
    }

    public function testDBFetchAllAssocWithEmptyArrayReturnsEmpty(): void
    {
        $this->assertSame([], DBFetchAllAssoc([]));
    }

    public function testDBFetchAllAssocWithDocastingConvertsTypes(): void
    {
        $result = DBQuery("SELECT player_id FROM uo_player WHERE player_id=800");
        $rows = DBFetchAllAssoc($result, true);
        $this->assertSame(800, $rows[0]['player_id']);
    }

    // --- DBCastArray with real (float) column ---

    public function testDBCastArrayConvertsRealColumn(): void
    {
        $result = DBQuery("SELECT lat FROM uo_location WHERE id=400");
        $row = mysqli_fetch_assoc($result);
        $casted = DBCastArray($result, $row);
        // Fixture location 400 has lat=60.1699; the cast must yield that float, not just any float.
        $this->assertIsFloat($casted['lat']);
        $this->assertEqualsWithDelta(60.1699, $casted['lat'], 0.00001);
    }

    // --- Caching path (DBQueryCacheable returns true) ---

    public function testDBQueryToValueWithCachingEnabledReturnsSameValue(): void
    {
        global $serverConf;
        $serverConf['PersistentCacheEnabled'] = 'true';
        $val = DBQueryToValue("SELECT firstname FROM uo_player WHERE player_id=800");
        $serverConf['PersistentCacheEnabled'] = 'false';
        $this->assertSame('Ari', $val);
    }

    public function testDBQueryRowCountWithCachingEnabledReturnsCount(): void
    {
        global $serverConf;
        $serverConf['PersistentCacheEnabled'] = 'true';
        $count = (int) DBQueryRowCount("SELECT 1 FROM uo_player WHERE player_id=800");
        $serverConf['PersistentCacheEnabled'] = 'false';
        $this->assertSame(1, $count);
    }

    public function testDBQueryToArrayWithCachingEnabledReturnsArray(): void
    {
        global $serverConf;
        $serverConf['PersistentCacheEnabled'] = 'true';
        $result = DBQueryToArray("SELECT player_id FROM uo_player WHERE player_id=800");
        $serverConf['PersistentCacheEnabled'] = 'false';
        $this->assertCount(1, $result);
    }

    public function testDBQueryToRowWithCachingEnabledReturnsRow(): void
    {
        global $serverConf;
        $serverConf['PersistentCacheEnabled'] = 'true';
        $row = DBQueryToRow("SELECT firstname FROM uo_player WHERE player_id=800");
        $serverConf['PersistentCacheEnabled'] = 'false';
        $this->assertSame('Ari', $row['firstname']);
    }

    public function testDBQueryCacheableReturnsFalseForNonGetMethod(): void
    {
        global $serverConf;
        $serverConf['PersistentCacheEnabled'] = 'true';
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $result = DBQueryCacheable('SELECT 1');
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $serverConf['PersistentCacheEnabled'] = 'false';
        $this->assertFalse($result);
    }

    public function testDBQueryCacheableReturnsFalseWhenBypassed(): void
    {
        global $serverConf;
        $serverConf['PersistentCacheEnabled'] = 'true';
        $_SERVER['REQUEST_METHOD'] = 'GET';

        // Prove the query would be cacheable but for the bypass, so the
        // assertion below shows discrimination rather than a hardwired false.
        $this->assertTrue(DBQueryCacheable('SELECT 1'));

        DisablePersistentCacheForRequest();
        $result = DBQueryCacheable('SELECT 1');

        $serverConf['PersistentCacheEnabled'] = 'false';
        $this->assertFalse($result);
    }

    public function testDBQueryCacheableReturnsFalseForNonSelectQuery(): void
    {
        global $serverConf;
        $serverConf['PersistentCacheEnabled'] = 'true';
        $result = DBQueryCacheable('UPDATE foo SET bar=1');
        $serverConf['PersistentCacheEnabled'] = 'false';
        $this->assertFalse($result);
    }

    public function testDBSetRowUpdatesIntegerField(): void
    {
        $original = (int) DBQueryToValue("SELECT fields FROM uo_location WHERE id=400");
        DBSetRow('uo_location', ['fields' => 3], 'id=400');
        $updated = (int) DBQueryToValue("SELECT fields FROM uo_location WHERE id=400");
        $this->assertSame(3, $updated);
        DBSetRow('uo_location', ['fields' => $original], 'id=400');
    }

    // --- DBEscapeString edge case ---

    public function testDBEscapeStringHandlesInvalidUtf8(): void
    {
        // "\xc0\x80" is an overlong encoding — invalid UTF-8. mb_check_encoding fails
        // so DBEscapeString calls convertToUtf8() before escaping.
        // convertToUtf8() falls back to treating the input as ISO-8859-1: 0xC0 -> U+00C0 (À),
        // 0x80 -> U+0080 (control), re-encoded as UTF-8 bytes C3 80 C2 80. Neither byte needs
        // escaping, so DBEscapeString leaves the converted string unchanged.
        $result = DBEscapeString("\xc0\x80");
        $this->assertSame("\xc3\x80\xc2\x80", $result);
    }

    // --- GetServerName ---

    public function testGetServerNameReturnsServerNameWhenSet(): void
    {
        // bootstrapEnvironment sets $_SERVER['SERVER_NAME'] = '127.0.0.1'
        $name = GetServerName();
        $this->assertIsString($name);
        $this->assertNotSame('', $name);
    }

    public function testGetServerNameFallsBackToHttpHost(): void
    {
        $original = $_SERVER['SERVER_NAME'] ?? null;
        unset($_SERVER['SERVER_NAME']);
        $originalHost = $_SERVER['HTTP_HOST'] ?? null;
        $_SERVER['HTTP_HOST'] = 'fallback.host';
        try {
            $name = GetServerName();
            $this->assertSame('fallback.host', $name);
        } finally {
            if ($original !== null) {
                $_SERVER['SERVER_NAME'] = $original;
            }
            if ($originalHost !== null) {
                $_SERVER['HTTP_HOST'] = $originalHost;
            } else {
                unset($_SERVER['HTTP_HOST']);
            }
        }
    }

    // --- DBAbort ---

    public function testDBAbortThrowsWhenExceptionModeEnabled(): void
    {
        DBSetExceptionMode(true);
        try {
            $this->expectException(DBOperationException::class);
            DBAbort('test context', 'SELECT 1', 'test error');
        } finally {
            DBSetExceptionMode(false);
        }
    }

    // --- CheckDB ---

    private function upgradeLogCount(int $version): int
    {
        return (int) DBQueryToValueUncached(
            "SELECT COUNT(*) FROM uo_event_log WHERE category='database' AND type='change' AND id1='$version'"
        );
    }

    public function testUpgrade108BackfillsOnlyArchivedScoringPairsOnce(): void
    {
        LegacyApp::requireTopLevelLib('privacy.functions.php');
        try {
            DBQuery("INSERT INTO uo_player_profile (profile_id, firstname, lastname)
                VALUES (910, 'Ari', 'Ace'), (911, 'Bea', 'Blade')");
            DBQuery("UPDATE uo_player SET profile_id=player_id+110 WHERE player_id IN (800,801)");
            DBQuery("INSERT INTO uo_player_stats (player_id, profile_id, team, season, series, games)
                VALUES (800, 910, 300, 'HRN2026', 100, 1), (801, 911, 300, 'HRN2026', 100, 1)");
            $sql = "SELECT assist, scorer, connections, last_game FROM uo_scoring_pair_stats ORDER BY assist, scorer";
            $this->assertSame([], DBQueryToArrayUncached($sql));
            // Goal 3 is a Callahan. Neither visitor has archived statistics.
            $expected = [['assist' => '801', 'scorer' => '800', 'connections' => '1', 'last_game' => '700']];
            upgrade108();
            $this->assertSame($expected, DBQueryToArrayUncached($sql));

            DBQuery("INSERT INTO uo_goal (game, num, assist, scorer, ishomegoal, iscallahan)
                VALUES (700, 99, 801, 800, 1, 0)");
            $this->assertSame('2', TeamScoringPairs(300)[0]['total']);
            upgrade108();
            $this->assertSame($expected, DBQueryToArrayUncached($sql));
            foreach ([800, 801] as $player) {
                $rows = PrivacyCollectPlayerReportData($player)['scoring_pair_rows'];
                $this->assertCount(1, $rows);
                $this->assertEquals([801, 800, 1], [$rows[0]['assist'], $rows[0]['scorer'], $rows[0]['connections']]);
            }
        } finally {
            DBQuery("DELETE FROM uo_goal WHERE game=700 AND num=99");
            DBQuery("DELETE FROM uo_player_stats WHERE player_id IN (800,801)");
            DBQuery("UPDATE uo_player SET profile_id=NULL WHERE player_id IN (800,801)");
            DBQuery("DELETE FROM uo_player_profile WHERE profile_id IN (910,911)");
        }
    }

    public function testCheckDBRunsNoUpgradeOnUpToDateSchema(): void
    {
        $versions = DBQueryToValueUncached("SELECT COUNT(*) FROM uo_database");
        $logged = $this->upgradeLogCount(DB_VERSION);

        CheckDB();

        $this->assertSame($versions, DBQueryToValueUncached("SELECT COUNT(*) FROM uo_database"));
        $this->assertSame($logged, $this->upgradeLogCount(DB_VERSION), 'no upgrade is started when every version is recorded');
    }

    public function testCheckDBReRunsAndRecordsAMissingUpgradeOnce(): void
    {
        // The current step (sql/upgrade_db.php, loaded by database.php) is written to be re-runnable on
        // an already-upgraded schema, so dropping its record makes CheckDB run it for real.
        $version = DB_VERSION;
        DBQuery("DELETE FROM uo_event_log WHERE category='database' AND type='change' AND id1='$version'");
        DBQuery("DELETE FROM uo_database WHERE version=$version");
        try {
            $this->assertSame($version - 1, getDBVersion(), 'precondition: the newest upgrade is missing');

            CheckDB();

            $this->assertSame($version, getDBVersion());
            $this->assertEquals(1, DBQueryToValueUncached("SELECT COUNT(*) FROM uo_database WHERE version=$version"));
            $this->assertSame(2, $this->upgradeLogCount($version), 'the start and the finish of the upgrade are logged');

            // Contrast: with the version recorded a second run does nothing.
            CheckDB();
            $this->assertSame(2, $this->upgradeLogCount($version));
            $this->assertEquals(1, DBQueryToValueUncached("SELECT COUNT(*) FROM uo_database WHERE version=$version"));
        } finally {
            DBQuery("INSERT INTO uo_database (version, updated) SELECT $version, NOW() FROM DUAL
                     WHERE NOT EXISTS (SELECT 1 FROM uo_database WHERE version=$version)");
            DBQuery("DELETE FROM uo_event_log WHERE category='database' AND type='change' AND id1='$version'");
        }
    }

    public function testGetDBVersionIsZeroWhenTheVersionTableCannotBeQueried(): void
    {
        $this->assertSame(DB_VERSION, getDBVersion(), 'precondition: the table normally answers');
        DBQuery("RENAME TABLE uo_database TO uo_database_hidden");
        mysqli_report(MYSQLI_REPORT_OFF);
        try {
            $this->assertSame(0, getDBVersion());
        } finally {
            mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
            DBQuery("RENAME TABLE uo_database_hidden TO uo_database");
        }
        $this->assertSame(DB_VERSION, getDBVersion());
    }

    // --- Schema 104 and transaction helpers ---

    private function requireVersion104(): void
    {
        if (!defined('DB_VERSION') || constant('DB_VERSION') < 104) {
            $this->markTestSkipped('The SUT is older than DB version 104.');
        }
    }

    private function hasApiHistoryColumn(): bool
    {
        return (int) DBQueryToValueUncached(
            "SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='uo_scoresheet_history' AND COLUMN_NAME='api_token'"
        ) === 1;
    }

    private function hasApiReceiptTable(): bool
    {
        return (int) DBQueryToValueUncached(
            "SELECT COUNT(*) FROM information_schema.TABLES
             WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='uo_api_receipt'"
        ) === 1;
    }

    private function receiptKeyCollation(): ?string
    {
        return DBQueryToValueUncached(
            "SELECT COLLATION_NAME FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='uo_api_receipt' AND COLUMN_NAME='idempotency_key'"
        );
    }

    public function testFreshSchemaIsAtVersion104WithApiTokenColumnAndReceiptTable(): void
    {
        $this->requireVersion104();
        $this->assertSame(DB_VERSION, getDBVersion());
        $this->assertTrue($this->hasApiHistoryColumn());
        $this->assertTrue($this->hasApiReceiptTable());
        $column = DBQueryToRowUncached(
            "SELECT IS_NULLABLE, DATA_TYPE FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='uo_scoresheet_history' AND COLUMN_NAME='api_token'"
        );
        $this->assertSame('YES', $column['IS_NULLABLE']);
        $this->assertSame('int', $column['DATA_TYPE']);
        $this->assertSame(0, (int) DBQueryToValueUncached(
            "SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE
             WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='uo_scoresheet_history'
               AND COLUMN_NAME='api_token' AND REFERENCED_TABLE_NAME IS NOT NULL"
        ), 'api_token has no foreign key');
        $this->assertSame(
            ['api_token', 'scorekeeper_token', 'game', 'idempotency_key'],
            array_column(DBQueryToArrayUncached(
                "SELECT COLUMN_NAME FROM information_schema.STATISTICS
                 WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='uo_api_receipt' AND INDEX_NAME='uq_api_receipt_key'
                 ORDER BY SEQ_IN_INDEX"
            ), 'COLUMN_NAME'),
        );
        $this->assertSame('ascii_bin', $this->receiptKeyCollation(), 'idempotency keys are case-sensitive');
        $this->assertSame('CASCADE', DBQueryToValueUncached(
            "SELECT DELETE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS
             WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='uo_api_receipt' AND REFERENCED_TABLE_NAME='uo_game'"
        ));
    }

    public function testUpgradeFrom103AddsTheColumnAndTableOnce(): void
    {
        $this->requireVersion104();
        DBQuery("DELETE FROM uo_event_log WHERE category='database' AND type='change' AND CAST(id1 AS UNSIGNED) >= 104");
        DBQuery("DROP TABLE uo_api_receipt");
        DBQuery("ALTER TABLE uo_scoresheet_history DROP COLUMN api_token");
        DBQuery("DELETE FROM uo_database WHERE version >= 104");
        try {
            $this->assertSame(103, getDBVersion(), 'precondition: the schema is at 103');
            $this->assertFalse($this->hasApiHistoryColumn());
            $this->assertFalse($this->hasApiReceiptTable());

            CheckDB();

            $this->assertSame(DB_VERSION, getDBVersion());
            $this->assertTrue($this->hasApiHistoryColumn());
            $this->assertTrue($this->hasApiReceiptTable());
            $this->assertSame('ascii_bin', $this->receiptKeyCollation());

            // Contrast: the step is rerun safe once its record is gone again.
            DBQuery("DELETE FROM uo_database WHERE version >= 104");
            CheckDB();
            $this->assertSame(DB_VERSION, getDBVersion());
            $this->assertTrue($this->hasApiHistoryColumn());
            $this->assertTrue($this->hasApiReceiptTable());
        } finally {
            if (!$this->hasApiHistoryColumn() || !$this->hasApiReceiptTable() || getDBVersion() < DB_VERSION) {
                DBQuery("DELETE FROM uo_database WHERE version >= 104");
                CheckDB();
            }
            DBQuery("DELETE FROM uo_event_log WHERE category='database' AND type='change' AND CAST(id1 AS UNSIGNED) >= 104");
        }
    }

    private function hasReceiptUserAgentColumn(): bool
    {
        return (int) DBQueryToValueUncached(
            "SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='uo_api_receipt' AND COLUMN_NAME='user_agent'"
        ) === 1;
    }

    public function testUpgradeFrom104AddsTheReceiptUserAgentOnce(): void
    {
        if (!defined('DB_VERSION') || constant('DB_VERSION') < 105) {
            $this->markTestSkipped('The SUT is older than DB version 105.');
        }
        DBQuery("DELETE FROM uo_event_log WHERE category='database' AND type='change' AND CAST(id1 AS UNSIGNED) >= 105");
        DBQuery("ALTER TABLE uo_api_receipt DROP COLUMN user_agent");
        DBQuery("DELETE FROM uo_database WHERE version >= 105");
        try {
            $this->assertSame(104, getDBVersion(), 'precondition: the schema is at 104');
            $this->assertFalse($this->hasReceiptUserAgentColumn());

            CheckDB();

            $this->assertSame(DB_VERSION, getDBVersion());
            $this->assertTrue($this->hasReceiptUserAgentColumn());

            // Contrast: the step is rerun safe once its record is gone again.
            DBQuery("DELETE FROM uo_database WHERE version >= 105");
            CheckDB();
            $this->assertSame(DB_VERSION, getDBVersion());
            $this->assertTrue($this->hasReceiptUserAgentColumn());
        } finally {
            if (!$this->hasReceiptUserAgentColumn() || getDBVersion() < DB_VERSION) {
                DBQuery("DELETE FROM uo_database WHERE version >= 105");
                CheckDB();
            }
            DBQuery("DELETE FROM uo_event_log WHERE category='database' AND type='change' AND CAST(id1 AS UNSIGNED) >= 105");
        }
    }

    private function skipWithoutTransactionHelpers(): void
    {
        if (!function_exists('DBTransactionBegin')) {
            $this->markTestSkipped('The SUT has no reentrant transaction helpers.');
        }
    }

    private function txProbe(string $name): bool
    {
        return DBQueryToValueUncached("SELECT COUNT(*) FROM uo_setting WHERE name='$name'") > 0;
    }

    private function inTransaction(): int
    {
        return (int) DBQueryToValueUncached("SELECT @@in_transaction");
    }

    public function testNestedTransactionCommitKeepsTheOuterTransactionOpen(): void
    {
        $this->skipWithoutTransactionHelpers();
        $this->assertSame(0, DBTransactionDepth());
        DBTransactionBegin();
        try {
            $this->assertSame(1, DBTransactionDepth());
            $this->assertSame(1, $this->inTransaction());
            DBQuery("INSERT INTO uo_setting (name, value) VALUES ('TxProbeOuter', '1')");

            DBTransactionBegin();
            $this->assertSame(2, DBTransactionDepth());
            DBQuery("INSERT INTO uo_setting (name, value) VALUES ('TxProbeInner', '1')");
            DBTransactionCommit();

            $this->assertSame(1, DBTransactionDepth());
            $this->assertSame(1, $this->inTransaction(), 'an inner commit must not end the transaction');
        } finally {
            DBTransactionRollback();
        }
        $this->assertSame(0, DBTransactionDepth());
        $this->assertSame(0, $this->inTransaction());
        $this->assertFalse($this->txProbe('TxProbeOuter'));
        $this->assertFalse($this->txProbe('TxProbeInner'), 'the inner commit was only a savepoint release');
    }

    public function testInnerRollbackUndoesOnlyInnerWorkAndOuterCommitKeepsTheRest(): void
    {
        $this->skipWithoutTransactionHelpers();
        try {
            DBTransactionBegin();
            DBQuery("INSERT INTO uo_setting (name, value) VALUES ('TxProbeOuter', '1')");
            DBTransactionBegin();
            DBQuery("INSERT INTO uo_setting (name, value) VALUES ('TxProbeInner', '1')");
            DBTransactionRollback();
            $this->assertSame(1, DBTransactionDepth());
            $this->assertSame(1, $this->inTransaction());
            $this->assertFalse($this->txProbe('TxProbeInner'));
            DBTransactionCommit();

            $this->assertSame(0, DBTransactionDepth());
            $this->assertSame(0, $this->inTransaction());
            $this->assertTrue($this->txProbe('TxProbeOuter'), 'the outer work survives a swallowed inner failure');
            $this->assertFalse($this->txProbe('TxProbeInner'));
        } finally {
            DBQuery("DELETE FROM uo_setting WHERE name IN ('TxProbeOuter', 'TxProbeInner')");
        }
    }

    public function testTransactionHelpersAreNoOpsAtDepthZero(): void
    {
        $this->skipWithoutTransactionHelpers();
        DBTransactionCommit();
        DBTransactionRollback();
        $this->assertSame(0, DBTransactionDepth());
        DBTransactionBegin();
        DBTransactionCommit();
        $this->assertSame(0, DBTransactionDepth());
        $this->assertSame(0, $this->inTransaction());
    }

    // --- FindIncludePrefix ---

    public function testFindIncludePrefixWalksUpToTheDirectoryHoldingTheConfigFile(): void
    {
        $root = LegacyApp::sutRoot();
        $this->assertFileExists($root . '/conf/config.inc.php', 'precondition: the runtime copy has a config file');
        $deep = $root . '/lib/prefix_test_a/prefix_test_b';
        mkdir($deep, 0775, true);
        $original = getcwd();
        try {
            chdir($root);
            $this->assertSame('', FindIncludePrefix());
            chdir($root . '/lib');
            $this->assertSame('../', FindIncludePrefix());
            chdir($deep);
            $this->assertSame('../../../', FindIncludePrefix());
        } finally {
            chdir($original);
            rmdir($deep);
            rmdir($root . '/lib/prefix_test_a');
        }
    }

    public function testDBFieldTypeReportsUnknownForColumnTypesWithoutALabel(): void
    {
        // GEOMETRY and SET have no label, so they must come back as 'unknown' rather than
        // tripping over a constant this PHP build does not define.
        DBQuery("CREATE TEMPORARY TABLE tmp_unlabelled_types (g POINT, n INT)");
        try {
            DBQuery("INSERT INTO tmp_unlabelled_types VALUES (POINT(1, 2), 3)");
            $result = DBQuery("SELECT * FROM tmp_unlabelled_types");
            $this->assertSame('unknown', DBFieldType($result, 0));
            $this->assertSame('int', DBFieldType($result, 1));
        } finally {
            DBQuery("DROP TEMPORARY TABLE tmp_unlabelled_types");
        }
    }

    // --- DBAffectedRows ---

    public function testDBAffectedRowsCountsOnlyRowsTheLastStatementChanged(): void
    {
        DBQuery("UPDATE uo_player SET num=8 WHERE player_id=800");
        $this->assertSame(0, DBAffectedRows(), 'writing the value the row already holds changes nothing');

        DBQuery("UPDATE uo_player SET num=88 WHERE player_id=800");
        try {
            $this->assertSame(1, DBAffectedRows());
        } finally {
            DBQuery("UPDATE uo_player SET num=8 WHERE player_id=800");
        }
        $this->assertSame(1, DBAffectedRows());
    }

    // --- DBFieldType for the remaining column types ---

    public function testDBFieldTypeNamesBitRealAndTemporalColumns(): void
    {
        DBQuery("CREATE TEMPORARY TABLE tmp_field_types (
            b BIT(3), y YEAR, t TIME, d DATE, f FLOAT, dec_ DECIMAL(5,2), n INT, e ENUM('a','b'))");
        try {
            DBQuery("INSERT INTO tmp_field_types VALUES (b'101', 2026, '10:00:00', '2026-01-01', 1.5, 2.25, 3, 'a')");
            $result = DBQuery("SELECT * FROM tmp_field_types");
            $this->assertSame(
                ['bit', 'year', 'time', 'date', 'real', 'real', 'int', 'string'],
                array_map(fn($i) => DBFieldType($result, $i), range(0, 7))
            );
            $this->assertSame('null', DBFieldType(DBQuery("SELECT NULL AS nothing"), 0));
        } finally {
            DBQuery("DROP TEMPORARY TABLE tmp_field_types");
        }
    }

    // --- DBFieldType type returns ---

    public function testDBFieldTypeReturnsTinyintForTinyintColumn(): void
    {
        $result = DBQuery("SELECT revoked FROM uo_api_token LIMIT 1");
        $type = DBFieldType($result, 0);
        $this->assertSame('tinyint', $type);
    }

    public function testDBFieldTypeReturnsDatetimeForDatetimeColumn(): void
    {
        $result = DBQuery("SELECT time FROM uo_game LIMIT 1");
        $type = DBFieldType($result, 0);
        $this->assertSame('datetime', $type);
    }

    public function testDBFieldTypeReturnsTimestampForTimestampColumn(): void
    {
        $result = DBQuery("SELECT created_at FROM uo_api_token LIMIT 1");
        $type = DBFieldType($result, 0);
        $this->assertSame('timestamp', $type);
    }

    public function testDBFieldTypeReturnsStringForVarcharColumn(): void
    {
        $result = DBQuery("SELECT label FROM uo_api_token LIMIT 1");
        $type = DBFieldType($result, 0);
        $this->assertSame('string', $type);
    }

    public function testDBFieldTypeReturnsBlobForMediumblobColumn(): void
    {
        $result = DBQuery("SELECT thumb FROM uo_image LIMIT 1");
        $type = DBFieldType($result, 0);
        $this->assertSame('blob', $type);
    }

    // --- DBCastArray default case (string/non-int/non-real columns) ---

    public function testDBCastArrayDefaultCasePreservesStringValue(): void
    {
        $result = DBQuery("SELECT firstname FROM uo_player WHERE player_id=800");
        $row = mysqli_fetch_assoc($result);
        $casted = DBCastArray($result, $row);
        $this->assertSame('Ari', $casted['firstname']);
    }

    // --- DBSetRow with null value for int column ---

    public function testDBSetRowSetsIntColumnToNull(): void
    {
        // halftime int(10) DEFAULT NULL — nullable, so NULL is a valid value
        $original = DBQueryToValue("SELECT halftime FROM uo_game WHERE game_id=700");
        try {
            DBSetRow('uo_game', ['halftime' => null], 'game_id=700');
            self::flushQueryCaches();
            $updated = DBQueryToValue("SELECT halftime FROM uo_game WHERE game_id=700");
            $this->assertNull($updated);
        } finally {
            DBSetRow('uo_game', ['halftime' => $original], 'game_id=700');
            self::flushQueryCaches();
        }
    }

    // --- DBFieldType — additional type returns ---

    public function testDBFieldTypeReturnsUnknownForInvalidOffset(): void
    {
        // mysqli_fetch_field_direct throws ValueError for out-of-bounds offset in
        // PHP 8.3, so the guard at database.php:907 is only reachable by passing
        // a non-result argument. Use a temporary field-info mock instead.
        // This path cannot be reached in PHP 8.3+ — skip to avoid ValueError.
        $this->markTestSkipped('mysqli_fetch_field_direct throws ValueError in PHP 8.3+ before the guard executes');
    }

    public function testDBFieldTypeReturnsNullForNullExpression(): void
    {
        $result = DBQuery("SELECT NULL AS n");
        $this->assertSame('null', DBFieldType($result, 0));
    }

    public function testDBFieldTypeReturnsDateForCastDate(): void
    {
        $result = DBQuery("SELECT CAST('2026-01-01' AS DATE) AS d");
        $this->assertSame('date', DBFieldType($result, 0));
    }

    public function testDBFieldTypeReturnsTimeForCastTime(): void
    {
        $result = DBQuery("SELECT CAST('10:00:00' AS TIME) AS t");
        $this->assertSame('time', DBFieldType($result, 0));
    }

    public function testDBFieldTypeReturnsYearForYearColumn(): void
    {
        // MariaDB CAST(... AS YEAR) is not supported; use a temp table with YEAR column.
        DBQuery("CREATE TEMPORARY TABLE tmp_year_test (y YEAR NOT NULL DEFAULT '2026')");
        DBQuery("INSERT INTO tmp_year_test (y) VALUES (2026)");
        $result = DBQuery("SELECT y FROM tmp_year_test LIMIT 1");
        $type = DBFieldType($result, 0);
        DBQuery("DROP TEMPORARY TABLE IF EXISTS tmp_year_test");
        $this->assertSame('year', $type);
    }

    public function testDBFieldTypeReturnsCharForCharColumn(): void
    {
        // uo_api_token.token_hash is char(64) — MariaDB reports CHAR as MYSQLI_TYPE_STRING.
        // Note: MYSQLI_TYPE_CHAR === MYSQLI_TYPE_TINY (both = 1), so the 'char' branch at
        // database.php:939 is unreachable; CHAR columns arrive as MYSQLI_TYPE_STRING.
        $result = DBQuery("SELECT token_hash FROM uo_api_token LIMIT 1");
        $type = DBFieldType($result, 0);
        $this->assertSame('string', $type);
    }

    // --- Error paths (DBAbort called when query fails with exception mode) ---
    // PHP 8.1+ enables mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT) by
    // default, which causes mysqli_query() to throw mysqli_sql_exception directly
    // before returning false. To cover the `if (!$result)` guard branches, we
    // temporarily disable mysqli error reporting so that mysqli_query returns false
    // and then DBAbort is called. DBSetExceptionMode(true) makes DBAbort throw
    // DBOperationException instead of calling die().

    private function withMysqliSilentMode(callable $fn): void
    {
        mysqli_report(MYSQLI_REPORT_OFF);
        DBSetExceptionMode(true);
        try {
            $fn();
        } finally {
            DBSetExceptionMode(false);
            mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        }
    }

    public function testDBQueryThrowsOnInvalidSql(): void
    {
        $this->withMysqliSilentMode(function () {
            $this->expectException(DBOperationException::class);
            DBQuery("INVALID SQL SYNTAX HERE");
        });
    }

    public function testDBQueryToValueThrowsOnInvalidSql(): void
    {
        $this->withMysqliSilentMode(function () {
            $this->expectException(DBOperationException::class);
            DBQueryToValue("INVALID SQL");
        });
    }

    public function testDBQueryRowCountThrowsOnInvalidSql(): void
    {
        $this->withMysqliSilentMode(function () {
            $this->expectException(DBOperationException::class);
            DBQueryRowCount("INVALID SQL");
        });
    }

    public function testDBQueryToArrayThrowsOnInvalidSql(): void
    {
        $this->withMysqliSilentMode(function () {
            $this->expectException(DBOperationException::class);
            DBQueryToArray("INVALID SQL");
        });
    }

    public function testDBQueryInsertThrowsOnInvalidSqlAndInsertsNothing(): void
    {
        $before = DBQueryToValueUncached("SELECT COUNT(*) FROM uo_player");
        $this->withMysqliSilentMode(function () {
            try {
                DBQueryInsert("INSERT INTO uo_player (no_such_column) VALUES (1)");
                $this->fail('A failing insert must not return an id.');
            } catch (DBOperationException $e) {
                $this->addToAssertionCount(1);
            }
        });
        $this->assertSame($before, DBQueryToValueUncached("SELECT COUNT(*) FROM uo_player"));
    }

    public function testDBQueryToRowThrowsOnInvalidSql(): void
    {
        $this->withMysqliSilentMode(function () {
            $this->expectException(DBOperationException::class);
            DBQueryToRow("INVALID SQL");
        });
    }

    private function skipWithoutPhase2Database(): void
    {
        $this->skipWithoutTransactionHelpers();
        if (!function_exists('DBTransactionRollbackAll')) {
            $this->markTestSkipped('The SUT has no DBTransactionRollbackAll() (scorekeeping API read and upload).');
        }
    }

    public function testDBAbortKeepsTheServerErrorNumberAsTheExceptionCode(): void
    {
        $this->skipWithoutPhase2Database();
        $this->withMysqliSilentMode(function () {
            try {
                DBQuery("SELECT * FROM uo_table_that_does_not_exist");
                $this->fail('expected an exception');
            } catch (DBOperationException $e) {
                $this->assertSame(1146, $e->getCode(), 'ER_NO_SUCH_TABLE survives so callers can tell a deadlock (1213) from other failures');
            }
        });
    }

    public function testRollbackAllEndsTheTransactionAtEveryLevel(): void
    {
        $this->skipWithoutPhase2Database();
        DBQuery("DELETE FROM uo_setting WHERE name='txall_probe'");
        DBTransactionBegin();
        DBQuery("INSERT INTO uo_setting (name, value) VALUES ('txall_probe', 'outer')");
        DBTransactionBegin();
        DBQuery("INSERT INTO uo_setting (name, value) VALUES ('txall_probe2', 'inner')");
        $this->assertSame(2, DBTransactionDepth());

        DBTransactionRollbackAll();

        $this->assertSame(0, DBTransactionDepth());
        $this->assertSame(0, $this->inTransaction());
        $this->assertFalse($this->txProbe('txall_probe'));
        $this->assertFalse($this->txProbe('txall_probe2'));
        DBTransactionRollbackAll();
        $this->assertSame(0, DBTransactionDepth(), 'safe with no transaction open');
    }

    public function testNestedRollbackAfterTheServerEndedTheTransactionResetsTheDepth(): void
    {
        $this->skipWithoutPhase2Database();
        // A deadlock victim loses the whole transaction, savepoints included; the
        // inner rollback of a failed helper must not throw 1305 over the real error.
        DBTransactionBegin();
        DBTransactionBegin();
        DBQuery('ROLLBACK');
        $this->assertSame(0, $this->inTransaction());

        DBTransactionRollback();

        $this->assertSame(0, DBTransactionDepth());
        DBTransactionBegin();
        $this->assertSame(1, $this->inTransaction(), 'the next begin starts a real transaction, not a savepoint');
        DBTransactionRollback();
    }

    public function testBeginCanOpenAConsistentSnapshot(): void
    {
        $this->skipWithoutPhase2Database();
        DBTransactionBegin(true);
        try {
            $this->assertSame(1, $this->inTransaction());
            $this->assertSame(1, DBTransactionDepth());
        } finally {
            DBTransactionRollback();
        }
        $this->assertSame(0, $this->inTransaction());
    }

    public function testGetDBVersionReturnsZeroWhenTableEmpty(): void
    {
        $rows = DBQueryToArray("SELECT version, updated FROM uo_database ORDER BY version");
        DBQuery("DELETE FROM uo_database");
        self::flushQueryCaches();
        try {
            $version = getDBVersion();
            $this->assertSame(0, $version);
        } finally {
            foreach ($rows as $row) {
                DBQuery(sprintf(
                    "INSERT IGNORE INTO uo_database (version, updated) VALUES (%d, '%s')",
                    (int) $row['version'],
                    DBEscapeString($row['updated'])
                ));
            }
            self::flushQueryCaches();
        }
    }
}

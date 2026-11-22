<?php
/**
 * The read-only standby of eZOracleDB (site.ini [DatabaseSettings] UseSlaveServer), with the kernel's rule
 * (Exponential 6.0.15, eZPostgreSQLDB and eZMySQLiDB):
 *
 *  RO-01 — plain SELECTs may run on the standby
 *  RO-02 — writes, PL/SQL, WITH, FOR UPDATE, sequences, INTO, DBMS_* and UTL_* stay on the primary
 *  RO-03 — only anonymous GET and HEAD web requests may read the standby
 *  RO-04 — a write and a transaction pin the rest of the request to the primary; the session settings do not
 *  RO-05 — transactions and SERVER_MASTER skip the standby; nothing is pinned or decided without one
 *  RO-06 — a command line process decides once for the primary and opens no connection
 *  RO-07 — the verdict of v$database and v$dataguard_stats: primary, current standby, lagging, MOUNTED, READ ONLY
 *          without apply, other roles, no apply lag, unreadable views; the interval parser
 *  RO-08 — a whole decision: STANDBY_MAX_DATA_DELAY only on a physical standby, unreadable views read the primary
 *          unless trusted, a refused STANDBY_MAX_DATA_DELAY reads the primary
 *  RO-09 — a statement that fails on the standby (execute or fetch, ORA-03172) runs on the primary, no error to the
 *          caller, and the standby is not used again in the request
 *  RO-10 — the reset starts the next request afresh and keeps the connection; close() drops it
 *
 * No database is needed: the oci8 functions are the stand-in of eZOracleOci8StandIn.php (run with a PHP without
 * oci8, see eZOracleFetchErrorTest.php). The live proof against Oracle is separate.
 *
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/eZOracleOci8StandIn.php';
require_once dirname( __DIR__ ) . '/ezdb/dbms-drivers/ezoracledb.php';

/** the driver with a standby connection that is only a marker (no session settings run) */
class eZOracleReadReplicaTestDriver extends eZOracleDB
{
    public $replicaConnects = 0;
    public $replicaConnectWorks = true;

    protected function connectReplica()
    {
        ++$this->replicaConnects;
        return $this->replicaConnectWorks ? 'standby-connection' : false;
    }
}

class eZOracleReadReplicaTest extends TestCase
{
    private $stateDir;
    private $server;
    private $cookies;
    private $globalInstance;

    protected function setUp(): void
    {
        if ( !eZOracleOci8StandIn::available() )
        {
            $this->markTestSkipped( 'oci8 is loaded: the stand-in for its functions cannot be defined (run with a PHP without oci8)' );
        }
        eZDebug::setLogFileEnabled( false );
        eZOracleOci8StandIn::reset();
        $this->stateDir = getcwd() . '/var/tmp/ezoracle-read-replica-test-' . getmypid() . '-' . mt_rand();
        mkdir( $this->stateDir, 0770, true );
        eZDBQueryCache::setStateDir( $this->stateDir );
        eZDBQueryCache::resetRequest();
        eZDBQueryCache::setSettings( array( 'mode' => 'off', 'maxAge' => 300, 'maxRows' => 5000, 'exclude' => array() ) );
        $this->server = $_SERVER;
        $this->cookies = $_COOKIE;
        $this->globalInstance = isset( $GLOBALS['eZDBGlobalInstance'] ) ? $GLOBALS['eZDBGlobalInstance'] : null;
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->server;
        $_COOKIE = $this->cookies;
        if ( $this->globalInstance === null )
            unset( $GLOBALS['eZDBGlobalInstance'] );
        else
            $GLOBALS['eZDBGlobalInstance'] = $this->globalInstance;
        if ( $this->stateDir !== null && is_dir( $this->stateDir ) )
        {
            foreach ( glob( $this->stateDir . '/*' ) ?: array() as $f )
            {
                is_dir( $f ) ? array_map( 'unlink', glob( $f . '/*' ) ?: array() ) && rmdir( $f ) : unlink( $f );
            }
            @rmdir( $this->stateDir );
        }
        eZDBQueryCache::setStateDir( null );
    }

    private function driver( $useReplica = true )
    {
        $db = ( new ReflectionClass( 'eZOracleReadReplicaTestDriver' ) )->newInstanceWithoutConstructor();
        $db->DBConnection = 'primary-connection';
        $db->IsConnected = true;
        $db->DB = 'FREEPDB1';
        $db->Server = 'localhost';
        $db->Mode = OCI_COMMIT_ON_SUCCESS;
        $db->TransactionCounter = 0;
        $db->TransactionIsValid = false;
        $db->BindVariableArray = array();
        $db->OutputSQL = false;
        $db->QueryAnalysisOutput = false;
        $db->UseSlaveServer = $useReplica;
        $db->SlaveServer = 'standby:1521/FREEPDB1';
        $db->ReplicaSettings = array( 'SlaveServerStatusCheck' => 'enabled', 'SlaveServerMaxLag' => 0, 'SlaveServerCatchUp' => 'enabled' );
        $db->setErrorHandling( eZDB::ERROR_HANDLING_STANDARD );
        return $db;
    }

    private function anonymousWebGet()
    {
        $_SERVER['QBIX_WORKER'] = '1';
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_COOKIE = array();
    }

    private function call( $db, $method, array $args )
    {
        $m = new ReflectionMethod( 'eZOracleDB', $method );
        if ( PHP_VERSION_ID < 80100 )
            $m->setAccessible( true );
        return $m->invokeArgs( $db, $args );
    }

    /** the statements the stand-in parsed, in order */
    private static function parsed()
    {
        return array_map( function ( $s ) { return $s->sql; }, eZOracleOci8StandIn::$statements );
    }

    private static function standbyRow( $mode = 'READ ONLY WITH APPLY', $role = 'PHYSICAL STANDBY' )
    {
        return array( 'rows' => array( array( 'DATABASE_ROLE' => $role, 'OPEN_MODE' => $mode ) ) );
    }

    private static function lagRow( $value )
    {
        return array( 'rows' => array( array( 'VALUE' => $value ) ) );
    }

    private static function oraError( $code )
    {
        return array( 'executeError' => array( 'code' => $code, 'message' => "ORA-0$code: test", 'offset' => 0, 'sqltext' => '' ) );
    }

    public static function readableStatements()
    {
        return array(
            array( 'SELECT * FROM ezcontentobject WHERE id = 1' ),
            array( "  select id\nfrom ezcontentobject_tree" ),
            array( '(SELECT 1 FROM dual) UNION (SELECT 2 FROM dual)' ),
            array( "SELECT SYS_CONTEXT('USERENV', 'SESSION_USER') FROM dual" ),
            array( 'SELECT count(*) AS count FROM ezuser WHERE login = \'editor\'' ),
        );
    }

    public static function primaryStatements()
    {
        return array(
            array( 'INSERT INTO ezurl (url) VALUES (\'x\')' ),
            array( 'UPDATE ezcontentobject SET modified = 1' ),
            array( 'DELETE FROM ezsession' ),
            array( 'MERGE INTO t USING s ON (t.id = s.id) WHEN MATCHED THEN UPDATE SET t.x = s.x' ),
            array( 'BEGIN NULL; END;' ),
            array( 'DECLARE x NUMBER; BEGIN x := 1; END;' ),
            array( 'LOCK TABLE ezcontentobject IN EXCLUSIVE MODE' ),
            array( 'ALTER SESSION SET NLS_SORT=BINARY_CI' ),
            array( 'WITH d AS (SELECT 1 x FROM dual) SELECT * FROM d' ),
            array( 'SELECT * FROM ezcontentobject WHERE id = 1 FOR UPDATE' ),
            array( 'SELECT ezurl_s.nextval FROM dual' ),
            array( 'SELECT ezcontentobject_s.CURRVAL FROM dual' ),
            array( 'SELECT id INTO x FROM ezurl' ),
            array( 'SELECT DBMS_LOCK.REQUEST(1) FROM dual' ),
            array( 'SELECT sys.dbms_pipe.send_message(\'p\') FROM dual' ),
            array( 'SELECT utl_http.request(\'x\') FROM dual' ),
            array( 'SELECTED' ),
            array( '' ),
        );
    }

    /** RO-01 @dataProvider readableStatements */
    #[\PHPUnit\Framework\Attributes\DataProvider('readableStatements')]
    public function testPlainSelectsMayRunOnTheStandby( $sql )
    {
        $this->assertTrue( eZOracleDB::isReplicaReadable( $sql ) );
    }

    /** RO-02 @dataProvider primaryStatements */
    #[\PHPUnit\Framework\Attributes\DataProvider('primaryStatements')]
    public function testWritesPlsqlLocksAndSequencesStayOnThePrimary( $sql )
    {
        $this->assertFalse( eZOracleDB::isReplicaReadable( $sql ) );
    }

    /** RO-03 */
    public function testOnlyAnonymousGetAndHeadWebRequestsMayReadTheStandby()
    {
        $this->assertTrue( eZOracleDB::requestMayReadReplica( array( 'REQUEST_METHOD' => 'GET' ), array(), true ) );
        $this->assertTrue( eZOracleDB::requestMayReadReplica( array( 'REQUEST_METHOD' => 'head' ), array(), true ) );
        $this->assertFalse( eZOracleDB::requestMayReadReplica( array( 'REQUEST_METHOD' => 'POST' ), array(), true ) );
        $this->assertFalse( eZOracleDB::requestMayReadReplica( array(), array(), true ) );
        $this->assertFalse( eZOracleDB::requestMayReadReplica( array( 'REQUEST_METHOD' => 'GET' ), array( 'is_logged_in' => 'true' ), true ) );
        $this->assertFalse( eZOracleDB::requestMayReadReplica( array( 'REQUEST_METHOD' => 'GET' ), array(), false ) );
    }

    /** RO-04 */
    public function testAWriteAndATransactionPinTheRequestButTheSessionSettingsDoNot()
    {
        $this->anonymousWebGet();
        $db = $this->driver();
        $db->initializeSession();
        $this->assertFalse( $db->ReplicaPinned, 'the session settings write nothing' );
        $db->query( "UPDATE ezurl SET url = 'x'" );
        $this->assertTrue( $db->ReplicaPinned );
        $this->assertFalse( $this->call( $db, 'replicaConnectionFor', array( 'SELECT 1 FROM dual', false ) ) );
        $this->assertSame( 0, $db->replicaConnects );

        $db = $this->driver();
        $db->beginQuery();
        $this->assertTrue( $db->ReplicaPinned, 'a transaction pins' );
    }

    /** RO-05 */
    public function testTransactionsAndExplicitPrimaryReadsSkipTheStandby()
    {
        $this->anonymousWebGet();
        $db = $this->driver();
        $db->TransactionCounter = 1;
        $this->assertFalse( $this->call( $db, 'replicaConnectionFor', array( 'SELECT 1 FROM dual', false ) ) );
        $db->TransactionCounter = 0;
        $this->assertFalse( $this->call( $db, 'replicaConnectionFor', array( 'SELECT 1 FROM dual', eZDBInterface::SERVER_MASTER ) ) );
        $this->assertNull( $db->ReplicaState );

        $db = $this->driver( false );
        $db->query( 'BEGIN NULL; END;' );
        $this->assertFalse( $db->ReplicaPinned );
        $this->assertFalse( $this->call( $db, 'replicaConnectionFor', array( 'SELECT 1 FROM dual', false ) ) );
        $this->assertNull( $db->ReplicaState, 'nothing decided without a standby' );
    }

    /** RO-06 */
    public function testACommandLineProcessDecidesOnceForThePrimary()
    {
        if ( PHP_SAPI !== 'cli' || defined( 'QBIX_WEBSERVER' ) || class_exists( 'Q_WebServer', false ) )
            $this->markTestSkipped( 'Needs a plain command line process' );
        unset( $_SERVER['QBIX_WORKER'], $_SERVER['VELOCITY'] );
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $db = $this->driver();
        $this->assertFalse( $this->call( $db, 'replicaConnectionFor', array( 'SELECT 1 FROM dual', false ) ) );
        $this->assertSame( 'off', $db->ReplicaState );
        $this->assertSame( 0, $db->replicaConnects, 'no connection was opened' );
    }

    /** RO-07 */
    public function testTheVerdictOfTheDataGuardViews()
    {
        $primary = eZOracleDB::replicaStatusVerdict( array( 'DATABASE_ROLE' => 'PRIMARY', 'OPEN_MODE' => 'READ WRITE' ), null, 0 );
        $this->assertTrue( $primary[0] );
        $this->assertFalse( $primary[2] );
        $standby = array( 'DATABASE_ROLE' => 'PHYSICAL STANDBY', 'OPEN_MODE' => 'READ ONLY WITH APPLY' );
        $current = eZOracleDB::replicaStatusVerdict( $standby, array( 'VALUE' => '+00 00:00:00' ), 0 );
        $this->assertTrue( $current[0] );
        $this->assertTrue( $current[2] );
        $this->assertFalse( eZOracleDB::replicaStatusVerdict( $standby, array( 'VALUE' => '+00 00:00:03' ), 2 )[0], 'lagging' );
        $this->assertTrue( eZOracleDB::replicaStatusVerdict( $standby, array( 'VALUE' => '+00 00:00:02' ), 2 )[0] );
        $this->assertFalse( eZOracleDB::replicaStatusVerdict( $standby, array( 'VALUE' => null ), 30 )[0], 'no apply lag known' );
        $this->assertFalse( eZOracleDB::replicaStatusVerdict( $standby, array(), 30 )[0], 'no apply lag row' );
        $this->assertFalse( eZOracleDB::replicaStatusVerdict( $standby, false, 30 )[0], 'v$dataguard_stats unreadable' );
        $this->assertFalse( eZOracleDB::replicaStatusVerdict( array( 'DATABASE_ROLE' => 'PHYSICAL STANDBY', 'OPEN_MODE' => 'MOUNTED' ), array( 'VALUE' => '+00 00:00:00' ), 30 )[0] );
        $this->assertFalse( eZOracleDB::replicaStatusVerdict( array( 'DATABASE_ROLE' => 'PHYSICAL STANDBY', 'OPEN_MODE' => 'READ ONLY' ), array( 'VALUE' => '+00 00:00:00' ), 30 )[0], 'apply stopped' );
        $this->assertFalse( eZOracleDB::replicaStatusVerdict( array( 'DATABASE_ROLE' => 'SNAPSHOT STANDBY', 'OPEN_MODE' => 'READ WRITE' ), null, 30 )[0] );
        $unreadable = eZOracleDB::replicaStatusVerdict( false, null, 0 );
        $this->assertFalse( $unreadable[0] );
        $this->assertStringContainsString( 'v_$database', $unreadable[1] );

        $this->assertSame( 0, eZOracleDB::intervalSeconds( '+00 00:00:00' ) );
        $this->assertSame( 93784, eZOracleDB::intervalSeconds( '+01 02:03:04.250' ) );
        $this->assertNull( eZOracleDB::intervalSeconds( null ) );
        $this->assertNull( eZOracleDB::intervalSeconds( 'unknown' ) );
    }

    /** RO-08 */
    public function testAWholeDecision()
    {
        $this->anonymousWebGet();

        // a current physical standby: the views, then STANDBY_MAX_DATA_DELAY, then the statement there
        eZOracleOci8StandIn::reset( array( self::standbyRow(), self::lagRow( '+00 00:00:00' ), array(), array( 'rows' => array( array( 'N' => 7 ) ) ) ) );
        $db = $this->driver();
        $this->assertSame( array( array( 'n' => 7 ) ), $db->arrayQuery( 'SELECT n FROM t' ) );
        $this->assertTrue( $db->LastStatementOnReplica );
        $this->assertSame( 'on', $db->ReplicaState );
        $this->assertSame( array( 'SELECT database_role, open_mode FROM v$database', "SELECT value FROM v\$dataguard_stats WHERE name = 'apply lag'",
                                  'ALTER SESSION SET STANDBY_MAX_DATA_DELAY = 0', 'SELECT n FROM t' ), self::parsed() );

        // a primary (a stand-in user): read as it is, no STANDBY_MAX_DATA_DELAY
        eZOracleOci8StandIn::reset( array( self::standbyRow( 'READ WRITE', 'PRIMARY' ), array( 'rows' => array( array( 'N' => 1 ) ) ) ) );
        $db = $this->driver();
        $db->arrayQuery( 'SELECT n FROM t' );
        $this->assertTrue( $db->LastStatementOnReplica );
        $this->assertNotContains( 'ALTER SESSION SET STANDBY_MAX_DATA_DELAY = 0', self::parsed() );

        // lagging: the primary
        eZOracleOci8StandIn::reset( array( self::standbyRow(), self::lagRow( '+00 00:00:09' ), array( 'rows' => array( array( 'N' => 1 ) ) ) ) );
        $db = $this->driver();
        $db->arrayQuery( 'SELECT n FROM t' );
        $this->assertFalse( $db->LastStatementOnReplica );
        $this->assertSame( 'off', $db->ReplicaState );

        // v$database unreadable: the primary, unless trusted
        eZOracleOci8StandIn::reset( array( self::oraError( 942 ), array( 'rows' => array( array( 'N' => 1 ) ) ) ) );
        $db = $this->driver();
        $db->arrayQuery( 'SELECT n FROM t' );
        $this->assertFalse( $db->LastStatementOnReplica );
        $this->assertSame( 0, $db->ErrorNumber ? 1 : 0, 'no error to the caller' );

        eZOracleOci8StandIn::reset( array( array(), array( 'rows' => array( array( 'N' => 1 ) ) ) ) );
        $db = $this->driver();
        $db->ReplicaSettings['SlaveServerStatusCheck'] = 'disabled';
        $db->arrayQuery( 'SELECT n FROM t' );
        $this->assertTrue( $db->LastStatementOnReplica, 'trusted' );
        $this->assertSame( array( 'ALTER SESSION SET STANDBY_MAX_DATA_DELAY = 0', 'SELECT n FROM t' ), self::parsed(),
                           'trusted: STANDBY_MAX_DATA_DELAY is tried, its refusal ignored' );

        // a standby that refuses STANDBY_MAX_DATA_DELAY: the primary
        eZOracleOci8StandIn::reset( array( self::standbyRow(), self::lagRow( '+00 00:00:00' ), self::oraError( 2248 ), array( 'rows' => array( array( 'N' => 1 ) ) ) ) );
        $db = $this->driver();
        $db->arrayQuery( 'SELECT n FROM t' );
        $this->assertFalse( $db->LastStatementOnReplica );

        // SlaveServerCatchUp=disabled: no STANDBY_MAX_DATA_DELAY
        eZOracleOci8StandIn::reset( array( self::standbyRow(), self::lagRow( '+00 00:00:00' ), array( 'rows' => array( array( 'N' => 1 ) ) ) ) );
        $db = $this->driver();
        $db->ReplicaSettings['SlaveServerCatchUp'] = 'disabled';
        $db->arrayQuery( 'SELECT n FROM t' );
        $this->assertTrue( $db->LastStatementOnReplica );
        $this->assertNotContains( 'ALTER SESSION SET STANDBY_MAX_DATA_DELAY = 0', self::parsed() );

        // no standby to connect to: the primary
        eZOracleOci8StandIn::reset( array( array( 'rows' => array( array( 'N' => 1 ) ) ) ) );
        $db = $this->driver();
        $db->replicaConnectWorks = false;
        $this->assertSame( array( array( 'n' => 1 ) ), $db->arrayQuery( 'SELECT n FROM t' ) );
        $this->assertFalse( $db->LastStatementOnReplica );
    }

    /** RO-09 */
    public function testAFailureOnTheStandbyRunsTheStatementOnThePrimary()
    {
        $this->anonymousWebGet();
        // ORA-03172 (STANDBY_MAX_DATA_DELAY exceeded) on execute
        eZOracleOci8StandIn::reset( array( self::standbyRow( 'READ WRITE', 'PRIMARY' ), self::oraError( 3172 ), array( 'rows' => array( array( 'N' => 5 ) ) ) ) );
        $db = $this->driver();
        $this->assertSame( array( array( 'n' => 5 ) ), $db->arrayQuery( 'SELECT n FROM t' ) );
        $this->assertFalse( $db->LastStatementOnReplica );
        $this->assertSame( 'off', $db->ReplicaState );
        $this->assertFalse( (bool)$db->ErrorNumber );
        $this->assertSame( 'standby-connection', $db->ReplicaConnection, 'not a connection error: kept' );

        // a lost standby connection on execute: dropped
        eZOracleOci8StandIn::reset( array( self::standbyRow( 'READ WRITE', 'PRIMARY' ), self::oraError( 3113 ), array( 'rows' => array( array( 'N' => 5 ) ) ) ) );
        $db = $this->driver();
        $this->assertSame( array( array( 'n' => 5 ) ), $db->arrayQuery( 'SELECT n FROM t' ) );
        $this->assertFalse( $db->ReplicaConnection );

        // an error while the rows come from the standby: the statement runs again on the primary
        eZOracleOci8StandIn::reset( array( self::standbyRow( 'READ WRITE', 'PRIMARY' ),
                                           array( 'rows' => eZOracleOci8StandIn::numberRows( 10 ), 'failAfter' => 4 ),
                                           array( 'rows' => eZOracleOci8StandIn::numberRows( 2 ) ) ) );
        $db = $this->driver();
        $this->assertSame( array( array( 'n' => 1 ), array( 'n' => 2 ) ), $db->arrayQuery( 'SELECT n FROM t' ) );
        $this->assertFalse( $db->LastStatementOnReplica );
        $this->assertSame( 'off', $db->ReplicaState );
        $this->assertTrue( eZOracleOci8StandIn::allFreed() );

        // the next statement of the request: the primary, without asking the standby again
        eZOracleOci8StandIn::reset( array( array( 'rows' => array( array( 'N' => 3 ) ) ) ) );
        $db->arrayQuery( 'SELECT n FROM t' );
        $this->assertSame( array( 'SELECT n FROM t' ), self::parsed() );
    }

    /** RO-10 */
    public function testTheResetStartsAfreshAndCloseDropsTheStandby()
    {
        $this->anonymousWebGet();
        eZOracleOci8StandIn::reset( array( self::standbyRow( 'READ WRITE', 'PRIMARY' ), array( 'rows' => array( array( 'N' => 1 ) ) ) ) );
        $db = $this->driver();
        $db->arrayQuery( 'SELECT n FROM t' );
        $db->query( "UPDATE t SET n = 2" );
        $this->assertTrue( $db->ReplicaPinned );

        $GLOBALS['eZDBGlobalInstance'] = $db;
        if ( method_exists( 'eZDBInterface', 'resetReplicaRequest' ) )
            eZDBInterface::resetReplicaRequest();
        else
            eZOracleDB::resetRequest();
        $this->assertNull( $db->ReplicaState );
        $this->assertFalse( $db->ReplicaPinned );
        eZOracleOci8StandIn::reset( array( self::standbyRow( 'READ WRITE', 'PRIMARY' ), array( 'rows' => array( array( 'N' => 2 ) ) ) ) );
        $this->assertSame( array( array( 'n' => 2 ) ), $db->arrayQuery( 'SELECT n FROM t' ) );
        $this->assertTrue( $db->LastStatementOnReplica );
        $this->assertSame( 1, $db->replicaConnects, 'the connection is kept across requests' );

        $db->close();
        $this->assertFalse( $db->ReplicaConnection );
        $this->assertNull( $db->ReplicaState );
    }
}

?>

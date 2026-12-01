<?php
/**
 * CLOB values longer than Oracle's 4000-byte string literal, stored and read back on a real Oracle database:
 * through SQL that carries them as literals (as an extension's own SQL and eZPersistentObject's fields of
 * datatype 'string' do), through eZPersistentObject's bound fields of datatype 'text', in an UPDATE, in a
 * SELECT, and with multibyte text around the 4000-byte boundary.
 *
 * Needs oci8 and an account that may create a table; skipped otherwise:
 *   EXP_TEST_ORACLE_USER=... EXP_TEST_ORACLE_PASSWORD=... EXP_TEST_ORACLE_CONNECT=127.0.0.1:1521/FREEPDB1 \
 *   php vendor/bin/phpunit --bootstrap tests/bootstrap.php extension/ezoracle/tests/eZOracleLongLiteralLiveTest.php
 *
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/ezdb/dbms-drivers/ezoracledb.php';

/**
 * A persistent object as the extensions define theirs: a CLOB column of datatype 'string' (written into the
 * SQL as a literal, like cjwnl_edition_send.output_xml) and one of datatype 'text' (bound by eZPersistentObject).
 */
class eZOracleLongLiteralLiveObject extends eZPersistentObject
{
    public static function definition()
    {
        return array( 'fields' => array( 'id' => array( 'name' => 'ID', 'datatype' => 'integer', 'default' => 0, 'required' => true ),
                                         'body' => array( 'name' => 'Body', 'datatype' => 'string', 'default' => '', 'required' => true ),
                                         'body_text' => array( 'name' => 'BodyText', 'datatype' => 'text', 'default' => '', 'required' => true ),
                                         'title' => array( 'name' => 'Title', 'datatype' => 'string', 'default' => '', 'required' => true ) ),
                      'keys' => array( 'id' ),
                      'class_name' => 'eZOracleLongLiteralLiveObject',
                      'name' => 'ezora_longlit_test' );
    }
}

class eZOracleLongLiteralLiveTest extends TestCase
{
    const TABLE = 'ezora_longlit_test';

    /** @var eZOracleDB */
    private static $db;
    private static $previousInstance;

    public static function setUpBeforeClass(): void
    {
        $user = getenv( 'EXP_TEST_ORACLE_USER' );
        if ( !extension_loaded( 'oci8' ) || !$user )
        {
            return;
        }
        self::$db = new eZOracleDB( array( 'server' => false, 'port' => false,
                                           'user' => $user, 'password' => (string)getenv( 'EXP_TEST_ORACLE_PASSWORD' ),
                                           'database' => (string)getenv( 'EXP_TEST_ORACLE_CONNECT' ),
                                           'use_slave_server' => false, 'slave_server' => false, 'slave_port' => false,
                                           'slave_user' => false, 'slave_password' => false, 'slave_database' => false,
                                           'socket' => false, 'charset' => 'utf-8', 'is_internal_charset' => true,
                                           'builtin_encoding' => false, 'connect_retries' => false,
                                           'use_persistent_connection' => 'disabled', 'show_errors' => true ) );
        self::$previousInstance = isset( $GLOBALS['eZDBGlobalInstance'] ) ? $GLOBALS['eZDBGlobalInstance'] : null;
        eZDB::setInstance( self::$db );
        self::$db->query( 'BEGIN EXECUTE IMMEDIATE \'DROP TABLE ' . self::TABLE . '\'; EXCEPTION WHEN OTHERS THEN NULL; END;' );
        if ( !self::$db->query( 'CREATE TABLE ' . self::TABLE . ' ( id NUMBER(11) PRIMARY KEY, body CLOB, body_text CLOB, title VARCHAR2(255 CHAR) )' ) )
        {
            throw new RuntimeException( 'The test table could not be created: ' . self::$db->errorMessage() );
        }
    }

    public static function tearDownAfterClass(): void
    {
        if ( self::$db )
        {
            self::$db->query( 'DROP TABLE ' . self::TABLE );
            self::$db->close();
            $GLOBALS['eZDBGlobalInstance'] = self::$previousInstance;
            self::$db = null;
        }
    }

    protected function setUp(): void
    {
        if ( !self::$db )
        {
            $this->markTestSkipped( 'Needs oci8 and EXP_TEST_ORACLE_USER, EXP_TEST_ORACLE_PASSWORD, EXP_TEST_ORACLE_CONNECT' );
        }
        $this->assertTrue( self::$db->query( 'DELETE FROM ' . self::TABLE ) );
    }

    public static function values()
    {
        return array(
            '20 KB'                         => array( substr( str_repeat( "<p>Exponential edition, it's 20 KB</p>\n", 600 ), 0, 20480 ) ),
            '200 KB'                        => array( substr( str_repeat( "<item id=\"1\">'quoted' and ''doubled''</item>\n", 5000 ), 0, 204800 ) ),
            '200 KB multibyte'              => array( str_repeat( "中文测试 Größe 😀 ", 8000 ) ),
            'euro across byte 4000'         => array( str_repeat( 'a', 3999 ) . '€' . str_repeat( 'b', 100 ) ),
            'emoji across byte 4000'        => array( str_repeat( 'a', 3998 ) . '😀' . str_repeat( 'b', 100 ) ),
            'two-byte, exactly 4000 bytes'  => array( str_repeat( 'ä', 2000 ) ),
            'two-byte, 4002 bytes'          => array( str_repeat( 'ä', 2001 ) ),
            'quotes at both ends'           => array( "'" . str_repeat( "x'", 2500 ) . "'" ),
        );
    }

    /** the CLOB as stored, read back the way the kernel reads (arrayQuery()) */
    private function storedBody( $id, $column = 'body' )
    {
        $rows = self::$db->arrayQuery( 'SELECT ' . $column . ' FROM ' . self::TABLE . ' WHERE id=' . (int)$id );
        $this->assertCount( 1, $rows );
        return (string)$rows[0][$column];
    }

    /**
     * @dataProvider values
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('values')]
    public function testALiteralOfAnyLengthIsInsertedAndUpdated( $value )
    {
        $db = self::$db;
        $this->assertTrue( $db->query( 'INSERT INTO ' . self::TABLE . " ( id, body, title ) VALUES ( 1, '" . $db->escapeString( $value ) . "', 'insert' )" ), (string)$db->errorMessage() );
        $this->assertSame( $value, $this->storedBody( 1 ) );

        $changed = $value . "\nupdated 'once'";
        $this->assertTrue( $db->query( 'UPDATE ' . self::TABLE . " SET title='update', body='" . $db->escapeString( $changed ) . "' WHERE id=1" ), (string)$db->errorMessage() );
        $this->assertSame( $changed, $this->storedBody( 1 ) );
        $rows = $db->arrayQuery( 'SELECT title FROM ' . self::TABLE . ' WHERE id=1' );
        $this->assertSame( 'update', $rows[0]['title'] );
    }

    /**
     * @dataProvider values
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('values')]
    public function testAPersistentObjectStoresItsStringAndTextFields( $value )
    {
        $object = new eZOracleLongLiteralLiveObject( array( 'id' => 2, 'body' => $value, 'body_text' => $value . ' text', 'title' => 'persistent' ) );
        $object->store();
        $this->assertSame( $value, $this->storedBody( 2 ) );

        $fetched = eZPersistentObject::fetchObject( eZOracleLongLiteralLiveObject::definition(), null, array( 'id' => 2 ) );
        $this->assertInstanceOf( 'eZOracleLongLiteralLiveObject', $fetched );
        $this->assertSame( $value, $fetched->attribute( 'body' ) );
        $this->assertSame( $object->attribute( 'body_text' ), $fetched->attribute( 'body_text' ) );

        // an UPDATE of the stored row (storeObject() finds it), both fields again
        $fetched->setAttribute( 'body', 'é' . $value );
        $fetched->setAttribute( 'body_text', $value . 'é' );
        $fetched->store();
        $this->assertSame( 'é' . $value, $this->storedBody( 2 ) );
        $this->assertSame( $value . 'é', $this->storedBody( 2, 'body_text' ) );
    }

    public function testALongLiteralInASelectIsBoundToo()
    {
        $value = str_repeat( 'ü', 3000 ) . "'";
        $rows = self::$db->arrayQuery( "SELECT DBMS_LOB.GETLENGTH('" . self::$db->escapeString( $value ) . "') AS n FROM dual" );
        $this->assertSame( 3001, (int)$rows[0]['n'] );
    }

    public function testTwoLongLiteralsInOneStatementInATransaction()
    {
        $db = self::$db;
        $one = str_repeat( 'ö', 30000 );
        $two = str_repeat( "z'", 60000 );
        $db->begin();
        $this->assertTrue( $db->query( 'INSERT INTO ' . self::TABLE . " ( id, body, body_text, title ) VALUES ( 3, '" . $db->escapeString( $one ) . "', '" . $db->escapeString( $two ) . "', 'two' )" ), (string)$db->errorMessage() );
        $db->commit();
        $this->assertSame( $one, $this->storedBody( 3 ) );
        $this->assertSame( $two, $this->storedBody( 3, 'body_text' ) );
    }
}

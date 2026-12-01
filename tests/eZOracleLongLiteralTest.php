<?php
/**
 * The string literals that eZOracleDB takes out of a statement and binds as CLOBs, because Oracle refuses a
 * literal longer than 4000 bytes (ORA-01704). No database is needed: the statements are checked as text.
 * The same values stored in and read back from Oracle are in eZOracleLongLiteralLiveTest.
 *
 * Run from an Exponential root:
 *   php vendor/bin/phpunit --bootstrap tests/bootstrap.php extension/ezoracle/tests/eZOracleLongLiteralTest.php
 *
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/ezdb/dbms-drivers/ezoracledb.php';

class eZOracleLongLiteralTest extends TestCase
{
    /** the value as the SQL of the kernel writes it: eZDBInterface::escapeString() of the Oracle driver */
    private static function literal( $value )
    {
        return "'" . str_replace( "'", "''", $value ) . "'";
    }

    public static function longValues()
    {
        return array(
            'ascii 4001 bytes'               => array( str_repeat( 'a', 4001 ) ),
            'ascii 20 KB'                    => array( str_repeat( 'Exponential output XML <p>x</p> ', 640 ) ),
            'quotes on every side'           => array( "'" . str_repeat( "it''s 'q' ", 600 ) . "'" ),
            'quote pairs across 4000'        => array( str_repeat( 'b', 3999 ) . "''''" . str_repeat( 'c', 10 ) ),
            'german multibyte'               => array( str_repeat( "Größenänderung über Straßen: ", 300 ) ),
            'euro and emoji at 4000'         => array( str_repeat( 'a', 3998 ) . "€😀" . str_repeat( 'b', 50 ) ),
            'emoji split at 4000'            => array( str_repeat( 'a', 3997 ) . "😀" . str_repeat( 'b', 50 ) ),
            'comment and quote marks inside' => array( str_repeat( "-- not a comment /* nor this */ \"nor\" q'[this]' ", 120 ) ),
            'chinese above 32 KB'            => array( str_repeat( "中文测试长文本的分块", 1200 ) ),
        );
    }

    /**
     * @dataProvider longValues
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('longValues')]
    public function testALongLiteralIsBoundWithItsExactValue( $value )
    {
        $sql = 'INSERT INTO cjwnl_edition_send ( id, output_xml, hash ) VALUES ( 7, ' . self::literal( $value ) . ", 'abc' )";
        list( $rewritten, $values ) = eZOracleDB::bindLongLiterals( $sql );
        $this->assertSame( "INSERT INTO cjwnl_edition_send ( id, output_xml, hash ) VALUES ( 7, :ezlit0, 'abc' )", $rewritten );
        $this->assertSame( array( 'ezlit0' => $value ), $values );
    }

    public function testAStatementWithoutALongLiteralIsUnchanged()
    {
        $short = str_repeat( "x'y", 1000 );
        $sql = 'UPDATE t SET a=' . self::literal( $short ) . ', b=' . self::literal( str_repeat( 'z', 4000 ) ) .
               ' WHERE c=' . self::literal( str_repeat( 'w', 3000 ) );
        $this->assertSame( array( $sql, array() ), eZOracleDB::bindLongLiterals( $sql ) );
        $this->assertSame( array( 'SELECT 1 FROM dual', array() ), eZOracleDB::bindLongLiterals( 'SELECT 1 FROM dual' ) );
    }

    public function testTheLimitCountsTheValueInBytesNotTheEscapedLiteral()
    {
        // 4000 bytes of value, 6000 bytes of literal: Oracle takes it, it stays
        $exactly = str_repeat( "a'", 2000 );
        $sql = 'UPDATE t SET a=' . self::literal( $exactly );
        $this->assertSame( array( $sql, array() ), eZOracleDB::bindLongLiterals( $sql ) );

        // 4000 characters but 8000 bytes: bound
        $twoByte = str_repeat( 'ä', 4000 );
        list( $rewritten, $values ) = eZOracleDB::bindLongLiterals( 'UPDATE t SET a=' . self::literal( $twoByte ) );
        $this->assertSame( 'UPDATE t SET a=:ezlit0', $rewritten );
        $this->assertSame( $twoByte, $values['ezlit0'] );
    }

    public function testSeveralLongLiteralsAreNumberedInTheirOrder()
    {
        $one = str_repeat( '1', 5000 );
        $two = str_repeat( '2', 9000 );
        $sql = 'UPDATE t SET a=' . self::literal( $one ) . ", b='short', c=" . self::literal( $two ) . ' WHERE id=1';
        list( $rewritten, $values ) = eZOracleDB::bindLongLiterals( $sql );
        $this->assertSame( "UPDATE t SET a=:ezlit0, b='short', c=:ezlit1 WHERE id=1", $rewritten );
        $this->assertSame( array( 'ezlit0' => $one, 'ezlit1' => $two ), $values );
    }

    public function testANationalLiteralIsReplacedWithItsPrefix()
    {
        $value = str_repeat( 'ü', 3000 );
        list( $rewritten, $values ) = eZOracleDB::bindLongLiterals( 'INSERT INTO t VALUES (N' . self::literal( $value ) . ')' );
        $this->assertSame( 'INSERT INTO t VALUES (:ezlit0)', $rewritten );
        $this->assertSame( $value, $values['ezlit0'] );
    }

    public function testCommentsQuotedIdentifiersAndQLiteralsAreSkipped()
    {
        $long = str_repeat( 'v', 4100 );
        $sql = "-- it's a comment\nUPDATE \"T'X\" SET /* don't */ a=q'[it's " . $long . "]', b=" . self::literal( $long ) . ' WHERE x=1';
        list( $rewritten, $values ) = eZOracleDB::bindLongLiterals( $sql );
        $this->assertSame( "-- it's a comment\nUPDATE \"T'X\" SET /* don't */ a=q'[it's " . $long . "]', b=:ezlit0 WHERE x=1", $rewritten );
        $this->assertSame( array( 'ezlit0' => $long ), $values );
    }

    public function testAnUnclosedLiteralIsLeftForOracleToReport()
    {
        $sql = "UPDATE t SET a='" . str_repeat( 'x', 5000 );
        $this->assertSame( array( $sql, array() ), eZOracleDB::bindLongLiterals( $sql ) );
    }

    public function testAPlsqlBlockGetsItsLongLiteralBoundToo()
    {
        $value = str_repeat( 'p', 33000 );
        $sql = "BEGIN UPDATE t SET a=" . self::literal( $value ) . "; END;";
        list( $rewritten, $values ) = eZOracleDB::bindLongLiterals( $sql );
        $this->assertSame( 'BEGIN UPDATE t SET a=:ezlit0; END;', $rewritten );
        $this->assertSame( $value, $values['ezlit0'] );
    }
}

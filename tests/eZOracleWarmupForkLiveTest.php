<?php
/**
 * Persistent connections and Exponential Velocity on a real Oracle database: the workers forked after a warm-up that
 * has opened and closed a connection have an Oracle session each, and read at the same time.
 *
 * Needs oci8, pcntl, posix and an account; skipped otherwise:
 *   EXP_TEST_ORACLE_USER=... EXP_TEST_ORACLE_PASSWORD=... EXP_TEST_ORACLE_CONNECT=127.0.0.1:1521/FREEPDB1 \
 *   php vendor/bin/phpunit --bootstrap tests/bootstrap.php extension/ezoracle/tests/eZOracleWarmupForkLiveTest.php
 *
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */

use PHPUnit\Framework\TestCase;

class eZOracleWarmupForkLiveTest extends TestCase
{
    public function testWorkersForkedAfterTheWarmupHaveASessionEach()
    {
        if ( !extension_loaded( 'oci8' ) || !extension_loaded( 'pcntl' ) || !extension_loaded( 'posix' ) || !getenv( 'EXP_TEST_ORACLE_USER' ) )
        {
            $this->markTestSkipped( 'Needs oci8, pcntl, posix and EXP_TEST_ORACLE_USER, EXP_TEST_ORACLE_PASSWORD, EXP_TEST_ORACLE_CONNECT' );
        }

        // a process of its own: PHPUnit itself is never forked
        exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __DIR__ . '/two_workers_after_a_warmup.php' ) . ' 2>&1', $output, $exitCode );
        $output = implode( "\n", $output );

        $this->assertSame( 0, $exitCode, $output );
        $this->assertSame( 2, substr_count( $output, 'all reads right' ), $output );
    }
}

<?php
/**
 * What Exponential Velocity does with the database, in short, for eZOracleWarmupForkLiveTest: persistent
 * connections are on, the parent opens a connection in its warm-up, reads and closes it, and forks two workers.
 * Both connect and read at the same time.
 *
 * Writes one line per worker (its Oracle session and what it read) and ends with 0 when every worker had a session
 * of its own and read its own values, with 1 otherwise. Runs from the root of the installation.
 *
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */

if ( PHP_SAPI !== 'cli' )
{
    exit( 1 );
}

const WORKERS = 2;
const READS = 200;
const TIME_LIMIT = 60;

require_once getcwd() . '/tests/bootstrap.php';
require_once dirname( __DIR__ ) . '/ezdb/dbms-drivers/ezoracledb.php';

function connectOracle()
{
    return new eZOracleDB( array( 'server' => false, 'port' => false,
                                  'user' => (string)getenv( 'EXP_TEST_ORACLE_USER' ),
                                  'password' => (string)getenv( 'EXP_TEST_ORACLE_PASSWORD' ),
                                  'database' => (string)getenv( 'EXP_TEST_ORACLE_CONNECT' ),
                                  'use_slave_server' => false, 'slave_server' => false, 'slave_port' => false,
                                  'slave_user' => false, 'slave_password' => false, 'slave_database' => false,
                                  'socket' => false, 'charset' => 'utf-8', 'is_internal_charset' => true,
                                  'builtin_encoding' => false, 'connect_retries' => false,
                                  'use_persistent_connection' => 'enabled', 'show_errors' => true ) );
}

function sessionOf( $db )
{
    $rows = $db->arrayQuery( "SELECT SYS_CONTEXT('USERENV', 'SID') AS sid FROM dual" );
    return isset( $rows[0]['sid'] ) ? (int)$rows[0]['sid'] : 0;
}

/** one worker: tells its session, waits until all have one, reads; its exit code says whether all was right */
function work( $worker, $channel )
{
    try
    {
        $db = connectOracle();
        fwrite( $channel, sessionOf( $db ) . "\n" );
        if ( trim( (string)fgets( $channel ) ) !== 'go' )
        {
            return 3;
        }
        for ( $i = 1; $i <= READS; ++$i )
        {
            $expected = $worker * 100000 + $i;
            $rows = $db->arrayQuery( "SELECT $expected AS val FROM dual" );
            if ( !isset( $rows[0]['val'] ) || (int)$rows[0]['val'] !== $expected )
            {
                fwrite( $channel, "read $i of " . READS . " was wrong: " . json_encode( $rows ) . ' ' . $db->errorMessage() . "\n" );
                return 4;
            }
        }
        fwrite( $channel, "all reads right\n" );
        return 0;
    }
    catch ( Throwable $e )
    {
        fwrite( $channel, get_class( $e ) . ': ' . str_replace( "\n", ' ', $e->getMessage() ) . "\n" );
        return 5;
    }
}

eZINI::instance( 'ezoracle.ini' )->setVariable( 'ConnectionSettings', 'Persistent', 'enabled' );

// the warm-up
$GLOBALS['expVelocityWarmup'] = true;
$db = connectOracle();
$warmupSession = sessionOf( $db );
$db->close();
unset( $db, $GLOBALS['expVelocityWarmup'] );
echo "warm-up: session $warmupSession\n";
if ( $warmupSession === 0 )
{
    exit( 1 );
}

$channels = array();
$running = array();
for ( $worker = 1; $worker <= WORKERS; ++$worker )
{
    $pair = stream_socket_pair( STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0 );
    $pid = $pair ? pcntl_fork() : -1;
    if ( $pid === -1 )
    {
        echo "no fork\n";
        exit( 1 );
    }
    if ( $pid === 0 )
    {
        fclose( $pair[0] );
        exit( work( $worker, $pair[1] ) );
    }
    fclose( $pair[1] );
    stream_set_timeout( $pair[0], TIME_LIMIT );
    $channels[$worker] = $pair[0];
    $running[$pid] = $worker;
}

$sessions = array();
foreach ( $channels as $worker => $channel )
{
    $sessions[$worker] = trim( (string)fgets( $channel ) );
}
foreach ( $channels as $channel )
{
    @fwrite( $channel, "go\n" );
}
foreach ( $channels as $worker => $channel )
{
    $result = trim( (string)fgets( $channel ) );
    echo "worker $worker: session {$sessions[$worker]}, " . ( $result === '' ? 'no answer' : $result ) . "\n";
}

// a worker that waits for an answer another one has taken never ends by itself
$good = count( array_unique( $sessions ) ) === WORKERS && min( array_map( 'intval', $sessions ) ) > 0;
$end = microtime( true ) + 10;
while ( $running )
{
    $pid = pcntl_waitpid( -1, $status, WNOHANG );
    if ( $pid > 0 )
    {
        $good = $good && pcntl_wifexited( $status ) && pcntl_wexitstatus( $status ) === 0;
        unset( $running[$pid] );
        continue;
    }
    if ( $pid === -1 || microtime( true ) > $end )
    {
        foreach ( array_keys( $running ) as $left )
        {
            posix_kill( $left, SIGKILL );
            pcntl_waitpid( $left, $status );
        }
        $good = false;
        break;
    }
    usleep( 20000 );
}
exit( $good ? 0 : 1 );

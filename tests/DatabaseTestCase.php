<?php

namespace Leela\Ops\Tests;

use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;

/** Runs the package migrations on a real MySQL database, once per test class. */
abstract class DatabaseTestCase extends TestCase
{
    protected static Connection $db;

    private static Capsule $capsule;

    /** A separate database session, for tests with two writers. */
    protected static function secondConnection(): Connection
    {
        return self::$capsule->getConnection('second');
    }

    public static function setUpBeforeClass(): void
    {
        $name = getenv('LEELA_TEST_DB_DATABASE');
        if (! str_ends_with((string) $name, '_test')) {
            self::fail('Refusing to run: LEELA_TEST_DB_DATABASE must end in "_test" because the tests drop every table.');
        }
        $capsule = new Capsule(new Container);
        $capsule->addConnection($config = [
            'driver' => 'mysql', 'host' => getenv('LEELA_TEST_DB_HOST'), 'port' => getenv('LEELA_TEST_DB_PORT'),
            'database' => $name, 'username' => getenv('LEELA_TEST_DB_USERNAME'), 'password' => getenv('LEELA_TEST_DB_PASSWORD'),
            'charset' => 'utf8mb4', 'collation' => 'utf8mb4_0900_ai_ci', 'strict' => true, 'timezone' => '+00:00',
        ]);
        $capsule->addConnection($config, 'second');
        self::$capsule = $capsule;
        $capsule->setAsGlobal();
        $container = $capsule->getContainer();
        $container->instance('db', $capsule->getDatabaseManager());
        $container->bind('db.schema', fn () => $capsule->getConnection()->getSchemaBuilder());
        Facade::setFacadeApplication($container);
        self::$db = $capsule->getConnection();

        self::$db->statement('SET FOREIGN_KEY_CHECKS = 0');
        foreach (self::$db->select('SHOW FULL TABLES') as $row) {
            [$name, $type] = array_values((array) $row);
            self::$db->statement(($type === 'VIEW' ? 'DROP VIEW `' : 'DROP TABLE `').$name.'`');
        }
        self::$db->statement('SET FOREIGN_KEY_CHECKS = 1');
        $files = glob(__DIR__.'/../database/migrations/*.php');
        sort($files);
        foreach ($files as $file) {
            (require $file)->up();
        }
    }

    /** The database's refusal message for a statement that must fail. */
    protected function failure(callable $statement): string
    {
        try {
            $statement();
        } catch (\Throwable $error) {
            return $error->getMessage();
        }
        self::fail('Expected the statement to fail.');
    }

    protected function assertThrows(string $class, string $pattern, callable $action): void
    {
        try {
            $action();
        } catch (\Throwable $error) {
            self::assertInstanceOf($class, $error, get_class($error).': '.$error->getMessage());
            self::assertMatchesRegularExpression($pattern, $error->getMessage());

            return;
        }
        self::fail("Expected $class matching $pattern.");
    }
}

<?php

declare(strict_types=1);

use Buckaroo\Woocommerce\Core\Plugin;
use Buckaroo\Woocommerce\Install\Install;
use Buckaroo\Woocommerce\Install\Migration\Migration;
use Buckaroo\Woocommerce\Install\Migration\MigrationHandler;
use PHPUnit\Framework\TestCase;

class Test_MigrationHandlerRunsPending extends TestCase
{
    /** @var mixed */
    private $originalDbVersion;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalDbVersion = get_option(Install::DATABASE_VERSION_KEY);
        delete_transient('buckaroo_plugin_updated');
    }

    protected function tearDown(): void
    {
        if ($this->originalDbVersion === false) {
            delete_option(Install::DATABASE_VERSION_KEY);
        } else {
            update_option(Install::DATABASE_VERSION_KEY, $this->originalDbVersion);
        }
        delete_transient('buckaroo_plugin_updated');
        parent::tearDown();
    }

    public function test_runs_pending_migrations_when_database_version_is_older_without_transient()
    {
        Install::set_db_version('0.0.0.1');
        $handler = $this->handlerWithMigration($migration = $this->recordingMigration(Plugin::VERSION));

        $handler->run_any_migrations();

        $this->assertSame(1, $migration->runs);
        $this->assertSame(Plugin::VERSION, Install::get_db_version());
    }

    public function test_does_nothing_when_database_version_is_current()
    {
        Install::set_db_version(Plugin::VERSION);
        $handler = $this->handlerWithMigration($migration = $this->recordingMigration(Plugin::VERSION));

        $handler->run_any_migrations();

        $this->assertSame(0, $migration->runs);
    }

    public function test_does_nothing_when_plugin_is_not_installed()
    {
        delete_option(Install::DATABASE_VERSION_KEY);
        $handler = $this->handlerWithMigration($migration = $this->recordingMigration(Plugin::VERSION));

        $handler->run_any_migrations();

        $this->assertSame(0, $migration->runs);
        $this->assertFalse(Install::get_db_version());
    }

    public function test_runs_each_pending_migration_once_over_repeated_requests()
    {
        Install::set_db_version('0.0.0.1');
        $handler = $this->handlerWithMigration($migration = $this->recordingMigration(Plugin::VERSION));

        $handler->run_any_migrations();
        $handler->run_any_migrations();

        $this->assertSame(1, $migration->runs);
    }

    private function recordingMigration(string $version)
    {
        return new class($version) implements Migration {
            public $version;

            public $runs = 0;

            public function __construct(string $version)
            {
                $this->version = $version;
            }

            public function execute()
            {
                $this->runs++;
            }
        };
    }

    private function handlerWithMigration(Migration $migration): MigrationHandler
    {
        return new class($migration) extends MigrationHandler {
            private $migration;

            public function __construct(Migration $migration)
            {
                $this->migration = $migration;
            }

            protected function get_migration_items()
            {
                return [$this->migration];
            }
        };
    }
}
